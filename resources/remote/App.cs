using System;
using System.Collections.Generic;
using System.Reflection;
using System.Threading;
using System.Windows.Forms;

[assembly: AssemblyTitle("LemonJuice Remote Control")]
[assembly: AssemblyProduct("LemonJuice Remote Control")]
[assembly: AssemblyDescription("Lets someone in your LemonJuice meeting use your mouse and keyboard, only after you allow it")]
[assembly: AssemblyCompany("Dragon Scale Web Company")]
[assembly: AssemblyCopyright("Dragon Scale Web Company")]
[assembly: AssemblyVersion(Meetly.Remote.App.Version + ".0")]
[assembly: AssemblyFileVersion(Meetly.Remote.App.Version + ".0")]

namespace Meetly.Remote
{
    /// <summary>
    /// LemonJuice Remote Control: the small Windows app that lets someone in a
    /// LemonJuice meeting use this computer's mouse and keyboard while its
    /// screen is shared, after the person at this computer allows it here.
    ///
    /// A web page cannot move the mouse or press keys, so the meeting page
    /// hands what the other person does to this app over a WebSocket on
    /// 127.0.0.1 (LocalServer), and the app does it with Windows' SendInput.
    /// It installs nothing and does not start with Windows: it runs while its
    /// window is open. It never sends anything anywhere: the picture of the
    /// screen goes through the meeting as an ordinary screen share.
    /// </summary>
    public static class App
    {
        public const string Version = "1.0.0";

        /// <summary>The LemonJuice site whose meeting pages may use this app (--server=http://127.0.0.1:8000 while developing).</summary>
        public static string Server = Build.Server;

        /// <summary>Opened with --server: a copy for trying the app against another site, under names of its own.</summary>
        public static bool Dev;

        public static string Name
        {
            get { return Dev ? "LemonJuice Remote Control (test)" : "LemonJuice Remote Control"; }
        }

        public static string Id
        {
            get { return Dev ? "LemonJuiceRemote-test" : "LemonJuiceRemote"; }
        }

        /// <summary>
        /// The pages that may reach this app: the site it was built for and LemonJuice's own addresses
        /// (Build.Sites). A browser always sends the page's real Origin, which a page cannot change.
        /// </summary>
        public static readonly List<string> Origins = new List<string>();

        [STAThread]
        public static void Main(string[] args)
        {
            foreach (string a in args)
            {
                if (!a.StartsWith("--server=", StringComparison.Ordinal)) continue;
                Uri u;
                // plain http only to this computer itself
                if (Uri.TryCreate(a.Substring(9), UriKind.Absolute, out u) && (u.Scheme == "https" || (u.Scheme == "http" && u.IsLoopback)))
                {
                    Server = u.GetLeftPart(UriPartial.Authority);
                    Dev = Server != Build.Server;
                }
            }
            Origins.Add(Server);
            if (!Dev)
            {
                foreach (string site in Build.Sites.Split(new char[] { ' ' }, StringSplitOptions.RemoveEmptyEntries))
                {
                    if (!Origins.Contains(site)) Origins.Add(site);
                }
            }

            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);
            bool only;
            using (Mutex one = new Mutex(true, Id + "-" + Environment.UserName, out only))
            using (EventWaitHandle show = new EventWaitHandle(false, EventResetMode.AutoReset, Id + "-show-" + Environment.UserName))
            {
                if (!only)
                {
                    // opened again: the open app comes to the front instead
                    show.Set();
                    return;
                }
                Application.Run(new MainForm(show));
            }
        }

        /// <summary>Is this page one of LemonJuice's?</summary>
        public static bool Allowed(string origin)
        {
            foreach (string site in Origins)
            {
                if (string.Equals(site, origin, StringComparison.OrdinalIgnoreCase)) return true;
            }
            return false;
        }
    }
}
