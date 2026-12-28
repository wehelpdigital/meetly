using System;
using System.Collections.Generic;
using System.IO;
using System.Net;
using System.Net.Sockets;
using System.Security.Cryptography;
using System.Text;
using System.Threading;

namespace Meetly.Streamer
{
    /// <summary>The meeting page's connection: whole messages, text or binary.</summary>
    public sealed class PageSocket
    {
        private const int MaxMessage = 8 * 1024 * 1024;

        private readonly TcpClient tcp;
        private readonly Stream net;
        private readonly object writeLock = new object();

        public PageSocket(TcpClient tcp, Stream net)
        {
            this.tcp = tcp;
            this.net = net;
        }

        public void SendText(string text)
        {
            Send(1, Encoding.UTF8.GetBytes(text));
        }

        private void Send(byte opcode, byte[] body)
        {
            MemoryStream o = new MemoryStream(body.Length + 10);
            o.WriteByte((byte)(0x80 | opcode));
            if (body.Length < 126)
            {
                o.WriteByte((byte)body.Length);
            }
            else if (body.Length < 65536)
            {
                o.WriteByte(126);
                o.WriteByte((byte)(body.Length >> 8));
                o.WriteByte((byte)body.Length);
            }
            else
            {
                o.WriteByte(127);
                for (int i = 7; i >= 0; i--) o.WriteByte((byte)((long)body.Length >> (8 * i)));
            }
            o.Write(body, 0, body.Length);
            lock (writeLock)
            {
                net.Write(o.GetBuffer(), 0, (int)o.Length);
            }
        }

        /// <summary>The next message, or null when the page closed (or sent something that is not a WebSocket message).</summary>
        public byte[] Receive(out bool text)
        {
            text = false;
            MemoryStream whole = null;
            for (;;)
            {
                byte[] head = Read(2);
                if (head == null) return null;
                bool final = (head[0] & 0x80) != 0;
                int opcode = head[0] & 15;
                bool masked = (head[1] & 0x80) != 0;
                long length = head[1] & 127;
                if (length == 126)
                {
                    byte[] two = Read(2);
                    if (two == null) return null;
                    length = two[0] << 8 | two[1];
                }
                else if (length == 127)
                {
                    byte[] eight = Read(8);
                    if (eight == null) return null;
                    length = 0;
                    for (int i = 0; i < 8; i++) length = length << 8 | eight[i];
                }
                if (!masked || length < 0 || length > MaxMessage) return null;
                byte[] mask = Read(4);
                if (mask == null) return null;
                byte[] body = Read((int)length);
                if (body == null) return null;
                for (int i = 0; i < body.Length; i++) body[i] ^= mask[i & 3];

                if (opcode == 8) return null; // closing
                if (opcode == 9)
                {
                    Send(10, body); // ping, pong
                    continue;
                }
                if (opcode == 10) continue;
                if (opcode == 1 || opcode == 2)
                {
                    text = opcode == 1;
                    if (final) return body;
                    whole = new MemoryStream();
                }
                if (whole == null || whole.Length + body.Length > MaxMessage) return null;
                whole.Write(body, 0, body.Length);
                if (final) return whole.ToArray();
            }
        }

        private byte[] Read(int count)
        {
            byte[] all = new byte[count];
            int at = 0;
            try
            {
                while (at < count)
                {
                    int n = net.Read(all, at, count - at);
                    if (n <= 0) return null;
                    at += n;
                }
            }
            catch (IOException)
            {
                return null;
            }
            catch (ObjectDisposedException)
            {
                return null;
            }
            return all;
        }

        public void Close()
        {
            try
            {
                Send(8, new byte[] { 3, 232 });
            }
            catch (Exception)
            {
                // the page is gone already
            }
            try
            {
                tcp.Close();
            }
            catch (Exception)
            {
                // closed twice
            }
        }
    }

    /// <summary>
    /// Where the meeting page reaches this app: a WebSocket on 127.0.0.1, so
    /// nothing outside this computer can connect. Only pages of the Meetly site
    /// (the Origin browsers send, which a page cannot fake) are let in, and each
    /// live video needs a one-time ticket from Meetly's server.
    /// </summary>
    public sealed class LocalServer
    {
        public const int FirstPort = 47811;
        public const int LastPort = 47820;

        private readonly Action<PageSocket, string> opened;
        private readonly Func<string, bool> allowed;
        private TcpListener listener;
        private volatile bool running;

        public int Port;

        public LocalServer(Func<string, bool> allowed, Action<PageSocket, string> opened)
        {
            this.allowed = allowed;
            this.opened = opened;
        }

        public void Start()
        {
            for (int port = FirstPort; port <= LastPort; port++)
            {
                try
                {
                    listener = new TcpListener(IPAddress.Loopback, port);
                    listener.ExclusiveAddressUse = true;
                    listener.Start();
                    Port = port;
                    break;
                }
                catch (SocketException)
                {
                    listener = null; // another app has it
                }
            }
            if (listener == null)
            {
                throw new InvalidOperationException("Another app is using the connection " + App.Name + " needs. Restart the computer and try again.");
            }
            running = true;
            Thread t = new Thread(Accept);
            t.IsBackground = true;
            t.Start();
        }

        public void Stop()
        {
            running = false;
            if (listener != null) listener.Stop();
            listener = null;
        }

        private void Accept()
        {
            TcpListener mine = listener;
            while (running)
            {
                TcpClient tcp;
                try
                {
                    tcp = mine.AcceptTcpClient();
                }
                catch (Exception)
                {
                    return; // stopped
                }
                TcpClient client = tcp;
                Thread t = new Thread(delegate() { Greet(client); });
                t.IsBackground = true;
                t.Start();
            }
        }

        private void Greet(TcpClient tcp)
        {
            try
            {
                tcp.NoDelay = true;
                tcp.ReceiveTimeout = 10000;
                Stream net = tcp.GetStream();
                Dictionary<string, string> headers;
                string path;
                if (!ReadRequest(net, out path, out headers))
                {
                    tcp.Close();
                    return;
                }
                string origin, key, upgrade;
                headers.TryGetValue("origin", out origin);
                headers.TryGetValue("sec-websocket-key", out key);
                headers.TryGetValue("upgrade", out upgrade);
                if (key == null || upgrade == null || upgrade.ToLowerInvariant() != "websocket" || origin == null || !allowed(origin))
                {
                    byte[] no = Encoding.ASCII.GetBytes("HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
                    net.Write(no, 0, no.Length);
                    tcp.Close();
                    return;
                }
                string accept;
                using (SHA1 sha = SHA1.Create())
                {
                    accept = Convert.ToBase64String(sha.ComputeHash(Encoding.ASCII.GetBytes(key.Trim() + "258EAFA5-E914-47DA-95CA-C5AB0DC85B11")));
                }
                byte[] yes = Encoding.ASCII.GetBytes("HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: " + accept + "\r\n\r\n");
                net.Write(yes, 0, yes.Length);
                tcp.ReceiveTimeout = 0;
                string ticket = "";
                int q = path.IndexOf("ticket=", StringComparison.Ordinal);
                if (q >= 0) ticket = Uri.UnescapeDataString(path.Substring(q + 7).Split('&')[0]);
                opened(new PageSocket(tcp, net), ticket);
            }
            catch (Exception e)
            {
                Log.Write("A connection from the page ended: " + e.GetType().Name);
                tcp.Close();
            }
        }

        private static bool ReadRequest(Stream net, out string path, out Dictionary<string, string> headers)
        {
            path = "";
            headers = new Dictionary<string, string>();
            MemoryStream raw = new MemoryStream();
            int state = 0;
            while (state < 4)
            {
                int b = net.ReadByte();
                if (b < 0 || raw.Length > 16384) return false;
                raw.WriteByte((byte)b);
                state = b == (state % 2 == 0 ? '\r' : '\n') ? state + 1 : (b == '\r' ? 1 : 0);
            }
            string[] lines = Encoding.ASCII.GetString(raw.ToArray()).Split(new string[] { "\r\n" }, StringSplitOptions.RemoveEmptyEntries);
            string[] first = lines.Length > 0 ? lines[0].Split(' ') : new string[0];
            if (first.Length < 3 || first[0] != "GET") return false;
            path = first[1];
            for (int i = 1; i < lines.Length; i++)
            {
                int colon = lines[i].IndexOf(':');
                if (colon > 0) headers[lines[i].Substring(0, colon).Trim().ToLowerInvariant()] = lines[i].Substring(colon + 1).Trim();
            }
            return true;
        }
    }
}
