using System;
using System.Collections.Generic;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Globalization;
using System.Threading;
using System.Web.Script.Serialization;
using System.Windows.Forms;

namespace Meetly.Remote
{
    /// <summary>A request on screen, waiting for the person at this computer.</summary>
    public sealed class Ask
    {
        public PageSocket Page;
        public string Who = "Someone";
        public string Meeting = "";
        public List<Monitor> Screens = new List<Monitor>();
        public int Guess;
        public DateTime Until;
    }

    /// <summary>Someone is in control: the page that brings their mouse and keys, and the screen they see.</summary>
    public sealed class Session
    {
        public PageSocket Page;
        public string Who = "Someone";
        public Monitor Screen;
        public Injector Input;   // made on the watching thread, which sees real pixels
        public volatile bool Over;
        public bool Paused;      // the person here is using the mouse or keyboard
        public int PausedUntil;
    }

    /// <summary>
    /// The app's one window: ready, a request to allow or not, or who is in
    /// control (with Stop). While someone is in control a small bar with Stop
    /// stays on top of the shared screen too. Closing the window ends it all.
    ///
    /// The meeting page and this app speak JSON over LocalServer:
    ///   app → page   {type: hello, app, version} · {type: asking} · {type: on, w, h} · {type: no, why: declined|timeout|busy|closed}
    ///                {type: paused} · {type: resumed} · {type: off, why: stopped|page|gone|closed}
    ///   page → app   {type: ask, name, meeting, w, h} · {type: cancel} · {type: stop}
    ///                {type: in, ev: [...]}, only while on:
    ///                  [m, x, y] move · [d, b, x, y] / [u, b, x, y] a button down / up (0 left, 1 middle, 2 right)
    ///                  [w, dx, dy] the wheel (120 a notch) · [k, 1|0, code] a key down / up (KeyboardEvent.code)
    ///                  [c, ch] a character as it is · [t, text] words typed out
    ///                x and y are 0..1 across the shared screen.
    /// </summary>
    public sealed class MainForm : Form
    {
        // LemonJuice.io: cream page, warm ink, lemon buttons with dark text, zest orange
        private static readonly Color Page = Color.FromArgb(255, 253, 245);
        private static readonly Color Ink = Color.FromArgb(28, 29, 22);
        private static readonly Color Soft = Color.FromArgb(85, 83, 68);
        private static readonly Color Brand = Color.FromArgb(255, 212, 59);
        private static readonly Color Zest = Color.FromArgb(230, 119, 0);
        private static readonly Color Coral = Color.FromArgb(224, 62, 48);
        private static readonly Color Light = Color.FromArgb(240, 237, 222);

        private const int AskSeconds = 60;
        private const int PauseMs = 1500;

        private readonly EventWaitHandle showSignal;
        private readonly System.Windows.Forms.Timer clock = new System.Windows.Forms.Timer();
        private readonly object gate = new object();
        private LocalServer server;
        private string problem = "";
        private Ask pending;
        private Session session;
        private bool quitting;

        private readonly Panel ready = new Panel();
        private readonly Panel asking = new Panel();
        private readonly Panel control = new Panel();
        private Label readyTitle, readyText;
        private Label askTitle, askBody, askWhich, askTime;
        private readonly Panel screenList = new Panel();
        private readonly List<RadioButton> screenChoices = new List<RadioButton>();
        private readonly FlatButton allow = new FlatButton();
        private readonly FlatButton deny = new FlatButton();
        private Label controlTitle, controlText;
        private readonly FlatButton stop = new FlatButton();
        private readonly List<Form> badges = new List<Form>();
        private Bar bar;

        public MainForm(EventWaitHandle show)
        {
            showSignal = show;
            Text = App.Name;
            Font = new Font("Segoe UI", 9.75f);
            BackColor = Page;
            ForeColor = Ink;
            AutoScaleDimensions = new SizeF(96f, 96f);
            AutoScaleMode = AutoScaleMode.Dpi;
            ClientSize = new Size(440, 430);
            FormBorderStyle = FormBorderStyle.FixedSingle;
            MaximizeBox = false;
            StartPosition = FormStartPosition.CenterScreen;
            Icon = Icon.ExtractAssociatedIcon(Application.ExecutablePath);

            Label title = Make(App.Name, 14f, FontStyle.Bold, Ink, new Rectangle(24, 20, 300, 32));
            title.AutoEllipsis = true;
            Controls.Add(title);
            Label version = Make("Version " + App.Version, 8.25f, FontStyle.Regular, Soft, new Rectangle(316, 31, 100, 20));
            version.TextAlign = ContentAlignment.TopRight;
            Controls.Add(version);

            BuildReady();
            BuildAsking();
            BuildControl();
            Controls.Add(ready);
            Controls.Add(asking);
            Controls.Add(control);

            Label footer = Make("Only LemonJuice meeting pages can reach this app, and nobody controls this computer until you click Allow here. It installs nothing and doesn’t start with Windows: close it when you’re done.", 8.25f, FontStyle.Regular, Soft, new Rectangle(24, 364, 392, 52));
            Controls.Add(footer);

            clock.Interval = 250;
            clock.Tick += delegate { Tick(); };
            clock.Start();
            Listen();
            Draw();
        }

        private static Label Make(string text, float size, FontStyle style, Color color, Rectangle at)
        {
            Label l = new Label();
            l.Text = text;
            l.Font = new Font("Segoe UI", size, style);
            l.ForeColor = color;
            l.Bounds = at;
            l.AutoSize = false;
            return l;
        }

        private void BuildReady()
        {
            ready.Bounds = new Rectangle(0, 64, 440, 296);
            readyTitle = Make("Ready on this computer", 12f, FontStyle.Bold, Ink, new Rectangle(24, 8, 392, 26));
            ready.Controls.Add(readyTitle);
            readyText = Make("Go back to your meeting. When you let someone there control your screen, this window asks you to confirm first.", 9.75f, FontStyle.Regular, Soft, new Rectangle(24, 40, 392, 60));
            ready.Controls.Add(readyText);
            Panel card = new Panel();
            card.Bounds = new Rectangle(24, 112, 392, 124);
            card.BackColor = Light;
            card.Controls.Add(Make("While someone is in control", 9.75f, FontStyle.Bold, Ink, new Rectangle(14, 12, 364, 20)));
            card.Controls.Add(Make("• Moving your own mouse or typing pauses them.\n• Stop, closing this app or leaving the meeting ends it.\n• They can use only the screen you share. Windows doesn’t let them use apps that run as administrator, or its sign-in screen.", 9f, FontStyle.Regular, Soft, new Rectangle(14, 36, 364, 80)));
            ready.Controls.Add(card);
        }

        private void BuildAsking()
        {
            asking.Bounds = new Rectangle(0, 64, 440, 296);
            askTitle = Make("", 13f, FontStyle.Bold, Ink, new Rectangle(24, 4, 392, 50));
            asking.Controls.Add(askTitle);
            askBody = Make("", 9.75f, FontStyle.Regular, Soft, new Rectangle(24, 56, 392, 76));
            asking.Controls.Add(askBody);
            askWhich = Make("Which screen are you sharing?", 9.75f, FontStyle.Bold, Ink, new Rectangle(24, 136, 392, 20));
            asking.Controls.Add(askWhich);
            screenList.Bounds = new Rectangle(24, 158, 392, 80);
            screenList.AutoScroll = true;
            asking.Controls.Add(screenList);
            askTime = Make("", 8.25f, FontStyle.Regular, Soft, new Rectangle(24, 236, 392, 18));
            asking.Controls.Add(askTime);

            deny.Text = "Don’t allow";
            deny.Fill = Light;
            deny.Bounds = new Rectangle(24, 254, 186, 40);
            deny.Click += delegate { Answer(false, "declined"); };
            asking.Controls.Add(deny);
            allow.Text = "Allow";
            allow.Fill = Brand;
            allow.Bounds = new Rectangle(230, 254, 186, 40);
            allow.Click += delegate { Answer(true, ""); };
            asking.Controls.Add(allow);
        }

        private void BuildControl()
        {
            control.Bounds = new Rectangle(0, 64, 440, 296);
            controlTitle = Make("", 13f, FontStyle.Bold, Ink, new Rectangle(24, 4, 392, 50));
            control.Controls.Add(controlTitle);
            controlText = Make("", 9.75f, FontStyle.Regular, Soft, new Rectangle(24, 58, 392, 80));
            control.Controls.Add(controlText);
            stop.Text = "Stop";
            stop.Fill = Coral;
            stop.Bounds = new Rectangle(24, 150, 392, 44);
            stop.Click += delegate { EndFor(null, "stopped"); };
            control.Controls.Add(stop);
        }

        // ------------------------------------------------------------------
        // The window
        // ------------------------------------------------------------------

        private void Draw()
        {
            Ask a;
            Session s;
            lock (gate)
            {
                a = pending;
                s = session;
            }
            ready.Visible = a == null && s == null;
            asking.Visible = a != null && s == null;
            control.Visible = s != null;
            if (problem.Length > 0 && ready.Visible)
            {
                readyTitle.Text = "Not ready";
                readyTitle.ForeColor = Coral;
                readyText.Text = problem;
            }
            if (s != null)
            {
                controlTitle.Text = s.Who + " is controlling this computer";
                controlText.Text = s.Paused
                    ? "Paused while you use your mouse or keyboard. They can carry on when you stop for a moment."
                    : "They use your mouse and keyboard on the screen you share. Move your own mouse or type to pause them, and click Stop to end it.";
            }
        }

        private void BringUp()
        {
            if (WindowState == FormWindowState.Minimized) WindowState = FormWindowState.Normal;
            Show();
            TopMost = true;
            Activate();
            Native.Flash(Handle);
        }

        private void Tick()
        {
            if (showSignal.WaitOne(0)) BringUp();
            Ask a;
            lock (gate) a = pending;
            if (a == null) return;
            int left = (int)Math.Ceiling((a.Until - DateTime.UtcNow).TotalSeconds);
            if (left <= 0)
            {
                Answer(false, "timeout");
                return;
            }
            askTime.Text = "No answer in " + left + " s counts as Don’t allow.";
        }

        protected override void OnFormClosing(FormClosingEventArgs e)
        {
            if (!quitting)
            {
                quitting = true;
                Ask a;
                lock (gate)
                {
                    a = pending;
                    pending = null;
                }
                if (a != null) a.Page.SendText(Json("no", "why", "closed"));
                EndFor(null, "closed");
                CloseBadges();
                if (server != null) server.Stop();
            }
            base.OnFormClosing(e);
        }

        private void Listen()
        {
            try
            {
                LocalServer made = new LocalServer(Serve);
                made.Start();
                server = made;
            }
            catch (Exception e)
            {
                problem = e.Message;
            }
        }

        // ------------------------------------------------------------------
        // A meeting page (each on a thread of its own, which sees real pixels)
        // ------------------------------------------------------------------

        private void Serve(PageSocket page)
        {
            Native.PerMonitor();
            JavaScriptSerializer json = new JavaScriptSerializer();
            page.SendText(Json("hello", "app", "lemonjuice-remote", "version", App.Version));
            try
            {
                for (;;)
                {
                    string text = page.Receive();
                    if (text == null) break;
                    Dictionary<string, object> m = null;
                    try
                    {
                        m = json.DeserializeObject(text) as Dictionary<string, object>;
                    }
                    catch (ArgumentException)
                    {
                        // not JSON
                    }
                    catch (InvalidOperationException)
                    {
                        // nested too deep, too long
                    }
                    if (m == null) continue;
                    string type = Str(m, "type");
                    if (type == "in") Use(page, m);
                    else if (type == "ask") AskFrom(page, m);
                    else if (type == "cancel") CancelFrom(page);
                    else if (type == "stop") EndFor(page, "page");
                }
            }
            finally
            {
                CancelFrom(page);
                EndFor(page, "gone");
                page.Close();
            }
        }

        private void AskFrom(PageSocket page, Dictionary<string, object> m)
        {
            Ask a = new Ask();
            a.Page = page;
            string who = Clip(Str(m, "name"), 60);
            if (who.Length > 0) a.Who = who;
            a.Meeting = Clip(Str(m, "meeting"), 100);
            a.Screens = Native.Monitors();
            if (a.Screens.Count == 0)
            {
                int[] d = Native.Desktop();
                Monitor all = new Monitor();
                all.X = d[0];
                all.Y = d[1];
                all.W = Math.Max(1, d[2]);
                all.H = Math.Max(1, d[3]);
                all.Main = true;
                a.Screens.Add(all);
            }
            a.Guess = Guess(a.Screens, Num(m, "w"), Num(m, "h"));
            a.Until = DateTime.UtcNow.AddSeconds(AskSeconds);
            lock (gate)
            {
                if (pending != null || session != null || quitting)
                {
                    page.SendText(Json("no", "why", "busy"));
                    return;
                }
                pending = a;
            }
            page.SendText(Json("asking"));
            Later(delegate { ShowAsk(a); });
        }

        /// <summary>The shared screen is most likely the one shaped like the shared picture (the main one when several are).</summary>
        private static int Guess(List<Monitor> screens, double w, double h)
        {
            int main = Math.Max(0, screens.FindIndex(delegate(Monitor s) { return s.Main; }));
            if (w <= 0 || h <= 0) return main;
            double aim = w / h;
            int best = -1;
            for (int i = 0; i < screens.Count; i++)
            {
                double shape = (double)screens[i].W / screens[i].H;
                if (Math.Abs(shape - aim) / aim > 0.02) continue;
                if (best < 0 || screens[i].Main) best = i;
            }
            return best < 0 ? main : best;
        }

        private void CancelFrom(PageSocket page)
        {
            bool was = false;
            lock (gate)
            {
                if (pending != null && pending.Page == page)
                {
                    pending = null;
                    was = true;
                }
            }
            if (was) Later(delegate { CloseBadges(); TopMost = false; Draw(); });
        }

        private void ShowAsk(Ask a)
        {
            lock (gate)
            {
                if (pending != a) return;
            }
            askTitle.Text = a.Who + " wants to control this computer";
            askBody.Text = (a.Meeting.Length > 0 ? "From your LemonJuice meeting “" + a.Meeting + "”. " : "From your LemonJuice meeting. ")
                + "They’ll use your mouse and keyboard on the screen you share until you click Stop or close this app. Moving your own mouse pauses them.";
            foreach (RadioButton r in screenChoices) r.Dispose();
            screenChoices.Clear();
            screenList.Controls.Clear();
            bool several = a.Screens.Count > 1;
            askWhich.Visible = several;
            screenList.Visible = several;
            for (int i = 0; i < a.Screens.Count && several; i++)
            {
                Monitor s = a.Screens[i];
                RadioButton r = new RadioButton();
                r.Text = "Screen " + (i + 1) + "  ·  " + s.Size + (s.Main ? "  ·  main" : "");
                r.Font = new Font("Segoe UI", 9.75f);
                r.ForeColor = Ink;
                r.Bounds = new Rectangle(0, i * 26, 370, 24);
                r.Checked = i == a.Guess;
                screenChoices.Add(r);
                screenList.Controls.Add(r);
            }
            if (several) ShowBadges(a.Screens);
            Tick();
            Draw();
            BringUp();
            allow.Focus();
        }

        /// <summary>A big number on each screen while the question is open, to tell them apart.</summary>
        private void ShowBadges(List<Monitor> screens)
        {
            CloseBadges();
            Screen[] all = Screen.AllScreens;
            for (int i = 0; i < screens.Count; i++)
            {
                Screen where = null;
                foreach (Screen s in all)
                {
                    if (string.Equals(s.DeviceName, screens[i].Device, StringComparison.OrdinalIgnoreCase)) where = s;
                }
                if (where == null) continue;
                Badge b = new Badge((i + 1).ToString(CultureInfo.InvariantCulture));
                Rectangle area = where.Bounds;
                b.Location = new Point(area.X + 40, area.Y + 40);
                b.Show();
                badges.Add(b);
            }
        }

        private void CloseBadges()
        {
            foreach (Form b in badges) b.Close();
            badges.Clear();
        }

        private void Answer(bool yes, string why)
        {
            Ask a;
            lock (gate)
            {
                a = pending;
                pending = null;
            }
            CloseBadges();
            TopMost = false;
            if (a == null)
            {
                Draw();
                return;
            }
            if (!yes)
            {
                a.Page.SendText(Json("no", "why", why));
                Draw();
                return;
            }
            int chosen = a.Guess;
            for (int i = 0; i < screenChoices.Count; i++)
            {
                if (screenChoices[i].Checked) chosen = i;
            }
            Session s = new Session();
            s.Page = a.Page;
            s.Who = a.Who;
            s.Screen = a.Screens[Math.Max(0, Math.Min(a.Screens.Count - 1, chosen))];
            lock (gate) session = s;
            Thread t = new Thread(delegate() { Watch(s); });
            t.IsBackground = true;
            t.Start();
            ShowBar(s);
            Draw();
            WindowState = FormWindowState.Minimized; // out of the way: the bar on the shared screen has Stop
        }

        // ------------------------------------------------------------------
        // In control
        // ------------------------------------------------------------------

        /// <summary>
        /// Makes the injector (on a thread that sees real pixels), says "on", then watches the person here:
        /// their own mouse or keyboard pauses the other person until they have stopped for a moment.
        /// </summary>
        private void Watch(Session s)
        {
            Native.PerMonitor();
            Injector input = new Injector(s.Screen);
            lock (s) s.Input = input;
            Dictionary<string, object> on = new Dictionary<string, object>();
            on["type"] = "on";
            on["w"] = s.Screen.W;
            on["h"] = s.Screen.H;
            s.Page.SendText(new JavaScriptSerializer().Serialize(on));
            uint seen = Native.LastInput();
            while (!s.Over)
            {
                Thread.Sleep(100);
                if (s.Over) break;
                int now = Environment.TickCount;
                uint last = Native.LastInput();
                string tell = null;
                lock (s)
                {
                    bool local = false;
                    if (last != seen)
                    {
                        seen = last;
                        if (unchecked((int)(last - (uint)input.LastTick)) > 150) local = true; // input that wasn't ours
                    }
                    if (!local && input.Moved && unchecked(now - input.LastTick) > 80)
                    {
                        int cx, cy;
                        if (Native.Cursor(out cx, out cy) && (Math.Abs(cx - input.LastX) > 6 || Math.Abs(cy - input.LastY) > 6)) local = true; // the pointer moved by itself
                    }
                    if (local)
                    {
                        input.Moved = false;
                        s.PausedUntil = now + PauseMs;
                        if (!s.Paused)
                        {
                            s.Paused = true;
                            input.ReleaseAll();
                            tell = "paused";
                        }
                    }
                    else if (s.Paused && unchecked(now - s.PausedUntil) > 0)
                    {
                        s.Paused = false;
                        tell = "resumed";
                    }
                }
                if (tell != null)
                {
                    s.Page.SendText(Json(tell));
                    Later(delegate { Draw(); if (bar != null) bar.Paused(s.Paused); });
                }
            }
        }

        private void Use(PageSocket page, Dictionary<string, object> m)
        {
            Session s;
            lock (gate) s = session;
            if (s == null || s.Page != page || s.Over) return;
            object list;
            object[] ev = m.TryGetValue("ev", out list) ? list as object[] : null;
            if (ev == null) return;
            lock (s)
            {
                Injector input = s.Input;
                if (input == null || s.Paused || s.Over) return;
                int n = 0;
                foreach (object o in ev)
                {
                    if (++n > 400) break;
                    object[] e = o as object[];
                    if (e == null || e.Length == 0) continue;
                    string k = e[0] as string;
                    if (k == "m") input.MoveTo(At(e, 1), At(e, 2));
                    else if (k == "d" || k == "u") input.Button((int)At(e, 1), k == "d", At(e, 2), At(e, 3));
                    else if (k == "w") input.Scroll((int)At(e, 1), (int)At(e, 2));
                    else if (k == "k") input.Key(e.Length > 2 ? e[2] as string : null, At(e, 1) == 1);
                    else if (k == "c" || k == "t") input.Type(e.Length > 1 ? Cut(e[1] as string, k == "c" ? 2 : 4000) : "");
                }
            }
        }

        /// <summary>Ends someone's control (page: only if it is that page's).</summary>
        private void EndFor(PageSocket page, string why)
        {
            Session s;
            lock (gate)
            {
                s = session;
                if (s == null || (page != null && s.Page != page)) return;
                session = null;
            }
            s.Over = true;
            lock (s)
            {
                if (s.Input != null) s.Input.ReleaseAll();
            }
            if (why != "gone") s.Page.SendText(Json("off", "why", why));
            if (!quitting)
            {
                Later(delegate
                {
                    HideBar();
                    if (WindowState == FormWindowState.Minimized) WindowState = FormWindowState.Normal;
                    Draw();
                });
            }
            else
            {
                HideBar();
            }
        }

        private void ShowBar(Session s)
        {
            HideBar();
            Screen where = Screen.PrimaryScreen;
            foreach (Screen one in Screen.AllScreens)
            {
                if (string.Equals(one.DeviceName, s.Screen.Device, StringComparison.OrdinalIgnoreCase)) where = one;
            }
            bar = new Bar(s.Who, delegate { EndFor(null, "stopped"); });
            Rectangle work = where.WorkingArea;
            bar.Location = new Point(work.Right - bar.Width - 16, work.Bottom - bar.Height - 16);
            bar.Show();
        }

        private void HideBar()
        {
            if (bar == null) return;
            bar.Close();
            bar = null;
        }

        // ------------------------------------------------------------------
        // Little helpers
        // ------------------------------------------------------------------

        private void Later(MethodInvoker work)
        {
            if (quitting || IsDisposed) return;
            try
            {
                BeginInvoke(work);
            }
            catch (InvalidOperationException)
            {
                // the window is closing
            }
        }

        private static string Json(string type, params string[] pairs)
        {
            Dictionary<string, object> m = new Dictionary<string, object>();
            m["type"] = type;
            for (int i = 0; i + 1 < pairs.Length; i += 2) m[pairs[i]] = pairs[i + 1];
            return new JavaScriptSerializer().Serialize(m);
        }

        private static string Str(Dictionary<string, object> m, string name)
        {
            object v;
            return m.TryGetValue(name, out v) && v is string ? (string)v : "";
        }

        private static double Num(Dictionary<string, object> m, string name)
        {
            object v;
            return m.TryGetValue(name, out v) ? ToNumber(v) : 0;
        }

        private static double At(object[] e, int i)
        {
            return i < e.Length ? ToNumber(e[i]) : 0;
        }

        private static double ToNumber(object v)
        {
            if (v == null || v is string || v is bool) return 0;
            try
            {
                double d = Convert.ToDouble(v, CultureInfo.InvariantCulture);
                return double.IsNaN(d) || double.IsInfinity(d) ? 0 : d;
            }
            catch (Exception)
            {
                return 0;
            }
        }

        private static string Clip(string s, int max)
        {
            if (s == null) return "";
            s = s.Trim();
            return s.Length > max ? s.Substring(0, max) : s;
        }

        /// <summary>Typed text as it is (a space is a space): only the length is limited.</summary>
        private static string Cut(string s, int max)
        {
            if (s == null) return "";
            return s.Length > max ? s.Substring(0, max) : s;
        }
    }

    /// <summary>On top of the shared screen while someone is in control: who, and Stop.</summary>
    public sealed class Bar : Form
    {
        private readonly Label text = new Label();
        private readonly string who;

        public Bar(string who, MethodInvoker stop)
        {
            this.who = who;
            FormBorderStyle = FormBorderStyle.None;
            ShowInTaskbar = false;
            TopMost = true;
            StartPosition = FormStartPosition.Manual;
            BackColor = Color.FromArgb(28, 29, 22);
            AutoScaleDimensions = new SizeF(96f, 96f);
            AutoScaleMode = AutoScaleMode.Dpi;
            ClientSize = new Size(380, 48);
            Text = "Remote control is on"; // its own name, apart from the app's window

            Panel dot = new Panel();
            dot.Bounds = new Rectangle(14, 19, 10, 10);
            dot.BackColor = Color.FromArgb(224, 62, 48);
            Controls.Add(dot);
            text.Bounds = new Rectangle(32, 6, 248, 36);
            text.ForeColor = Color.White;
            text.Font = new Font("Segoe UI", 9f, FontStyle.Bold);
            text.TextAlign = ContentAlignment.MiddleLeft;
            text.AutoEllipsis = true;
            Controls.Add(text);
            FlatButton b = new FlatButton();
            b.Text = "Stop";
            b.Fill = Color.FromArgb(224, 62, 48);
            b.Bounds = new Rectangle(288, 8, 82, 32);
            b.Font = new Font("Segoe UI", 9.75f, FontStyle.Bold);
            b.Click += delegate { stop(); };
            Controls.Add(b);
            Paused(false);
        }

        public void Paused(bool paused)
        {
            text.Text = paused ? "Paused: " + who + " waits while you use your mouse" : who + " is controlling this computer";
        }

        protected override bool ShowWithoutActivation
        {
            get { return true; }
        }

        protected override CreateParams CreateParams
        {
            get
            {
                CreateParams p = base.CreateParams;
                p.ExStyle |= 0x08000000 | 0x00000080; // WS_EX_NOACTIVATE | WS_EX_TOOLWINDOW: it never takes the keyboard away
                return p;
            }
        }
    }

    /// <summary>A screen's number, shown on it while the question is open.</summary>
    public sealed class Badge : Form
    {
        public Badge(string number)
        {
            FormBorderStyle = FormBorderStyle.None;
            ShowInTaskbar = false;
            TopMost = true;
            StartPosition = FormStartPosition.Manual;
            BackColor = Color.FromArgb(255, 212, 59);
            AutoScaleDimensions = new SizeF(96f, 96f);
            AutoScaleMode = AutoScaleMode.Dpi;
            ClientSize = new Size(150, 150);
            Label l = new Label();
            l.Dock = DockStyle.Fill;
            l.Text = number;
            l.TextAlign = ContentAlignment.MiddleCenter;
            l.Font = new Font("Segoe UI", 60f, FontStyle.Bold);
            l.ForeColor = Color.FromArgb(28, 29, 22);
            Controls.Add(l);
        }

        protected override bool ShowWithoutActivation
        {
            get { return true; }
        }

        protected override CreateParams CreateParams
        {
            get
            {
                CreateParams p = base.CreateParams;
                p.ExStyle |= 0x08000000 | 0x00000080 | 0x00000020; // no activating, no taskbar button, clicks go through
                return p;
            }
        }
    }

    /// <summary>A rounded button (as in LemonJuice Streamer).</summary>
    public sealed class FlatButton : Button
    {
        private Color fill = Color.Black;
        private bool over;

        public Color Fill
        {
            get { return fill; }
            set
            {
                if (fill == value) return;
                fill = value;
                Invalidate();
            }
        }

        public FlatButton()
        {
            SetStyle(ControlStyles.UserPaint | ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.ResizeRedraw, true);
            Font = new Font("Segoe UI", 10.5f, FontStyle.Bold);
            Cursor = Cursors.Hand;
        }

        protected override void OnMouseEnter(EventArgs e)
        {
            over = true;
            base.OnMouseEnter(e);
        }

        protected override void OnMouseLeave(EventArgs e)
        {
            over = false;
            base.OnMouseLeave(e);
        }

        protected override void OnPaint(PaintEventArgs e)
        {
            Graphics g = e.Graphics;
            g.SmoothingMode = SmoothingMode.AntiAlias;
            g.Clear(Parent == null ? Color.White : Parent.BackColor);
            int r = Math.Min(24, Height / 2);
            Rectangle b = new Rectangle(1, 1, Width - 3, Height - 3);
            Color c = !Enabled ? Color.FromArgb(195, 193, 173) : over ? ControlPaint.Light(fill, 0.15f) : fill;
            using (GraphicsPath p = new GraphicsPath())
            {
                p.AddArc(b.X, b.Y, r, r, 180, 90);
                p.AddArc(b.Right - r, b.Y, r, r, 270, 90);
                p.AddArc(b.Right - r, b.Bottom - r, r, r, 0, 90);
                p.AddArc(b.X, b.Bottom - r, r, r, 90, 90);
                p.CloseFigure();
                using (SolidBrush brush = new SolidBrush(c)) g.FillPath(brush, p);
                if (Focused && ShowFocusCues)
                {
                    using (Pen pen = new Pen(Color.FromArgb(120, 28, 29, 22), 2f))
                    {
                        pen.Alignment = PenAlignment.Inset;
                        g.DrawPath(pen, p);
                    }
                }
            }
            // dark text on a light fill, white on a dark one (the coral Stop)
            Color text = 0.2126 * c.R + 0.7152 * c.G + 0.0722 * c.B > 150 ? Color.FromArgb(28, 29, 22) : Color.White;
            TextRenderer.DrawText(g, Text, Font, ClientRectangle, text, TextFormatFlags.HorizontalCenter | TextFormatFlags.VerticalCenter | TextFormatFlags.SingleLine);
        }
    }
}
