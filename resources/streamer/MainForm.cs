using System;
using System.Collections.Generic;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Threading;
using System.Web.Script.Serialization;
using System.Windows.Forms;
using Microsoft.Win32;

namespace Meetly.Streamer
{
    /// <summary>
    /// The app's one window, and its icon by the clock. First the licence code
    /// (once); after that the app gets this computer ready by itself, and stays
    /// ready in the background: closing the window keeps it running by the clock.
    /// While a meeting is live the window shows how each platform is doing. The
    /// live video itself is started in the meeting (Studio, Go live), which then
    /// connects to LocalServer.
    /// </summary>
    public sealed class MainForm : Form
    {
        // LemonJuice.io: cream page, warm ink, lemon buttons with dark text, leaf-green links
        private static readonly Color Page = Color.FromArgb(255, 253, 245);
        private static readonly Color Ink = Color.FromArgb(28, 29, 22);
        private static readonly Color Soft = Color.FromArgb(85, 83, 68);
        private static readonly Color Brand = Color.FromArgb(255, 212, 59);
        private static readonly Color Leaf = Color.FromArgb(39, 138, 59);
        private static readonly Color Coral = Color.FromArgb(224, 62, 48);
        private static readonly Color Good = Color.FromArgb(31, 112, 50);
        private static readonly Color Warn = Color.FromArgb(170, 95, 0);

        private readonly Panel signIn = new Panel();
        private readonly Panel main = new Panel();
        private readonly TextBox code = new TextBox();
        private readonly FlatButton activate = new FlatButton();
        private readonly Label signInError = new Label();
        private readonly Label accountName = new Label();
        private readonly FlatButton start = new FlatButton();
        private readonly Label state = new Label();
        private readonly Label hint = new Label();
        private readonly FlowLayoutPanel list = new FlowLayoutPanel();
        private readonly LinkLabel signOut = new LinkLabel();
        private readonly Button quit = new Button();
        private readonly CheckBox withWindows = new CheckBox();
        private readonly Label fromWhere = new Label();
        private bool registered;
        private readonly System.Windows.Forms.Timer clock = new System.Windows.Forms.Timer();
        private readonly NotifyIcon tray = new NotifyIcon();
        private readonly ManualResetEvent closing = new ManualResetEvent(false);
        private Icon iconReady, iconLive, iconWaiting;
        private string trayState = "";

        /// <summary>False while the app runs with no window (started with Windows, or the window was closed).</summary>
        private bool allowShow;
        private bool quitting;
        private DateTime nextTry = DateTime.MinValue;
        private DateTime nextBeat = DateTime.MaxValue;

        private Account account;
        private LocalServer server;
        private bool busy;
        private string problem = "";
        private List<string> origins = new List<string>();

        private readonly object gate = new object();
        private LiveSession session;
        private bool claiming;
        private PageSocket page;

        public MainForm(bool background)
        {
            allowShow = !background;
            Text = App.Name;
            Font = new Font("Segoe UI", 9.75f);
            BackColor = Page;
            ForeColor = Ink;
            AutoScaleDimensions = new SizeF(96f, 96f);
            AutoScaleMode = AutoScaleMode.Dpi;
            ClientSize = new Size(400, 520);
            FormBorderStyle = FormBorderStyle.FixedSingle;
            MaximizeBox = false;
            StartPosition = FormStartPosition.CenterScreen;
            Icon = Icon.ExtractAssociatedIcon(Application.ExecutablePath);

            Label title = Make(App.Name, 15f, FontStyle.Bold, Ink, new Rectangle(24, 20, 240, 32)); // stops short of the version
            title.AutoEllipsis = true;
            Controls.Add(title);
            Label version = Make("Version " + App.Version, 8.25f, FontStyle.Regular, Soft, new Rectangle(266, 31, 110, 20));
            version.TextAlign = ContentAlignment.TopRight;
            Controls.Add(version);
            version.BringToFront();

            BuildSignIn();
            BuildMain();
            Controls.Add(signIn);
            Controls.Add(main);

            clock.Interval = 1000;
            clock.Tick += delegate { Tick(); };
            clock.Start();

            account = Account.Load();
            if (account == null) allowShow = true; // the licence code is needed: nothing can happen in the background yet
            Setup.Opened();
            BuildTray();
            Listen();
            SystemEvents.PowerModeChanged += Woke;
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

        private void BuildSignIn()
        {
            signIn.Bounds = new Rectangle(0, 60, 400, 460);
            signIn.Controls.Add(Make("Connect this computer", 12f, FontStyle.Bold, Ink, new Rectangle(24, 16, 352, 26)));
            signIn.Controls.Add(Make("Type the licence code from your LemonJuice account. You’ll find it in LemonJuice under Settings › Live streaming.", 9.75f, FontStyle.Regular, Soft, new Rectangle(24, 46, 352, 58)));
            Label label = Make("Licence code", 9.75f, FontStyle.Bold, Ink, new Rectangle(24, 112, 352, 20));
            signIn.Controls.Add(label);
            code.Bounds = new Rectangle(24, 136, 352, 32);
            code.Font = new Font("Consolas", 12f);
            code.CharacterCasing = CharacterCasing.Upper;
            code.MaxLength = 40;
            code.AccessibleName = "Licence code";
            code.KeyDown += delegate(object s, KeyEventArgs e)
            {
                if (e.KeyCode != Keys.Enter) return;
                e.SuppressKeyPress = true;
                Activate_();
            };
            signIn.Controls.Add(code);
            activate.Text = "Connect";
            activate.Bounds = new Rectangle(24, 182, 352, 44);
            activate.Fill = Brand;
            activate.Click += delegate { Activate_(); };
            signIn.Controls.Add(activate);
            signInError.Bounds = new Rectangle(24, 238, 352, 90);
            signInError.ForeColor = Coral;
            signIn.Controls.Add(signInError);
            LinkLabel open = new LinkLabel();
            open.Text = "Open LemonJuice settings";
            open.LinkColor = Leaf;
            open.Bounds = new Rectangle(24, 400, 352, 22);
            open.LinkClicked += delegate { OpenSettings(); };
            signIn.Controls.Add(open);
        }

        private void BuildMain()
        {
            main.Bounds = new Rectangle(0, 60, 400, 460);
            accountName.Bounds = new Rectangle(24, 0, 352, 22);
            accountName.ForeColor = Soft;
            accountName.AutoEllipsis = true;
            main.Controls.Add(accountName);
            start.Bounds = new Rectangle(24, 36, 352, 60);
            start.Font = new Font("Segoe UI", 14f, FontStyle.Bold);
            start.Click += delegate { Press(); };
            main.Controls.Add(start);
            state.Bounds = new Rectangle(24, 112, 352, 28);
            state.Font = new Font("Segoe UI", 12f, FontStyle.Bold);
            main.Controls.Add(state);
            hint.Bounds = new Rectangle(24, 142, 352, 62);
            hint.ForeColor = Soft;
            main.Controls.Add(hint);
            list.Bounds = new Rectangle(24, 208, 352, 200);
            list.FlowDirection = FlowDirection.TopDown;
            list.WrapContents = false;
            list.AutoScroll = true;
            main.Controls.Add(list);
            fromWhere.Bounds = new Rectangle(24, 336, 352, 50);
            fromWhere.ForeColor = Soft;
            fromWhere.Font = new Font("Segoe UI", 8.25f);
            fromWhere.Text = "Keep the file " + System.IO.Path.GetFileName(Application.ExecutablePath) + " in " + Setup.Where + ": Windows starts the app from there.";
            main.Controls.Add(fromWhere);
            withWindows.Text = "Start when Windows starts";
            withWindows.Bounds = new Rectangle(24, 386, 352, 24);
            withWindows.ForeColor = Ink;
            withWindows.Click += delegate
            {
                try
                {
                    Setup.StartsWithWindows = withWindows.Checked;
                }
                catch (Exception e)
                {
                    Log.Write("Could not change starting with Windows: " + e.GetType().Name);
                }
                withWindows.Checked = Setup.StartsWithWindows;
            };
            main.Controls.Add(withWindows);
            signOut.Text = "Use another licence code";
            signOut.LinkColor = Leaf;
            signOut.Bounds = new Rectangle(24, 420, 240, 22);
            signOut.LinkClicked += delegate { SignOut(); };
            main.Controls.Add(signOut);
            // a quiet text button (a link-like look; works with the keyboard too)
            quit.Text = "Quit";
            quit.FlatStyle = FlatStyle.Flat;
            quit.FlatAppearance.BorderSize = 0;
            quit.FlatAppearance.MouseOverBackColor = Color.FromArgb(239, 239, 229);
            quit.FlatAppearance.MouseDownBackColor = Color.FromArgb(223, 222, 207);
            quit.BackColor = Page;
            quit.ForeColor = Soft;
            quit.Cursor = Cursors.Hand;
            quit.AutoSize = true;
            quit.AutoSizeMode = AutoSizeMode.GrowAndShrink;
            quit.Location = new Point(330, 416);
            quit.Click += delegate { Quit(false); };
            main.Controls.Add(quit);
            quit.Left = 380 - quit.PreferredSize.Width; // at the right edge
        }

        // ------------------------------------------------------------------
        // The icon by the clock, and showing or hiding the window
        // ------------------------------------------------------------------

        private void BuildTray()
        {
            Size small = SystemInformation.SmallIconSize;
            iconReady = Badge(Icon, small, Color.Empty);
            iconLive = Badge(Icon, small, Coral);
            iconWaiting = Badge(Icon, small, Color.FromArgb(214, 102, 0)); // orange that shows on the yellow icon
            tray.Icon = iconWaiting;
            tray.Text = App.Name;
            ContextMenuStrip menu = new ContextMenuStrip();
            ToolStripItem open = menu.Items.Add("Open " + App.Name, null, delegate { ShowWindow(); });
            open.Font = new Font(menu.Font, FontStyle.Bold);
            menu.Items.Add("LemonJuice settings", null, delegate { OpenSettings(); });
            menu.Items.Add(new ToolStripSeparator());
            ToolStripMenuItem startup = new ToolStripMenuItem("Start when Windows starts");
            startup.Click += delegate
            {
                try
                {
                    Setup.StartsWithWindows = !Setup.StartsWithWindows;
                }
                catch (Exception e)
                {
                    Log.Write("Could not change starting with Windows: " + e.GetType().Name);
                }
            };
            menu.Items.Add(startup);
            menu.Items.Add(new ToolStripSeparator());
            menu.Items.Add("Quit " + App.Name, null, delegate { Quit(false); });
            menu.Opening += delegate { startup.Checked = Setup.StartsWithWindows; };
            tray.ContextMenuStrip = menu;
            tray.MouseClick += delegate(object s, MouseEventArgs e)
            {
                if (e.Button == MouseButtons.Left) ShowWindow();
            };
            tray.BalloonTipClicked += delegate { ShowWindow(); };
            tray.Visible = true;
        }

        /// <summary>The app's icon at the clock's size, with a coloured dot at its corner (live, or not ready yet).</summary>
        private static Icon Badge(Icon app, Size size, Color dot)
        {
            using (Bitmap b = new Bitmap(size.Width, size.Height))
            {
                using (Graphics g = Graphics.FromImage(b))
                {
                    g.InterpolationMode = InterpolationMode.HighQualityBicubic;
                    g.SmoothingMode = SmoothingMode.AntiAlias;
                    g.PixelOffsetMode = PixelOffsetMode.HighQuality;
                    using (Bitmap picture = app.ToBitmap()) g.DrawImage(picture, new Rectangle(0, 0, size.Width, size.Height));
                    if (!dot.IsEmpty)
                    {
                        int d = Math.Max(6, size.Width * 9 / 16);
                        Rectangle at = new Rectangle(size.Width - d, size.Height - d, d - 1, d - 1);
                        using (SolidBrush fill = new SolidBrush(dot)) g.FillEllipse(fill, at);
                        using (Pen ring = new Pen(Color.White, Math.Max(1f, size.Width / 16f))) g.DrawEllipse(ring, at);
                    }
                }
                return Icon.FromHandle(b.GetHicon());
            }
        }

        protected override void SetVisibleCore(bool value)
        {
            if (!allowShow)
            {
                value = false; // running by the clock: Application.Run must not show the window
                if (!IsHandleCreated) CreateHandle();
            }
            base.SetVisibleCore(value);
        }

        private void ShowWindow()
        {
            allowShow = true;
            withWindows.Checked = Setup.StartsWithWindows;
            Show();
            if (WindowState == FormWindowState.Minimized) WindowState = FormWindowState.Normal;
            Activate();
        }

        /// <summary>Another copy of the app asks this one to show its window, or to quit (to be updated or removed).</summary>
        private void Listen()
        {
            EventWaitHandle show = Signal.Make("show");
            EventWaitHandle quitAsked = Signal.Make("quit");
            Thread t = new Thread(delegate()
            {
                WaitHandle[] all = new WaitHandle[] { closing, show, quitAsked };
                for (;;)
                {
                    int which = WaitHandle.WaitAny(all);
                    if (which == 0) break;
                    if (which == 1) Later(ShowWindow);
                    else Later(delegate { Quit(true); });
                }
                show.Close();
                quitAsked.Close();
            });
            t.IsBackground = true;
            t.Start();
        }

        /// <summary>Quits for real. Asked by the person (Quit), it asks first while live; asked by an update or a removal, it waits for the live video to end.</summary>
        private void Quit(bool asked)
        {
            LiveSession live;
            lock (gate) live = session;
            if (live != null)
            {
                if (asked) return;
                ShowWindow();
                if (MessageBox.Show(this, "The live video ends on every platform when this app closes.", "Quit and end the live video?", MessageBoxButtons.OKCancel, MessageBoxIcon.Warning) != DialogResult.OK) return;
            }
            quitting = true;
            Close();
        }

        private void Woke(object sender, PowerModeChangedEventArgs e)
        {
            if (e.Mode != PowerModes.Resume) return;
            Later(delegate
            {
                // after sleep the internet may take a moment to come back
                nextTry = DateTime.UtcNow.AddSeconds(5);
                if (server != null) nextBeat = DateTime.UtcNow.AddSeconds(20);
            });
        }

        private static void OpenSettings()
        {
            System.Diagnostics.Process.Start(App.Server + "/settings/streaming");
        }

        // ------------------------------------------------------------------
        // What the window shows
        // ------------------------------------------------------------------

        private void Later(Action what)
        {
            try
            {
                if (IsHandleCreated && !IsDisposed) BeginInvoke(what);
            }
            catch (InvalidOperationException)
            {
                // the window is closing
            }
        }

        private void Draw()
        {
            LiveSession live;
            lock (gate) live = session;
            DrawTray(live);
            signIn.Visible = account == null;
            main.Visible = account != null;
            if (account == null)
            {
                activate.Enabled = !busy;
                activate.Text = busy ? "Connecting…" : "Connect";
                signInError.Text = problem;
                return;
            }
            accountName.Text = "Connected to " + account.Name;
            signOut.Visible = live == null && !busy;
            start.Enabled = !busy;
            if (live != null)
            {
                TimeSpan t = DateTime.UtcNow - live.StartedAt;
                start.Text = "Stop the live video";
                start.Fill = Coral;
                state.Text = "● LIVE  " + ((int)t.TotalHours > 0 ? (int)t.TotalHours + ":" : "") + t.ToString("mm\\:ss");
                state.ForeColor = Coral;
                hint.Text = live.Title + "\r\nKeep the meeting’s tab open. You can close this window: the live video goes on.";
            }
            else if (server != null)
            {
                state.Text = "Ready";
                state.ForeColor = Good;
                hint.Text = "Go live from your meeting in Chrome or Edge on this computer: Studio › Go live.\r\n\r\nYou can close this window. " + App.Name + " stays ready in the background, with its icon by the clock" + (withWindows.Checked ? ", and starts by itself with Windows." : ".");
            }
            else if (busy)
            {
                state.Text = "Getting ready…";
                state.ForeColor = Soft;
                hint.Text = "";
            }
            else
            {
                start.Text = "Try again";
                start.Fill = Brand;
                state.Text = "Not ready";
                state.ForeColor = Coral;
                hint.Text = (problem.Length > 0 ? problem : "LemonJuice could not be reached.") + "\r\nIt tries again by itself.";
            }
            withWindows.Visible = fromWhere.Visible = live == null;
            list.Visible = live != null; // the platforms' list would cover them
            // the big button is there only to stop a live video, or to try again now
            bool button = live != null || (server == null && !busy);
            start.Visible = button;
            state.Top = button ? 112 : 36;
            hint.Top = state.Bottom + 2;
            hint.Height = live != null ? 62 : 150;
            DrawTargets(live);
        }

        private void DrawTray(LiveSession live)
        {
            string now = live != null ? "live" : server != null ? "ready" : "waiting";
            if (now == trayState) return;
            trayState = now;
            tray.Icon = now == "live" ? iconLive : now == "ready" ? iconReady : iconWaiting;
            tray.Text = App.Name + (now == "live" ? " · Live" : now == "ready" ? " · Ready" : account == null ? " · Type your licence code" : " · Not ready yet");
        }

        /// <summary>Every second: what the window shows, getting ready again when that failed, and telling Meetly now and then that it is still ready.</summary>
        private void Tick()
        {
            DateTime now = DateTime.UtcNow;
            if (account != null && server == null && !busy && now >= nextTry) GetReady();
            else if (server != null && !busy && now >= nextBeat) Beat();
            Draw();
        }

        private void DrawTargets(LiveSession live)
        {
            int count = live == null ? 0 : live.Targets.Count;
            if (list.Controls.Count != count)
            {
                list.Controls.Clear();
                for (int i = 0; i < count; i++)
                {
                    Label l = new Label();
                    l.AutoSize = false;
                    l.Size = new Size(list.ClientSize.Width - 22, Scaled(40));
                    l.AutoEllipsis = true;
                    list.Controls.Add(l);
                }
            }
            for (int i = 0; i < count; i++)
            {
                LiveTarget t = live.Targets[i];
                Label l = (Label)list.Controls[i];
                int behind = t.BehindMs;
                string text = t.Info.Name + "\r\n";
                Color color = Good;
                switch (t.Status)
                {
                    case "live":
                        text += behind > 2500 ? "Live, but your internet is slow" : "Live";
                        if (behind > 2500) color = Warn;
                        break;
                    case "retrying":
                        text += "Connecting again. " + t.Error;
                        color = Warn;
                        break;
                    case "failed":
                        text += t.Error;
                        color = Coral;
                        break;
                    case "ended":
                        text += "Ended";
                        color = Soft;
                        break;
                    default:
                        text += "Connecting…";
                        color = Soft;
                        break;
                }
                int tall = Scaled(t.Error.Length > 0 && (t.Status == "retrying" || t.Status == "failed") ? 58 : 40); // the reason gets two lines
                if (l.Height != tall) l.Height = tall;
                if (l.Text != text) l.Text = text;
                l.ForeColor = color;
            }
        }

        private int Scaled(int px)
        {
            using (Graphics g = CreateGraphics()) return (int)(px * g.DpiY / 96f);
        }

        // ------------------------------------------------------------------
        // The licence code
        // ------------------------------------------------------------------

        private void Activate_()
        {
            string typed = code.Text.Trim();
            if (busy) return;
            if (typed.Length < 8)
            {
                problem = "Type the whole licence code.";
                Draw();
                return;
            }
            busy = true;
            problem = "";
            Draw();
            Work(delegate
            {
                Dictionary<string, object> body = new Dictionary<string, object>();
                body["code"] = typed;
                body["device_id"] = Account.DeviceId();
                body["device_name"] = Environment.MachineName;
                body["version"] = App.Version;
                Dictionary<string, object> data = Api.Post("activate", null, body);
                Account made = new Account();
                made.Token = Api.Text(data, "token");
                made.Name = Api.Text(data, "account");
                made.Save();
                Later(delegate
                {
                    account = made;
                    code.Text = "";
                    nextTry = DateTime.MinValue; // and get ready straight away
                });
                Log.Write("Connected to an account");
            });
        }

        private void SignOut()
        {
            string token = account == null ? null : account.Token;
            if (server != null) server.Stop();
            server = null;
            Account.Forget();
            account = null;
            problem = "";
            Draw();
            if (token == null) return;
            Thread t = new Thread(delegate()
            {
                try
                {
                    Api.Post("deactivate", token, new Dictionary<string, object>());
                }
                catch (Exception)
                {
                    // Meetly's settings page can disconnect this computer too
                }
            });
            t.IsBackground = true;
            t.Start();
        }

        /// <summary>Runs something slow off the window's thread; what went wrong shows in the window.</summary>
        private void Work(Action what)
        {
            Thread t = new Thread(delegate()
            {
                string error = "";
                bool signedOut = false;
                try
                {
                    what();
                }
                catch (ApiException e)
                {
                    error = e.Message;
                    signedOut = e.Status == 401;
                }
                catch (Exception e)
                {
                    error = e is InvalidOperationException ? e.Message : "Something went wrong. Try again.";
                    Log.Write("Problem: " + e.GetType().Name + " " + e.Message);
                }
                Later(delegate
                {
                    busy = false;
                    problem = error;
                    if (signedOut)
                    {
                        Account.Forget();
                        account = null;
                        ShowWindow();
                    }
                    Draw();
                });
            });
            t.IsBackground = true;
            t.Start();
        }

        // ------------------------------------------------------------------
        // Start and Stop
        // ------------------------------------------------------------------

        /// <summary>The big button: stops the live video, or tries to get ready again now.</summary>
        private void Press()
        {
            if (busy) return;
            LiveSession live;
            lock (gate) live = session;
            if (live != null)
            {
                if (MessageBox.Show(this, "The live video ends on every platform. Your meeting goes on.", "Stop the live video?", MessageBoxButtons.OKCancel, MessageBoxIcon.Warning) == DialogResult.OK)
                {
                    EndPage();
                }
                return;
            }
            if (server == null) GetReady();
        }

        /// <summary>Opens the connection for meeting pages and tells Meetly this computer is ready (tried again every 30 seconds until it works).</summary>
        private void GetReady()
        {
            if (busy || account == null || server != null) return;
            busy = true;
            nextTry = DateTime.UtcNow.AddSeconds(30);
            Draw();
            string token = account.Token;
            Work(delegate
            {
                LocalServer made = new LocalServer(Allowed, Serve);
                made.Start();
                try
                {
                    Dictionary<string, object> body = new Dictionary<string, object>();
                    body["ready"] = true;
                    body["port"] = made.Port;
                    body["version"] = App.Version;
                    Dictionary<string, object> data = Api.Post("ready", token, body);
                    List<string> sites = new List<string>();
                    foreach (object o in Api.Items(data, "origins")) sites.Add(o.ToString());
                    origins = sites;
                }
                catch (Exception)
                {
                    made.Stop();
                    throw;
                }
                Log.Write("Ready on port " + made.Port);
                Later(delegate
                {
                    server = made;
                    nextBeat = DateTime.UtcNow.AddMinutes(10);
                    if (registered) return;
                    registered = true;
                    Setup.Register(); // the Start menu, Settings › Apps and starting with Windows, pointing at this file
                    withWindows.Checked = Setup.StartsWithWindows;
                });
            });
        }

        /// <summary>Every 10 minutes: still ready. A licence code made new meanwhile shows the window, to type the new one.</summary>
        private void Beat()
        {
            nextBeat = DateTime.UtcNow.AddMinutes(10);
            LocalServer running = server;
            string token = account == null ? null : account.Token;
            LiveSession live;
            lock (gate) live = session;
            if (running == null || token == null || live != null) return;
            Thread t = new Thread(delegate()
            {
                try
                {
                    Dictionary<string, object> body = new Dictionary<string, object>();
                    body["ready"] = true;
                    body["port"] = running.Port;
                    body["version"] = App.Version;
                    Dictionary<string, object> data = Api.Post("ready", token, body);
                    List<string> sites = new List<string>();
                    foreach (object o in Api.Items(data, "origins")) sites.Add(o.ToString());
                    if (sites.Count > 0) origins = sites;
                }
                catch (ApiException e)
                {
                    if (e.Status == 401)
                    {
                        Later(delegate
                        {
                            if (account == null || account.Token != token) return;
                            SignOut();
                            problem = e.Message;
                            ShowWindow();
                            Draw();
                        });
                    }
                }
                catch (Exception)
                {
                    // the internet is away for a moment: still ready on this computer
                }
            });
            t.IsBackground = true;
            t.Start();
        }

        private void Tell(bool ready, int port)
        {
            string token = account == null ? null : account.Token;
            if (token == null) return;
            Thread t = new Thread(delegate()
            {
                try
                {
                    Dictionary<string, object> body = new Dictionary<string, object>();
                    body["ready"] = ready;
                    body["port"] = port;
                    body["version"] = App.Version;
                    Api.Post("ready", token, body);
                }
                catch (Exception)
                {
                    // Meetly finds out when a meeting tries to connect
                }
            });
            t.IsBackground = true;
            t.Start();
            if (!ready) t.Join(2500); // closing the app: give it a moment to say so
        }

        private bool Allowed(string origin)
        {
            List<string> sites = origins;
            foreach (string site in sites)
            {
                if (string.Equals(site, origin, StringComparison.OrdinalIgnoreCase)) return true;
            }
            return false;
        }

        private void EndPage()
        {
            PageSocket p;
            lock (gate) p = page;
            if (p != null) p.Close(); // Serve() sees the page go and ends the live video
        }

        // ------------------------------------------------------------------
        // A live video (on the page's own thread)
        // ------------------------------------------------------------------

        private static string Json(object o)
        {
            return new JavaScriptSerializer().Serialize(o);
        }

        private static Dictionary<string, object> Say(string type, string message)
        {
            Dictionary<string, object> m = new Dictionary<string, object>();
            m["type"] = type;
            if (message != null) m["message"] = message;
            return m;
        }

        private void Serve(PageSocket socket, string ticket)
        {
            string token = account == null ? null : account.Token;
            lock (gate)
            {
                if (session != null || claiming || token == null)
                {
                    socket.SendText(Json(Say("error", App.Name + " is busy with another live video. Stop that one first.")));
                    socket.Close();
                    return;
                }
                claiming = ticket.Length > 0;
            }
            if (ticket.Length == 0)
            {
                // the page asks if the app is open on this computer, before it makes the live video on the platforms
                Dictionary<string, object> hello = Say("hello", null);
                hello["version"] = App.Version;
                socket.SendText(Json(hello));
                socket.Close();
                return;
            }
            LiveSession live = null;
            AutoResetEvent wake = new AutoResetEvent(false);
            try
            {
                Dictionary<string, object> ask = new Dictionary<string, object>();
                ask["ticket"] = ticket;
                Dictionary<string, object> data = Api.Post("claim", token, ask);
                List<TargetInfo> targets = new List<TargetInfo>();
                foreach (object o in Api.Items(data, "targets"))
                {
                    Dictionary<string, object> t = o as Dictionary<string, object>;
                    TargetInfo info = new TargetInfo();
                    info.Id = Api.Text(t, "id");
                    info.Name = Api.Text(t, "name");
                    info.Server = Api.Text(t, "server");
                    info.Key = Api.Text(t, "key");
                    targets.Add(info);
                }
                live = new LiveSession(Api.Text(data, "id"), Api.Text(data, "title"), targets, delegate { wake.Set(); });
                lock (gate)
                {
                    session = live;
                    page = socket;
                }
                Log.Write("Live video " + live.StreamId + " to " + targets.Count + " platform(s)");
            }
            catch (ApiException e)
            {
                socket.SendText(Json(Say("error", e.Message)));
                socket.Close();
                if (e.Status == 401)
                {
                    Later(delegate // a new licence code, or this computer was disconnected in Meetly
                    {
                        SignOut();
                        problem = e.Message;
                        ShowWindow();
                        Draw();
                    });
                }
                return;
            }
            finally
            {
                lock (gate) claiming = false;
            }

            live.Start();
            Later(Draw);
            ManualResetEvent over = new ManualResetEvent(false);
            Thread reporter = new Thread(delegate() { Report(live, token, socket, wake, over); });
            reporter.IsBackground = true;
            reporter.Start();

            try
            {
                socket.SendText(Json(Say("ready", null)));
                for (;;)
                {
                    bool text;
                    byte[] message = socket.Receive(out text);
                    if (message == null) break;
                    if (text)
                    {
                        Dictionary<string, object> m = new JavaScriptSerializer().DeserializeObject(System.Text.Encoding.UTF8.GetString(message)) as Dictionary<string, object>;
                        string type = Api.Text(m, "type");
                        if (type == "stop") break;
                        if (type == "config") live.Configure(ReadConfig(m));
                    }
                    else if (message.Length > 5 && message[0] >= 1 && message[0] <= 3)
                    {
                        uint ts = (uint)(message[1] << 24 | message[2] << 16 | message[3] << 8 | message[4]);
                        live.Frame(message[0], ts, message, 5, message.Length - 5);
                    }
                }
            }
            catch (Exception e)
            {
                Log.Write("The page sent something unexpected: " + e.GetType().Name);
            }

            live.Stop();
            over.Set();
            reporter.Join(20000);
            socket.Close();
            lock (gate)
            {
                session = null;
                page = null;
            }
            Log.Write("Live video " + live.StreamId + " ended");
            Later(Draw);
        }

        private static VideoConfig ReadConfig(Dictionary<string, object> m)
        {
            VideoConfig c = new VideoConfig();
            c.Width = Api.Number(m, "width");
            c.Height = Api.Number(m, "height");
            c.Fps = Api.Number(m, "fps");
            c.VideoKbps = Api.Number(m, "videoKbps");
            c.AudioKbps = Api.Number(m, "audioKbps");
            c.SampleRate = Api.Number(m, "sampleRate");
            c.Channels = Api.Number(m, "channels");
            c.Avc = Convert.FromBase64String(Api.Text(m, "avc"));
            c.Aac = Convert.FromBase64String(Api.Text(m, "aac"));
            return c;
        }

        /// <summary>Tells the page every second how each platform is doing, and Meetly whenever that changes (and once a minute).</summary>
        private void Report(LiveSession live, string token, PageSocket socket, AutoResetEvent wake, ManualResetEvent over)
        {
            string last = "";
            DateTime told = DateTime.MinValue;
            Dictionary<string, long> before = new Dictionary<string, long>();
            WaitHandle[] either = new WaitHandle[] { over, wake };
            for (;;)
            {
                bool ended = WaitHandle.WaitAny(either, 1000) == 0;
                List<object> full = new List<object>();
                List<object> brief = new List<object>();
                foreach (LiveTarget t in live.Targets)
                {
                    Dictionary<string, object> b = new Dictionary<string, object>();
                    b["id"] = t.Info.Id;
                    b["status"] = t.Status;
                    b["error"] = t.Error;
                    brief.Add(b);
                    Dictionary<string, object> f = new Dictionary<string, object>(b);
                    long sent = t.SentBytes, was;
                    before.TryGetValue(t.Info.Id, out was);
                    before[t.Info.Id] = sent;
                    f["behindMs"] = t.BehindMs;
                    f["kbps"] = (sent - was) * 8 / 1000;
                    f["dropped"] = t.Dropped;
                    full.Add(f);
                }
                Dictionary<string, object> stats = Say("stats", null);
                stats["targets"] = full;
                try
                {
                    socket.SendText(Json(stats));
                }
                catch (Exception)
                {
                    // the page is gone: Serve() ends the live video
                }
                string now = Json(brief);
                if (ended || now != last || (DateTime.UtcNow - told).TotalSeconds >= 60)
                {
                    Dictionary<string, object> body = new Dictionary<string, object>();
                    body["id"] = live.StreamId;
                    body["targets"] = brief;
                    body["ended"] = ended;
                    for (int attempt = 0; attempt < (ended ? 3 : 1); attempt++)
                    {
                        try
                        {
                            Dictionary<string, object> answer = Api.Post("report", token, body);
                            if (Api.Text(answer, "stop") == "True" && !ended) socket.Close(); // ended from elsewhere
                            last = now;
                            break;
                        }
                        catch (ApiException e)
                        {
                            Log.Write("Meetly did not take the report: " + e.Status);
                            if (e.Status > 0 && e.Status < 500) break;
                        }
                    }
                    told = DateTime.UtcNow;
                }
                if (ended) return;
            }
        }

        // ------------------------------------------------------------------

        protected override void OnFormClosing(FormClosingEventArgs e)
        {
            if (!quitting && e.CloseReason == CloseReason.UserClosing)
            {
                // the window's X: the app keeps running by the clock, ready for the next live video
                e.Cancel = true;
                allowShow = false;
                Hide();
                FirstTimeHidden();
                return;
            }
            // Quit, or Windows is shutting down
            LiveSession live;
            lock (gate) live = session;
            clock.Stop();
            if (live != null)
            {
                EndPage();
                for (int i = 0; i < 80; i++)
                {
                    lock (gate)
                    {
                        if (session == null) break;
                    }
                    Thread.Sleep(100);
                }
            }
            if (server != null)
            {
                server.Stop();
                server = null;
                Tell(false, 0);
            }
            closing.Set();
            SystemEvents.PowerModeChanged -= Woke;
            tray.Visible = false;
            base.OnFormClosing(e);
        }

        protected override void OnFormClosed(FormClosedEventArgs e)
        {
            tray.Dispose();
            Setup.Closed();
            base.OnFormClosed(e);
        }

        /// <summary>The first time the window is closed, a note says where the app went.</summary>
        private void FirstTimeHidden()
        {
            string seen = System.IO.Path.Combine(Account.Folder, "by-the-clock.txt");
            try
            {
                if (System.IO.File.Exists(seen)) return;
                System.IO.File.WriteAllText(seen, DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss"));
            }
            catch (Exception)
            {
                return;
            }
            tray.ShowBalloonTip(8000, App.Name + " is still on", "It waits by the clock, ready for your next live video, and starts by itself with Windows. Right-click its icon to quit. (No icon? Click ^ by the clock.)", ToolTipIcon.Info);
        }
    }

    /// <summary>A plain rounded button in one colour.</summary>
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
            // dark text on a light fill (the lemon button), white on a dark one (the coral Stop)
            Color text = 0.2126 * c.R + 0.7152 * c.G + 0.0722 * c.B > 150 ? Color.FromArgb(28, 29, 22) : Color.White;
            TextRenderer.DrawText(g, Text, Font, ClientRectangle, text, TextFormatFlags.HorizontalCenter | TextFormatFlags.VerticalCenter | TextFormatFlags.SingleLine);
        }
    }
}
