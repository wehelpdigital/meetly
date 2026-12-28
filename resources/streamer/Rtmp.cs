using System;
using System.Collections.Generic;
using System.IO;
using System.Net.Security;
using System.Net.Sockets;
using System.Security.Authentication;
using System.Text;

namespace Meetly.Streamer
{
    /// <summary>A platform said no, or the connection to it broke: Message is written for people.</summary>
    public class RtmpException : Exception
    {
        /// <summary>The platform refused the stream (a wrong or used-up key): trying again will not help.</summary>
        public readonly bool Refused;

        public RtmpException(string message, bool refused) : base(message)
        {
            Refused = refused;
        }
    }

    /// <summary>
    /// Sends one live video to one RTMP or RTMPS address (Facebook, YouTube,
    /// TikTok, or any other server), from Adobe's RTMP specification 1.0:
    /// handshake, connect, createStream, publish, then H.264 and AAC in FLV
    /// tags. Not safe to call from two threads at once, except Close().
    /// </summary>
    public sealed class RtmpPublisher : IDisposable
    {
        private const int OutChunk = 4096;
        private const int TimeoutMs = 15000;

        private readonly Uri server;
        private readonly string key;
        private readonly object writeLock = new object();

        private TcpClient tcp;
        private Stream net;
        private int inChunk = 128;
        private uint ackWindow;
        private long received;
        private long acked;
        private int transaction;
        private uint streamId;
        private volatile bool closed;
        private bool askedToPublish;
        private readonly Dictionary<int, Incoming> incoming = new Dictionary<int, Incoming>();

        private sealed class Incoming
        {
            public uint Timestamp;
            public bool Extended;
            public int Length;
            public byte Type;
            public MemoryStream Body;
        }

        private struct Message
        {
            public byte Type;
            public byte[] Body;
        }

        public RtmpPublisher(string serverUrl, string streamKey)
        {
            Uri parsed;
            if (!Uri.TryCreate((serverUrl ?? "").Trim(), UriKind.Absolute, out parsed)
                || (parsed.Scheme != "rtmp" && parsed.Scheme != "rtmps"))
            {
                throw new RtmpException("The server address must start with rtmp:// or rtmps://.", true);
            }
            server = parsed;
            key = (streamKey ?? "").Trim();
            if (key.Length == 0)
            {
                throw new RtmpException("The stream key is missing.", true);
            }
        }

        private string AppName
        {
            get { return (server.AbsolutePath + server.Query).Trim('/'); }
        }

        private string TcUrl
        {
            get { return server.Scheme + "://" + server.Authority + "/" + AppName; }
        }

        // ------------------------------------------------------------------
        // Opening
        // ------------------------------------------------------------------

        public void Open()
        {
            bool secure = server.Scheme == "rtmps";
            int port = server.Port > 0 ? server.Port : (secure ? 443 : 1935);
            tcp = new TcpClient();
            tcp.NoDelay = true;
            tcp.SendBufferSize = 256 * 1024;
            IAsyncResult dial = tcp.BeginConnect(server.DnsSafeHost, port, null, null);
            if (!dial.AsyncWaitHandle.WaitOne(TimeoutMs))
            {
                Close();
                throw new RtmpException("The platform's server did not answer.", false);
            }
            try
            {
                tcp.EndConnect(dial);
            }
            catch (SocketException)
            {
                Close();
                throw new RtmpException("The platform's server could not be reached. Check your internet connection.", false);
            }
            tcp.ReceiveTimeout = TimeoutMs;
            tcp.SendTimeout = TimeoutMs;
            net = tcp.GetStream();
            if (secure)
            {
                // Windows checks the certificate: a wrong one ends here
                SslStream tls = new SslStream(net, false);
                try
                {
                    tls.AuthenticateAsClient(server.DnsSafeHost, null, SslProtocols.Tls12, true);
                }
                catch (AuthenticationException)
                {
                    Close();
                    throw new RtmpException("The platform's secure connection could not be verified.", true);
                }
                net = tls;
            }

            Handshake();
            SendControl(1, BigEndian((uint)OutChunk));

            double connect = Command("connect", 0, 3, delegate(Amf a)
            {
                a.BeginObject();
                a.Property("app").Text(AppName);
                a.Property("type").Text("nonprivate");
                a.Property("flashVer").Text("FMLE/3.0 (compatible; LemonJuice)");
                a.Property("tcUrl").Text(TcUrl);
                a.EndObject();
            });
            WaitResult(connect, "connect");

            Command("releaseStream", 0, 3, delegate(Amf a) { a.Null().Text(key); });
            Command("FCPublish", 0, 3, delegate(Amf a) { a.Null().Text(key); });
            double create = Command("createStream", 0, 3, delegate(Amf a) { a.Null(); });
            List<object> created = WaitResult(create, "createStream");
            streamId = created.Count > 3 && created[3] is double ? (uint)(double)created[3] : 1;

            askedToPublish = true;
            Command("publish", streamId, 4, delegate(Amf a) { a.Null().Text(key).Text("live"); });
            WaitPublishStart();
            askedToPublish = false;
            tcp.ReceiveTimeout = 0;
        }

        private void Handshake()
        {
            byte[] hello = new byte[1 + 1536];
            hello[0] = 3;
            byte[] noise = new byte[1528];
            new Random().NextBytes(noise);
            Buffer.BlockCopy(noise, 0, hello, 9, noise.Length);
            net.Write(hello, 0, hello.Length);
            net.Flush();

            byte[] s0s1 = ReadExact(1 + 1536);
            if (s0s1[0] != 3)
            {
                throw new RtmpException("That address is not a live streaming server.", true);
            }
            net.Write(s0s1, 1, 1536); // C2 echoes S1
            net.Flush();
            ReadExact(1536);
        }

        private List<object> WaitResult(double id, string name)
        {
            for (;;)
            {
                List<object> answer = NextCommand();
                string verb = answer.Count > 0 ? answer[0] as string : null;
                if (answer.Count > 1 && answer[1] is double && (double)answer[1] == id)
                {
                    if (verb == "_result") return answer;
                    if (verb == "_error")
                    {
                        throw new RtmpException("The platform refused the connection" + Why(answer) + ". Check the server address and stream key.", true);
                    }
                }
            }
        }

        private void WaitPublishStart()
        {
            for (;;)
            {
                List<object> answer = NextCommand();
                if (answer.Count > 0 && (answer[0] as string) == "onStatus")
                {
                    string code = StatusCode(answer);
                    if (code == "NetStream.Publish.Start") return;
                    if (code != null && code.StartsWith("NetStream.", StringComparison.Ordinal))
                    {
                        throw new RtmpException("The platform refused the stream key" + Why(answer) + ".", true);
                    }
                }
            }
        }

        // ------------------------------------------------------------------
        // Sending
        // ------------------------------------------------------------------

        public void SendMetadata(int width, int height, double fps, int videoKbps, int audioKbps, int sampleRate, int channels)
        {
            Amf a = new Amf();
            a.Text("@setDataFrame").Text("onMetaData");
            a.BeginMap(11);
            a.Property("width").Number(width);
            a.Property("height").Number(height);
            a.Property("framerate").Number(fps);
            a.Property("videocodecid").Number(7);
            a.Property("videodatarate").Number(videoKbps);
            a.Property("audiocodecid").Number(10);
            a.Property("audiodatarate").Number(audioKbps);
            a.Property("audiosamplerate").Number(sampleRate);
            a.Property("audiosamplesize").Number(16);
            a.Property("stereo").Bool(channels > 1);
            a.Property("encoder").Text("LemonJuice Streamer " + App.Version);
            a.EndObject();
            SendMessage(4, 18, streamId, 0, a.ToArray());
        }

        /// <summary>body = an FLV audio (type 8) or video (type 9) tag's body.</summary>
        public void SendMedia(byte type, uint timestampMs, byte[] body)
        {
            SendMessage(type == 8 ? 5 : 6, type, streamId, timestampMs, body);
        }

        /// <summary>
        /// Reads what the platform says while the stream runs (it blocks):
        /// answers its pings, and throws when it ends the stream.
        /// </summary>
        public void Listen()
        {
            while (!closed)
            {
                List<object> command = NextCommand();
                if (command.Count > 0 && (command[0] as string) == "onStatus")
                {
                    string code = StatusCode(command) ?? "";
                    if (code.IndexOf("Publish.BadName", StringComparison.Ordinal) >= 0 || code.IndexOf("Failed", StringComparison.Ordinal) >= 0
                        || code.IndexOf("Rejected", StringComparison.Ordinal) >= 0 || code.IndexOf("Denied", StringComparison.Ordinal) >= 0)
                    {
                        throw new RtmpException("The platform ended the stream" + Why(command) + ".", true);
                    }
                }
            }
        }

        /// <summary>Tells the platform the live video is over, then hangs up.</summary>
        public void Finish()
        {
            try
            {
                Command("FCUnpublish", 0, 3, delegate(Amf a) { a.Null().Text(key); });
                Command("deleteStream", 0, 3, delegate(Amf a) { a.Null().Number(streamId); });
            }
            catch (Exception)
            {
                // already gone: the platform ends the video by itself
            }
            Close();
        }

        public void Close()
        {
            closed = true;
            try
            {
                if (tcp != null) tcp.Close();
            }
            catch (Exception)
            {
                // closing a broken connection
            }
        }

        public void Dispose()
        {
            Close();
        }

        private double Command(string name, uint stream, int chunkStream, Action<Amf> arguments)
        {
            int id = ++transaction;
            Amf a = new Amf();
            a.Text(name).Number(name == "publish" ? 0 : id);
            arguments(a);
            SendMessage(chunkStream, 20, stream, 0, a.ToArray());
            return id;
        }

        private void SendControl(byte type, byte[] body)
        {
            SendMessage(2, type, 0, 0, body);
        }

        private void SendMessage(int chunkStream, byte type, uint stream, uint timestamp, byte[] body)
        {
            bool extended = timestamp >= 0xFFFFFF;
            int chunks = Math.Max(1, (body.Length + OutChunk - 1) / OutChunk);
            MemoryStream o = new MemoryStream(body.Length + 16 + chunks * 5);
            o.WriteByte((byte)chunkStream); // a full header (type 0) for every message
            Write24(o, extended ? 0xFFFFFF : timestamp);
            Write24(o, (uint)body.Length);
            o.WriteByte(type);
            o.WriteByte((byte)stream); // the one little-endian field
            o.WriteByte((byte)(stream >> 8));
            o.WriteByte((byte)(stream >> 16));
            o.WriteByte((byte)(stream >> 24));
            if (extended) o.Write(BigEndian(timestamp), 0, 4);
            for (int at = 0; at < body.Length; at += OutChunk)
            {
                if (at > 0)
                {
                    o.WriteByte((byte)(0xC0 | chunkStream));
                    if (extended) o.Write(BigEndian(timestamp), 0, 4);
                }
                o.Write(body, at, Math.Min(OutChunk, body.Length - at));
            }
            lock (writeLock)
            {
                net.Write(o.GetBuffer(), 0, (int)o.Length);
            }
        }

        // ------------------------------------------------------------------
        // Receiving
        // ------------------------------------------------------------------

        /// <summary>The next command message; protocol messages on the way are handled.</summary>
        private List<object> NextCommand()
        {
            for (;;)
            {
                Message m = NextMessage();
                switch (m.Type)
                {
                    case 1: // set chunk size
                        inChunk = (int)(Read32(m.Body, 0) & 0x7FFFFFFF);
                        if (inChunk < 1) inChunk = 128;
                        break;
                    case 4: // user control: a ping wants its pong
                        if (m.Body.Length >= 6 && m.Body[0] == 0 && m.Body[1] == 6)
                        {
                            byte[] pong = new byte[6];
                            pong[1] = 7;
                            Buffer.BlockCopy(m.Body, 2, pong, 2, 4);
                            SendControl(4, pong);
                        }
                        break;
                    case 5: // window acknowledgement size
                        ackWindow = Read32(m.Body, 0);
                        break;
                    case 6: // set peer bandwidth: answered with our window
                        if (m.Body.Length >= 4) SendControl(5, BigEndian(Read32(m.Body, 0)));
                        break;
                    case 17: // AMF3 command: one byte, then AMF0
                        return Amf.Read(m.Body, 1);
                    case 20:
                        return Amf.Read(m.Body, 0);
                }
            }
        }

        private Message NextMessage()
        {
            for (;;)
            {
                int first = ReadExact(1)[0];
                int format = first >> 6;
                int id = first & 63;
                if (id == 0)
                {
                    id = ReadExact(1)[0] + 64;
                }
                else if (id == 1)
                {
                    byte[] two = ReadExact(2);
                    id = two[0] + two[1] * 256 + 64;
                }
                Incoming c;
                if (!incoming.TryGetValue(id, out c))
                {
                    c = new Incoming();
                    incoming[id] = c;
                }
                if (format < 3)
                {
                    byte[] h = ReadExact(format == 0 ? 11 : format == 1 ? 7 : 3);
                    c.Timestamp = (uint)(h[0] << 16 | h[1] << 8 | h[2]);
                    c.Extended = c.Timestamp == 0xFFFFFF;
                    if (format < 2)
                    {
                        c.Length = h[3] << 16 | h[4] << 8 | h[5];
                        c.Type = h[6];
                    }
                    c.Body = null;
                }
                if (c.Extended) ReadExact(4);
                if (c.Length > 4 * 1024 * 1024)
                {
                    throw new RtmpException("The platform sent something that is not a live stream answer.", false);
                }
                if (c.Body == null) c.Body = new MemoryStream();
                byte[] piece = ReadExact(Math.Min(inChunk, c.Length - (int)c.Body.Length));
                c.Body.Write(piece, 0, piece.Length);
                Acknowledge();
                if (c.Body.Length >= c.Length)
                {
                    Message m = new Message();
                    m.Type = c.Type;
                    m.Body = c.Body.ToArray();
                    c.Body = null;
                    return m;
                }
            }
        }

        private void Acknowledge()
        {
            if (ackWindow > 0 && received - acked >= ackWindow)
            {
                acked = received;
                SendControl(3, BigEndian((uint)received));
            }
        }

        private byte[] ReadExact(int count)
        {
            byte[] all = new byte[count];
            int at = 0;
            while (at < count)
            {
                int n = net.Read(all, at, count - at);
                if (n <= 0)
                {
                    // YouTube hangs up without a word when it does not know the key
                    throw new RtmpException(askedToPublish
                        ? "The platform closed the connection. The stream key may be wrong, or not ready yet."
                        : "The platform closed the connection.", false);
                }
                at += n;
            }
            received += count;
            return all;
        }

        // ------------------------------------------------------------------

        private static string StatusCode(List<object> command)
        {
            return Detail(command, "code");
        }

        private static string Why(List<object> command)
        {
            string text = Detail(command, "description");
            if (string.IsNullOrEmpty(text)) text = Detail(command, "code");
            if (string.IsNullOrEmpty(text)) return "";
            text = text.Trim().TrimEnd('.');
            return " (" + (text.Length > 160 ? text.Substring(0, 160) : text) + ")";
        }

        private static string Detail(List<object> command, string name)
        {
            foreach (object part in command)
            {
                Dictionary<string, object> map = part as Dictionary<string, object>;
                object value;
                if (map != null && map.TryGetValue(name, out value) && value is string) return (string)value;
            }
            return null;
        }

        private static void Write24(Stream o, uint v)
        {
            o.WriteByte((byte)(v >> 16));
            o.WriteByte((byte)(v >> 8));
            o.WriteByte((byte)v);
        }

        private static byte[] BigEndian(uint v)
        {
            return new byte[] { (byte)(v >> 24), (byte)(v >> 16), (byte)(v >> 8), (byte)v };
        }

        private static uint Read32(byte[] b, int at)
        {
            if (b.Length < at + 4) return 0;
            return (uint)(b[at] << 24 | b[at + 1] << 16 | b[at + 2] << 8 | b[at + 3]);
        }
    }

    /// <summary>AMF0, the small binary format RTMP commands are written in.</summary>
    public sealed class Amf
    {
        private readonly MemoryStream o = new MemoryStream();

        public byte[] ToArray()
        {
            return o.ToArray();
        }

        public Amf Number(double v)
        {
            o.WriteByte(0);
            byte[] b = BitConverter.GetBytes(v);
            Array.Reverse(b);
            o.Write(b, 0, 8);
            return this;
        }

        public Amf Bool(bool v)
        {
            o.WriteByte(1);
            o.WriteByte((byte)(v ? 1 : 0));
            return this;
        }

        public Amf Text(string v)
        {
            byte[] b = Encoding.UTF8.GetBytes(v);
            if (b.Length > 65535)
            {
                throw new RtmpException("The stream key is too long.", true);
            }
            o.WriteByte(2);
            Name(b);
            return this;
        }

        public Amf Null()
        {
            o.WriteByte(5);
            return this;
        }

        public Amf BeginObject()
        {
            o.WriteByte(3);
            return this;
        }

        public Amf BeginMap(int count)
        {
            o.WriteByte(8);
            o.WriteByte((byte)(count >> 24));
            o.WriteByte((byte)(count >> 16));
            o.WriteByte((byte)(count >> 8));
            o.WriteByte((byte)count);
            return this;
        }

        public Amf Property(string name)
        {
            Name(Encoding.UTF8.GetBytes(name));
            return this;
        }

        public Amf EndObject()
        {
            o.WriteByte(0);
            o.WriteByte(0);
            o.WriteByte(9);
            return this;
        }

        private void Name(byte[] b)
        {
            o.WriteByte((byte)(b.Length >> 8));
            o.WriteByte((byte)b.Length);
            o.Write(b, 0, b.Length);
        }

        /// <summary>Every value in a command: string, double, bool, null or a map. Stops at anything it does not know.</summary>
        public static List<object> Read(byte[] b, int at)
        {
            List<object> all = new List<object>();
            try
            {
                while (at < b.Length)
                {
                    all.Add(Value(b, ref at, 0));
                }
            }
            catch (FormatException)
            {
                // what was read so far is enough
            }
            catch (IndexOutOfRangeException)
            {
                // cut short
            }
            catch (ArgumentException)
            {
                // cut short
            }
            return all;
        }

        private static object Value(byte[] b, ref int at, int depth)
        {
            if (depth > 16) throw new FormatException();
            byte type = b[at++];
            switch (type)
            {
                case 0:
                    byte[] d = new byte[8];
                    Buffer.BlockCopy(b, at, d, 0, 8);
                    at += 8;
                    Array.Reverse(d);
                    return BitConverter.ToDouble(d, 0);
                case 1:
                    return b[at++] != 0;
                case 2:
                    return ReadName(b, ref at);
                case 5:
                case 6:
                    return null;
                case 8:
                    at += 4;
                    return Map(b, ref at, depth);
                case 3:
                    return Map(b, ref at, depth);
                case 10:
                    int n = b[at] << 24 | b[at + 1] << 16 | b[at + 2] << 8 | b[at + 3];
                    at += 4;
                    List<object> list = new List<object>();
                    for (int i = 0; i < n; i++) list.Add(Value(b, ref at, depth + 1));
                    return list;
                default:
                    throw new FormatException();
            }
        }

        private static Dictionary<string, object> Map(byte[] b, ref int at, int depth)
        {
            Dictionary<string, object> map = new Dictionary<string, object>();
            for (;;)
            {
                string name = ReadName(b, ref at);
                if (name.Length == 0 && b[at] == 9)
                {
                    at++;
                    return map;
                }
                map[name] = Value(b, ref at, depth + 1);
            }
        }

        private static string ReadName(byte[] b, ref int at)
        {
            int n = b[at] << 8 | b[at + 1];
            string s = Encoding.UTF8.GetString(b, at + 2, n);
            at += 2 + n;
            return s;
        }
    }
}
