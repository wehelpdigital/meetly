using System;
using System.Collections.Generic;
using System.Runtime.InteropServices;

namespace Meetly.Remote
{
    /// <summary>One of this computer's screens, in real pixels (as a per-monitor DPI aware thread sees them).</summary>
    public sealed class Monitor
    {
        public string Device = "";
        public int X, Y, W, H;
        public bool Main;

        public string Size
        {
            get { return W + " × " + H; }
        }
    }

    /// <summary>The Windows calls this app makes.</summary>
    public static class Native
    {
        [DllImport("user32.dll")]
        private static extern IntPtr SetThreadDpiAwarenessContext(IntPtr context);

        [DllImport("user32.dll")]
        private static extern bool SetProcessDPIAware();

        /// <summary>
        /// This thread sees every screen in its real pixels (Windows 10 1607 and later), so a point on the
        /// shared screen lands where the other person pointed, whatever each screen's scaling is.
        /// </summary>
        public static void PerMonitor()
        {
            try
            {
                SetThreadDpiAwarenessContext(new IntPtr(-4)); // DPI_AWARENESS_CONTEXT_PER_MONITOR_AWARE_V2
            }
            catch (EntryPointNotFoundException)
            {
                try
                {
                    SetProcessDPIAware(); // an older Windows: right on one screen, and on several of the same scaling
                }
                catch (Exception)
                {
                    // nothing better to do
                }
            }
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct RECT
        {
            public int Left, Top, Right, Bottom;
        }

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct MONITORINFOEX
        {
            public int cbSize;
            public RECT rcMonitor;
            public RECT rcWork;
            public uint dwFlags;
            [MarshalAs(UnmanagedType.ByValTStr, SizeConst = 32)]
            public string szDevice;
        }

        private delegate bool MonitorEnumProc(IntPtr monitor, IntPtr hdc, IntPtr rect, IntPtr data);

        [DllImport("user32.dll")]
        private static extern bool EnumDisplayMonitors(IntPtr hdc, IntPtr clip, MonitorEnumProc proc, IntPtr data);

        [DllImport("user32.dll", CharSet = CharSet.Unicode)]
        private static extern bool GetMonitorInfo(IntPtr monitor, ref MONITORINFOEX info);

        /// <summary>The screens from left to right (call on a PerMonitor() thread).</summary>
        public static List<Monitor> Monitors()
        {
            List<Monitor> all = new List<Monitor>();
            MonitorEnumProc each = delegate(IntPtr m, IntPtr hdc, IntPtr rect, IntPtr data)
            {
                MONITORINFOEX info = new MONITORINFOEX();
                info.cbSize = Marshal.SizeOf(typeof(MONITORINFOEX));
                if (GetMonitorInfo(m, ref info))
                {
                    Monitor one = new Monitor();
                    one.Device = info.szDevice ?? "";
                    one.X = info.rcMonitor.Left;
                    one.Y = info.rcMonitor.Top;
                    one.W = info.rcMonitor.Right - info.rcMonitor.Left;
                    one.H = info.rcMonitor.Bottom - info.rcMonitor.Top;
                    one.Main = (info.dwFlags & 1) != 0; // MONITORINFOF_PRIMARY
                    if (one.W > 0 && one.H > 0) all.Add(one);
                }
                return true;
            };
            EnumDisplayMonitors(IntPtr.Zero, IntPtr.Zero, each, IntPtr.Zero);
            GC.KeepAlive(each);
            all.Sort(delegate(Monitor a, Monitor b) { return a.X != b.X ? a.X.CompareTo(b.X) : a.Y.CompareTo(b.Y); });
            return all;
        }

        [DllImport("user32.dll")]
        private static extern int GetSystemMetrics(int index);

        /// <summary>The whole desktop, every screen together: x, y, width, height.</summary>
        public static int[] Desktop()
        {
            return new int[] { GetSystemMetrics(76), GetSystemMetrics(77), GetSystemMetrics(78), GetSystemMetrics(79) };
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct LASTINPUTINFO
        {
            public int cbSize;
            public uint dwTime;
        }

        [DllImport("user32.dll")]
        private static extern bool GetLastInputInfo(ref LASTINPUTINFO info);

        /// <summary>When the mouse or the keyboard was last used (ms since Windows started, like Environment.TickCount).</summary>
        public static uint LastInput()
        {
            LASTINPUTINFO info = new LASTINPUTINFO();
            info.cbSize = Marshal.SizeOf(typeof(LASTINPUTINFO));
            return GetLastInputInfo(ref info) ? info.dwTime : 0;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct POINT
        {
            public int X, Y;
        }

        [DllImport("user32.dll")]
        private static extern bool GetCursorPos(out POINT p);

        /// <summary>Where the mouse pointer is now.</summary>
        public static bool Cursor(out int x, out int y)
        {
            POINT p;
            bool ok = GetCursorPos(out p);
            x = p.X;
            y = p.Y;
            return ok;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct MOUSEINPUT
        {
            public int dx;
            public int dy;
            public int mouseData;
            public uint dwFlags;
            public uint time;
            public IntPtr dwExtraInfo;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct KEYBDINPUT
        {
            public ushort wVk;
            public ushort wScan;
            public uint dwFlags;
            public uint time;
            public IntPtr dwExtraInfo;
        }

        [StructLayout(LayoutKind.Explicit)]
        private struct InputUnion
        {
            [FieldOffset(0)]
            public MOUSEINPUT mi;
            [FieldOffset(0)]
            public KEYBDINPUT ki;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct INPUT
        {
            public uint type;
            public InputUnion u;
        }

        [DllImport("user32.dll", SetLastError = true)]
        private static extern uint SendInput(uint count, INPUT[] inputs, int size);

        [DllImport("user32.dll")]
        private static extern uint MapVirtualKey(uint code, uint mapType);

        public static void Mouse(int dx, int dy, int data, uint flags)
        {
            INPUT[] one = new INPUT[1];
            one[0].type = 0;
            one[0].u.mi.dx = dx;
            one[0].u.mi.dy = dy;
            one[0].u.mi.mouseData = data;
            one[0].u.mi.dwFlags = flags;
            SendInput(1, one, Marshal.SizeOf(typeof(INPUT)));
        }

        public static void Key(ushort vk, bool extended, bool up)
        {
            INPUT[] one = new INPUT[1];
            one[0].type = 1;
            one[0].u.ki.wVk = vk;
            one[0].u.ki.wScan = (ushort)MapVirtualKey(vk, 0);
            one[0].u.ki.dwFlags = (extended ? 1u : 0u) | (up ? 2u : 0u);
            SendInput(1, one, Marshal.SizeOf(typeof(INPUT)));
        }

        /// <summary>One character as itself, whatever this computer's keyboard layout is.</summary>
        public static void Unicode(char c)
        {
            INPUT[] two = new INPUT[2];
            two[0].type = 1;
            two[0].u.ki.wScan = c;
            two[0].u.ki.dwFlags = 4; // KEYEVENTF_UNICODE
            two[1].type = 1;
            two[1].u.ki.wScan = c;
            two[1].u.ki.dwFlags = 4 | 2;
            SendInput(2, two, Marshal.SizeOf(typeof(INPUT)));
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct FLASHWINFO
        {
            public int cbSize;
            public IntPtr hwnd;
            public uint dwFlags;
            public uint uCount;
            public uint dwTimeout;
        }

        [DllImport("user32.dll")]
        private static extern bool FlashWindowEx(ref FLASHWINFO info);

        /// <summary>The window's button in the taskbar blinks until the window is used (Windows may keep it from coming to the front).</summary>
        public static void Flash(IntPtr window)
        {
            FLASHWINFO f = new FLASHWINFO();
            f.cbSize = Marshal.SizeOf(typeof(FLASHWINFO));
            f.hwnd = window;
            f.dwFlags = 3 | 12; // FLASHW_ALL | FLASHW_TIMERNOFG
            FlashWindowEx(ref f);
        }
    }

    /// <summary>
    /// Does what the other person does, on the screen they see (call on a PerMonitor() thread).
    /// Every key and mouse button it presses is let go again by ReleaseAll().
    /// </summary>
    public sealed class Injector
    {
        private const uint Move = 0x0001, Absolute = 0x8000, VirtualDesk = 0x4000, Wheel = 0x0800, HWheel = 0x1000;
        private static readonly uint[] Down = { 0x0002, 0x0020, 0x0008 }; // left, middle, right (the browser's button numbers)
        private static readonly uint[] Up = { 0x0004, 0x0040, 0x0010 };

        private readonly Monitor screen;
        private readonly int[] desk;
        private readonly HashSet<string> keys = new HashSet<string>();
        private readonly bool[] buttons = new bool[3];

        /// <summary>Where this app last put the pointer, and when it last did anything (Environment.TickCount).</summary>
        public int LastX, LastY, LastTick;
        public bool Moved;

        public Injector(Monitor screen)
        {
            this.screen = screen;
            desk = Native.Desktop();
            if (desk[2] < 2 || desk[3] < 2) desk = new int[] { screen.X, screen.Y, Math.Max(2, screen.W), Math.Max(2, screen.H) };
        }

        private static double Clamp(double v)
        {
            return double.IsNaN(v) ? 0 : Math.Max(0, Math.Min(1, v));
        }

        /// <summary>fx, fy: where on the shared screen, 0..1 from its left and top.</summary>
        private void Point(double fx, double fy, uint flags, int data)
        {
            int x = screen.X + (int)Math.Round(Clamp(fx) * (screen.W - 1));
            int y = screen.Y + (int)Math.Round(Clamp(fy) * (screen.H - 1));
            int nx = (int)Math.Round((x - desk[0]) * 65535.0 / (desk[2] - 1));
            int ny = (int)Math.Round((y - desk[1]) * 65535.0 / (desk[3] - 1));
            Native.Mouse(nx, ny, data, flags | Move | Absolute | VirtualDesk);
            LastX = x;
            LastY = y;
            Moved = true;
            LastTick = Environment.TickCount;
        }

        public void MoveTo(double fx, double fy)
        {
            Point(fx, fy, 0, 0);
        }

        public void Button(int b, bool down, double fx, double fy)
        {
            if (b < 0 || b > 2) return;
            if (!down && !buttons[b]) return;
            buttons[b] = down;
            Point(fx, fy, down ? Down[b] : Up[b], 0);
        }

        /// <summary>A turn of the wheel: 120 is one notch, down and right positive (as the browser counts it).</summary>
        public void Scroll(int dx, int dy)
        {
            dx = Math.Max(-2400, Math.Min(2400, dx));
            dy = Math.Max(-2400, Math.Min(2400, dy));
            if (dy != 0) Native.Mouse(0, 0, -dy, Wheel);
            if (dx != 0) Native.Mouse(0, 0, dx, HWheel);
            LastTick = Environment.TickCount;
        }

        /// <summary>A key by where it is on the keyboard (KeyboardEvent.code: "KeyA", "Enter", "ShiftLeft"...).</summary>
        public void Key(string code, bool down)
        {
            ushort[] k;
            if (code == null || !KeyMap.Codes.TryGetValue(code, out k)) return;
            if (!down && !keys.Contains(code)) return;
            if (down) keys.Add(code);
            else keys.Remove(code);
            Native.Key(k[0], k[1] == 1, !down);
            LastTick = Environment.TickCount;
        }

        /// <summary>Words, typed as they are (a new line is Enter, a tab is Tab).</summary>
        public void Type(string text)
        {
            if (string.IsNullOrEmpty(text)) return;
            if (text.Length > 4000) text = text.Substring(0, 4000);
            foreach (char c in text)
            {
                if (c == '\r') continue;
                if (c == '\n')
                {
                    Native.Key(0x0D, false, false);
                    Native.Key(0x0D, false, true);
                }
                else if (c == '\t')
                {
                    Native.Key(0x09, false, false);
                    Native.Key(0x09, false, true);
                }
                else if (c >= ' ' || char.IsSurrogate(c))
                {
                    Native.Unicode(c);
                }
            }
            LastTick = Environment.TickCount;
        }

        /// <summary>Lets go of every key and mouse button still held: when it stops, pauses or the page goes.</summary>
        public void ReleaseAll()
        {
            bool any = keys.Count > 0;
            foreach (string code in new List<string>(keys))
            {
                ushort[] k;
                if (KeyMap.Codes.TryGetValue(code, out k)) Native.Key(k[0], k[1] == 1, true);
            }
            keys.Clear();
            for (int b = 0; b < 3; b++)
            {
                if (!buttons[b]) continue;
                buttons[b] = false;
                any = true;
                Native.Mouse(0, 0, 0, Up[b]);
            }
            if (any) LastTick = Environment.TickCount; // ours: not taken for the person here using their mouse
        }
    }

    /// <summary>KeyboardEvent.code → Windows virtual key, and whether it is an "extended" key.</summary>
    public static class KeyMap
    {
        public static readonly Dictionary<string, ushort[]> Codes = Make();

        private static Dictionary<string, ushort[]> Make()
        {
            Dictionary<string, ushort[]> m = new Dictionary<string, ushort[]>();
            for (int i = 0; i < 26; i++) m["Key" + (char)('A' + i)] = new ushort[] { (ushort)(0x41 + i), 0 };
            for (int i = 0; i < 10; i++)
            {
                m["Digit" + i] = new ushort[] { (ushort)(0x30 + i), 0 };
                m["Numpad" + i] = new ushort[] { (ushort)(0x60 + i), 0 };
            }
            for (int i = 1; i <= 24; i++) m["F" + i] = new ushort[] { (ushort)(0x6F + i), 0 };
            Add(m, "Backspace", 0x08, 0);
            Add(m, "Tab", 0x09, 0);
            Add(m, "Enter", 0x0D, 0);
            Add(m, "NumpadEnter", 0x0D, 1);
            Add(m, "ShiftLeft", 0xA0, 0);
            Add(m, "ShiftRight", 0xA1, 0);
            Add(m, "ControlLeft", 0xA2, 0);
            Add(m, "ControlRight", 0xA3, 1);
            Add(m, "AltLeft", 0xA4, 0);
            Add(m, "AltRight", 0xA5, 1);
            Add(m, "MetaLeft", 0x5B, 1);
            Add(m, "MetaRight", 0x5C, 1);
            Add(m, "ContextMenu", 0x5D, 1);
            Add(m, "Pause", 0x13, 0);
            Add(m, "CapsLock", 0x14, 0);
            Add(m, "Escape", 0x1B, 0);
            Add(m, "Space", 0x20, 0);
            Add(m, "PageUp", 0x21, 1);
            Add(m, "PageDown", 0x22, 1);
            Add(m, "End", 0x23, 1);
            Add(m, "Home", 0x24, 1);
            Add(m, "ArrowLeft", 0x25, 1);
            Add(m, "ArrowUp", 0x26, 1);
            Add(m, "ArrowRight", 0x27, 1);
            Add(m, "ArrowDown", 0x28, 1);
            Add(m, "PrintScreen", 0x2C, 1);
            Add(m, "Insert", 0x2D, 1);
            Add(m, "Delete", 0x2E, 1);
            Add(m, "NumpadMultiply", 0x6A, 0);
            Add(m, "NumpadAdd", 0x6B, 0);
            Add(m, "NumpadSubtract", 0x6D, 0);
            Add(m, "NumpadDecimal", 0x6E, 0);
            Add(m, "NumpadDivide", 0x6F, 1);
            Add(m, "NumLock", 0x90, 1);
            Add(m, "ScrollLock", 0x91, 0);
            Add(m, "Semicolon", 0xBA, 0);
            Add(m, "Equal", 0xBB, 0);
            Add(m, "Comma", 0xBC, 0);
            Add(m, "Minus", 0xBD, 0);
            Add(m, "Period", 0xBE, 0);
            Add(m, "Slash", 0xBF, 0);
            Add(m, "Backquote", 0xC0, 0);
            Add(m, "BracketLeft", 0xDB, 0);
            Add(m, "Backslash", 0xDC, 0);
            Add(m, "BracketRight", 0xDD, 0);
            Add(m, "Quote", 0xDE, 0);
            Add(m, "IntlBackslash", 0xE2, 0);
            Add(m, "AudioVolumeMute", 0xAD, 1);
            Add(m, "AudioVolumeDown", 0xAE, 1);
            Add(m, "AudioVolumeUp", 0xAF, 1);
            Add(m, "MediaTrackNext", 0xB0, 1);
            Add(m, "MediaTrackPrevious", 0xB1, 1);
            Add(m, "MediaStop", 0xB2, 1);
            Add(m, "MediaPlayPause", 0xB3, 1);
            return m;
        }

        private static void Add(Dictionary<string, ushort[]> m, string code, int vk, int extended)
        {
            m[code] = new ushort[] { (ushort)vk, (ushort)extended };
        }
    }
}
