using System;
using System.Collections.Generic;
using System.IO;
using System.Net;
using System.Net.Sockets;
using System.Security.Cryptography;
using System.Text;
using System.Threading;

namespace Meetly.Remote
{
    /// <summary>A meeting page's connection: whole text messages (the same WebSocket framing as LemonJuice Streamer's).</summary>
    public sealed class PageSocket
    {
        private const int MaxMessage = 256 * 1024;

        private readonly TcpClient tcp;
        private readonly Stream net;
        private readonly object writeLock = new object();

        public PageSocket(TcpClient tcp, Stream net)
        {
            this.tcp = tcp;
            this.net = net;
        }

        public bool SendText(string text)
        {
            try
            {
                Send(1, Encoding.UTF8.GetBytes(text));
                return true;
            }
            catch (Exception)
            {
                return false; // the page is gone: Receive() sees it too
            }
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

        /// <summary>The next text message, or null when the page closed (or sent something that is not one).</summary>
        public string Receive()
        {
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
                    try
                    {
                        Send(10, body); // ping, pong
                    }
                    catch (Exception)
                    {
                        return null;
                    }
                    continue;
                }
                if (opcode == 10) continue;
                if (opcode == 1)
                {
                    if (final) return Encoding.UTF8.GetString(body);
                    whole = new MemoryStream();
                }
                else if (opcode != 0)
                {
                    return null; // binary: not for this app
                }
                if (whole == null || whole.Length + body.Length > MaxMessage) return null;
                whole.Write(body, 0, body.Length);
                if (final) return Encoding.UTF8.GetString(whole.ToArray());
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
    /// Where meeting pages reach this app: a WebSocket on 127.0.0.1, so nothing
    /// outside this computer can connect, and only LemonJuice's pages (the
    /// Origin browsers send, which a page cannot fake) are let in. Connecting
    /// lets a page do nothing by itself: the person at this computer still
    /// has to allow each request in the app's own window.
    /// </summary>
    public sealed class LocalServer
    {
        /// <summary>The ports pages try, in order (LemonJuice Streamer uses 47811-47820).</summary>
        public const int FirstPort = 47831;
        public const int LastPort = 47835;

        private readonly Action<PageSocket> opened;
        private TcpListener listener;
        private volatile bool running;

        public int Port;

        public LocalServer(Action<PageSocket> opened)
        {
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
                if (!ReadRequest(net, out headers))
                {
                    tcp.Close();
                    return;
                }
                string origin, key, upgrade;
                headers.TryGetValue("origin", out origin);
                headers.TryGetValue("sec-websocket-key", out key);
                headers.TryGetValue("upgrade", out upgrade);
                if (key == null || upgrade == null || upgrade.ToLowerInvariant() != "websocket" || origin == null || !App.Allowed(origin))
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
                opened(new PageSocket(tcp, net));
            }
            catch (Exception)
            {
                tcp.Close();
            }
        }

        private static bool ReadRequest(Stream net, out Dictionary<string, string> headers)
        {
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
            for (int i = 1; i < lines.Length; i++)
            {
                int colon = lines[i].IndexOf(':');
                if (colon > 0) headers[lines[i].Substring(0, colon).Trim().ToLowerInvariant()] = lines[i].Substring(colon + 1).Trim();
            }
            return true;
        }
    }
}
