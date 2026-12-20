using System;
using System.Collections.Generic;
using System.IO;
using System.Net.Sockets;
using System.Threading;

namespace Meetly.Streamer
{
    /// <summary>A platform to send to, as Meetly gave it: the key stays in memory, never on disk or in the log.</summary>
    public sealed class TargetInfo
    {
        public string Id;
        public string Name;
        public string Server;
        public string Key;
    }

    /// <summary>What the meeting page says about its video before it sends any.</summary>
    public sealed class VideoConfig
    {
        public int Width;
        public int Height;
        public double Fps;
        public int VideoKbps;
        public int AudioKbps;
        public int SampleRate;
        public int Channels;
        public byte[] Avc; // the H.264 decoder configuration (avcC)
        public byte[] Aac; // the AAC decoder configuration (AudioSpecificConfig)
    }

    /// <summary>One live video: the meeting page's frames, sent on to every chosen platform.</summary>
    public sealed class LiveSession
    {
        public readonly string StreamId;
        public readonly string Title;
        public readonly List<LiveTarget> Targets = new List<LiveTarget>();
        public readonly DateTime StartedAt = DateTime.UtcNow;
        private VideoConfig config;

        public LiveSession(string streamId, string title, List<TargetInfo> targets, Action changed)
        {
            StreamId = streamId;
            Title = title;
            foreach (TargetInfo t in targets) Targets.Add(new LiveTarget(t, changed));
        }

        public void Start()
        {
            foreach (LiveTarget t in Targets) t.Start();
        }

        public void Configure(VideoConfig c)
        {
            config = c;
        }

        /// <summary>kind: 1 a video keyframe, 2 another video frame, 3 sound.</summary>
        public void Frame(byte kind, uint timestampMs, byte[] data, int offset, int count)
        {
            if (config == null) return;
            // the FLV tag body, made once and shared by every platform
            bool video = kind != 3;
            byte[] body = new byte[count + (video ? 5 : 2)];
            if (video)
            {
                body[0] = (byte)(kind == 1 ? 0x17 : 0x27);
                body[1] = 1; // NAL units; bytes 2-4: no composition offset (no B-frames)
            }
            else
            {
                body[0] = 0xAF;
                body[1] = 1;
            }
            Buffer.BlockCopy(data, offset, body, video ? 5 : 2, count);
            Packet p = new Packet();
            p.Type = (byte)(video ? 9 : 8);
            p.Key = kind == 1;
            p.Config = p.Key ? config : null;
            p.Timestamp = timestampMs;
            p.Body = body;
            foreach (LiveTarget t in Targets) t.Send(p);
        }

        public void Stop()
        {
            foreach (LiveTarget t in Targets) t.Stop();
            DateTime until = DateTime.UtcNow.AddSeconds(5); // for all of them together
            foreach (LiveTarget t in Targets) t.Join(Math.Max(0, (int)(until - DateTime.UtcNow).TotalMilliseconds));
        }

        public bool AllOver
        {
            get
            {
                foreach (LiveTarget t in Targets)
                {
                    if (t.Status != "failed" && t.Status != "ended") return false;
                }
                return true;
            }
        }
    }

    public sealed class Packet
    {
        public byte Type;
        public bool Key;
        public VideoConfig Config; // a keyframe's: sent before it when it is not the one sent last
        public uint Timestamp;
        public byte[] Body;
    }

    /// <summary>
    /// One platform of a live video, on its own thread, so a slow or broken one
    /// never holds back the others. It connects, sends, and connects again when
    /// the connection drops (a key the platform refuses is not tried again).
    /// When the internet can't keep up, waiting video is dropped up to the next
    /// keyframe, so the live video never falls far behind.
    /// Status: connecting, live, retrying, failed, ended.
    /// </summary>
    public sealed class LiveTarget
    {
        private const int MaxBehindMs = 6000;
        private const int MaxTries = 12;

        public readonly TargetInfo Info;
        private readonly Action changed;
        private readonly object gate = new object();
        private readonly Queue<Packet> queue = new Queue<Packet>();

        private Thread thread;
        private RtmpPublisher publisher;
        private bool connected;
        private bool needKey = true;
        private bool stopping;
        private uint newest;
        private long sentBytes;
        private int dropped;

        public string Status = "connecting";
        public string Error = "";

        public LiveTarget(TargetInfo info, Action changed)
        {
            Info = info;
            this.changed = changed;
        }

        public void Start()
        {
            thread = new Thread(Run);
            thread.IsBackground = true;
            thread.Name = "target " + Info.Id;
            thread.Start();
        }

        public void Send(Packet p)
        {
            lock (gate)
            {
                if (!connected || stopping) return;
                newest = p.Timestamp;
                if (queue.Count > 0 && newest > queue.Peek().Timestamp + MaxBehindMs)
                {
                    dropped += queue.Count;
                    queue.Clear();
                    needKey = true;
                }
                if (needKey)
                {
                    if (!p.Key) return;
                    needKey = false;
                }
                queue.Enqueue(p);
                Monitor.PulseAll(gate);
            }
        }

        /// <summary>How far behind this platform is, in milliseconds of video still waiting to go out.</summary>
        public int BehindMs
        {
            get
            {
                lock (gate)
                {
                    return queue.Count == 0 ? 0 : (int)(newest - queue.Peek().Timestamp);
                }
            }
        }

        public int Dropped
        {
            get { lock (gate) { return dropped; } }
        }

        public long SentBytes
        {
            get { return Interlocked.Read(ref sentBytes); }
        }

        public void Stop()
        {
            lock (gate)
            {
                stopping = true;
                Monitor.PulseAll(gate);
            }
        }

        public void Join(int ms)
        {
            if (thread != null && !thread.Join(ms))
            {
                RtmpPublisher p = publisher;
                if (p != null) p.Close();
                thread.Join(1000);
            }
        }

        private void Set(string status, string error)
        {
            if (Status == status && Error == error) return;
            Status = status;
            Error = error;
            changed();
        }

        private void Run()
        {
            int tries = 0;
            while (true)
            {
                lock (gate)
                {
                    if (stopping) break;
                }
                DateTime began = DateTime.UtcNow;
                string problem;
                bool refused = false;
                try
                {
                    Publish();
                    break; // stopped by the host
                }
                catch (RtmpException e)
                {
                    problem = e.Message;
                    refused = e.Refused;
                }
                catch (IOException)
                {
                    problem = "The connection to the platform broke.";
                }
                catch (SocketException)
                {
                    problem = "The connection to the platform broke.";
                }
                catch (Exception e)
                {
                    problem = "The connection to the platform broke.";
                    Log.Write("A platform's connection ended: " + e.GetType().Name);
                }
                lock (gate)
                {
                    connected = false;
                    queue.Clear();
                    if (stopping) break;
                }
                if ((DateTime.UtcNow - began).TotalSeconds > 60) tries = 0; // it ran well: count again
                tries++;
                if (refused || tries > MaxTries)
                {
                    Set("failed", problem);
                    return;
                }
                Set("retrying", problem);
                lock (gate)
                {
                    if (!stopping) Monitor.Wait(gate, Math.Min(10000, 1000 * tries));
                    if (stopping) break;
                }
            }
            Set("ended", "");
        }

        private void Publish()
        {
            using (RtmpPublisher p = new RtmpPublisher(Info.Server, Info.Key))
            {
                publisher = p;
                p.Open();

                Exception heard = null;
                Thread ear = new Thread(delegate()
                {
                    try
                    {
                        p.Listen();
                    }
                    catch (Exception e)
                    {
                        lock (gate)
                        {
                            heard = e;
                            Monitor.PulseAll(gate);
                        }
                    }
                });
                ear.IsBackground = true;
                ear.Start();

                lock (gate)
                {
                    connected = true;
                    needKey = true;
                }
                VideoConfig sent = null;
                bool first = true;
                uint zero = 0;
                for (;;)
                {
                    Packet next;
                    lock (gate)
                    {
                        while (queue.Count == 0 && !stopping && heard == null) Monitor.Wait(gate);
                        if (heard != null) break;
                        if (stopping && queue.Count == 0) break;
                        next = queue.Dequeue();
                    }
                    if (first) zero = next.Timestamp; // every connection starts its own clock at 0
                    uint ts = next.Timestamp >= zero ? next.Timestamp - zero : 0;
                    VideoConfig fresh = next.Config;
                    if (fresh != null && fresh != sent)
                    {
                        sent = fresh;
                        p.SendMetadata(fresh.Width, fresh.Height, fresh.Fps, fresh.VideoKbps, fresh.AudioKbps, fresh.SampleRate, fresh.Channels);
                        p.SendMedia(9, ts, Prefix(new byte[] { 0x17, 0, 0, 0, 0 }, fresh.Avc));
                        p.SendMedia(8, ts, Prefix(new byte[] { 0xAF, 0 }, fresh.Aac));
                    }
                    p.SendMedia(next.Type, ts, next.Body);
                    Interlocked.Add(ref sentBytes, next.Body.Length);
                    if (first)
                    {
                        first = false;
                        Set("live", "");
                    }
                }
                if (heard != null && !stopping)
                {
                    RtmpException known = heard as RtmpException;
                    throw new RtmpException(known != null ? known.Message : "The connection to the platform broke.", known != null && known.Refused);
                }
                p.Finish();
            }
        }

        private static byte[] Prefix(byte[] head, byte[] rest)
        {
            byte[] all = new byte[head.Length + rest.Length];
            Buffer.BlockCopy(head, 0, all, 0, head.Length);
            Buffer.BlockCopy(rest, 0, all, head.Length, rest.Length);
            return all;
        }
    }
}
