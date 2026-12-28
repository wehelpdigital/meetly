using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Threading;
using System.Windows.Forms;
using Microsoft.Win32;

namespace Meetly.Streamer
{
    /// <summary>
    /// Setting the app up on this computer, for this Windows account only (no administrator rights),
    /// right where the person saved it: it starts with Windows (by the clock, with no window), and is
    /// in the Start menu and in Settings › Apps. It never copies itself anywhere: security apps take a
    /// file that copies itself and starts the copy for a virus. Opening a newer download takes the
    /// older one's place.
    /// </summary>
    public static class Setup
    {
        private const string RunKey = @"Software\Microsoft\Windows\CurrentVersion\Run";
        private const string AppsKey = @"Software\Microsoft\Windows\CurrentVersion\Uninstall\";

        private static string Me
        {
            get { return Application.ExecutablePath; }
        }

        private static string ShortcutPath
        {
            get { return Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.Programs), App.Name + ".lnk"); }
        }

        /// <summary>The Start menu shortcut 1.0.0 and 1.1.0 made ("Meetly Streamer"): an update removes it.</summary>
        private static string OldShortcutPath
        {
            get { return Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.Programs), App.OldName + ".lnk"); }
        }

        /// <summary>
        /// The start-with-Windows entry keeps the name the first versions gave it, so an update
        /// replaces their entry (a second one would open the app twice as Windows starts).
        /// </summary>
        private static string RunName
        {
            get { return App.OldName; }
        }

        /// <summary>Kept when the person turns starting with Windows off, so an update doesn't turn it on again.</summary>
        private static string OffMarker
        {
            get { return Path.Combine(Account.FolderPath, "start-with-windows-off.txt"); }
        }

        /// <summary>The open app's version, written as it opens and removed as it quits (1.0.0 writes none).</summary>
        private static string OpenFile
        {
            get { return Path.Combine(Account.FolderPath, "open.txt"); }
        }

        /// <summary>Windows opens the app (with no window) when this account signs in.</summary>
        public static bool StartsWithWindows
        {
            get
            {
                using (RegistryKey run = Registry.CurrentUser.OpenSubKey(RunKey))
                {
                    return run != null && run.GetValue(RunName) != null;
                }
            }
            set
            {
                using (RegistryKey run = Registry.CurrentUser.CreateSubKey(RunKey))
                {
                    if (value) run.SetValue(RunName, Command("--background"));
                    else run.DeleteValue(RunName, false);
                }
                if (value) Quietly(delegate { File.Delete(OffMarker); });
                else Quietly(delegate { File.WriteAllText(Path.Combine(Account.Folder, Path.GetFileName(OffMarker)), DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss")); });
            }
        }

        /// <summary>The folder Windows opens the app from, in words: "your Downloads folder", or the folder itself.</summary>
        public static string Where
        {
            get
            {
                string dir = Path.GetDirectoryName(Me);
                string downloads = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.UserProfile), "Downloads");
                if (string.Equals(dir.TrimEnd('\\'), downloads, StringComparison.OrdinalIgnoreCase)) return "your Downloads folder";
                string desktop = Environment.GetFolderPath(Environment.SpecialFolder.DesktopDirectory);
                if (string.Equals(dir.TrimEnd('\\'), desktop.TrimEnd('\\'), StringComparison.OrdinalIgnoreCase)) return "your Desktop";
                return dir;
            }
        }

        private static string Command(string flag)
        {
            string line = "\"" + Me + "\"" + (flag.Length > 0 ? " " + flag : "");
            return App.Extra.Length > 0 ? line + " " + App.Extra : line;
        }

        // ------------------------------------------------------------------
        // Setting up (once the app is ready)
        // ------------------------------------------------------------------

        /// <summary>Settings › Apps, the Start menu, and starting with Windows (unless the person turned that off), all pointing at this file.</summary>
        public static void Register()
        {
            try
            {
                AddToApps();
                AddShortcut();
                if (!File.Exists(OffMarker)) StartsWithWindows = true;
            }
            catch (Exception e)
            {
                Log.Write("Could not set the app up: " + e.GetType().Name + " " + e.Message); // it still works while open
            }
        }

        private static void AddToApps()
        {
            using (RegistryKey k = Registry.CurrentUser.CreateSubKey(AppsKey + App.Id))
            {
                k.SetValue("DisplayName", App.Name);
                k.SetValue("DisplayVersion", App.Version);
                k.SetValue("Publisher", "Dragon Scale Web Company");
                k.SetValue("DisplayIcon", Me + ",0");
                k.SetValue("InstallLocation", Path.GetDirectoryName(Me));
                k.SetValue("UninstallString", Command("--uninstall"));
                k.SetValue("URLInfoAbout", App.Server);
                k.SetValue("InstallDate", DateTime.Now.ToString("yyyyMMdd"));
                k.SetValue("EstimatedSize", (int)(new FileInfo(Me).Length / 1024) + 1, RegistryValueKind.DWord);
                k.SetValue("NoModify", 1, RegistryValueKind.DWord);
                k.SetValue("NoRepair", 1, RegistryValueKind.DWord);
            }
        }

        /// <summary>A Start menu shortcut, through Windows' own scripting object (nothing to ship with the app).</summary>
        private static void AddShortcut()
        {
            if (!string.Equals(OldShortcutPath, ShortcutPath, StringComparison.OrdinalIgnoreCase)) Quietly(delegate { File.Delete(OldShortcutPath); });
            object shell = null, link = null;
            try
            {
                Type type = Type.GetTypeFromProgID("WScript.Shell");
                if (type == null) return;
                shell = Activator.CreateInstance(type);
                link = type.InvokeMember("CreateShortcut", BindingFlags.InvokeMethod, null, shell, new object[] { ShortcutPath });
                Type l = link.GetType();
                l.InvokeMember("TargetPath", BindingFlags.SetProperty, null, link, new object[] { Me });
                l.InvokeMember("Arguments", BindingFlags.SetProperty, null, link, new object[] { App.Extra });
                l.InvokeMember("WorkingDirectory", BindingFlags.SetProperty, null, link, new object[] { Path.GetDirectoryName(Me) });
                l.InvokeMember("Description", BindingFlags.SetProperty, null, link, new object[] { "Sends your LemonJuice meetings live to Facebook, YouTube, TikTok and others" });
                l.InvokeMember("IconLocation", BindingFlags.SetProperty, null, link, new object[] { Me + ",0" });
                l.InvokeMember("Save", BindingFlags.InvokeMethod, null, link, null);
            }
            catch (Exception e)
            {
                Log.Write("No Start menu shortcut: " + e.GetType().Name); // the app works without one
            }
            finally
            {
                if (link != null) Marshal.FinalReleaseComObject(link);
                if (shell != null) Marshal.FinalReleaseComObject(shell);
            }
        }

        // ------------------------------------------------------------------
        // Another copy is open
        // ------------------------------------------------------------------

        /// <summary>This copy opened: says which version it is, for a later download to compare with.</summary>
        public static void Opened()
        {
            Quietly(delegate { File.WriteAllText(Path.Combine(Account.Folder, Path.GetFileName(OpenFile)), App.Version + "\r\n" + Me); });
        }

        public static void Closed()
        {
            Quietly(delegate { File.Delete(OpenFile); });
        }

        /// <summary>
        /// Another copy is open. A newer file takes its place (an update: the open one is asked to
        /// quit); otherwise the open one shows its window. True when this copy should go on.
        /// </summary>
        public static bool TakeOver(bool background)
        {
            if (background) return false; // a start with Windows never replaces the open app
            Version theirs = new Version(1, 0, 0); // 1.0.0 says nothing
            bool hears = false;
            try
            {
                Version said;
                if (File.Exists(OpenFile) && Version.TryParse(File.ReadAllLines(OpenFile)[0].Trim(), out said))
                {
                    theirs = said;
                    hears = true;
                }
            }
            catch (Exception)
            {
                // being written
            }
            if (theirs >= Version.Parse(App.Version))
            {
                Signal.Send("show");
                return false;
            }
            if (CloseRunning(hears)) return true;
            MessageBox.Show(App.Name + " is busy with a live video right now. Open this file again after the live video ends, to update it.", App.Name, MessageBoxButtons.OK, MessageBoxIcon.Information);
            return false;
        }

        public static bool IsRunning()
        {
            return !Free(0);
        }

        /// <summary>Waits up to ms for the open app to close (its mutex to be free).</summary>
        private static bool Free(int ms)
        {
            using (Mutex m = new Mutex(false, App.MutexName))
            {
                bool got;
                try
                {
                    got = m.WaitOne(ms);
                }
                catch (AbandonedMutexException)
                {
                    got = true; // it ended without letting go
                }
                if (got) m.ReleaseMutex();
                return got;
            }
        }

        /// <summary>Asks the open app to quit; false while it is in a live video (it says no).</summary>
        private static bool CloseRunning(bool hears)
        {
            if (!IsRunning()) return true;
            Signal.Send("quit");
            if (Free(hears ? 10000 : 1000)) return true;
            if (App.Dev) return false;
            // the first version (1.0.0) has no signal: close its window, which asks first if it is live
            int me = Process.GetCurrentProcess().Id;
            int session = Process.GetCurrentProcess().SessionId;
            foreach (Process p in Process.GetProcesses())
            {
                try
                {
                    if (p.Id != me && p.SessionId == session && p.ProcessName.StartsWith("MeetlyStreamer", StringComparison.OrdinalIgnoreCase)) p.CloseMainWindow();
                }
                catch (Exception)
                {
                    // gone, or not ours to ask
                }
                finally
                {
                    p.Dispose();
                }
            }
            return Free(20000);
        }

        // ------------------------------------------------------------------
        // Removing (Settings › Apps runs MeetlyStreamer.exe --uninstall)
        // ------------------------------------------------------------------

        public static void Remove()
        {
            if (MessageBox.Show("Remove " + App.Name + " from this computer?\r\n\r\nThis computer is also disconnected from your LemonJuice account. You can download the app again from LemonJuice at any time.", App.Name, MessageBoxButtons.OKCancel, MessageBoxIcon.Question) != DialogResult.OK) return;
            if (IsRunning())
            {
                Signal.Send("quit");
                if (!Free(10000))
                {
                    MessageBox.Show(App.Name + " is busy with a live video. Stop the live video, then remove the app.", App.Name, MessageBoxButtons.OK, MessageBoxIcon.Information);
                    return;
                }
            }
            Account a = Account.Load();
            if (a != null)
            {
                try
                {
                    Api.Post("deactivate", a.Token, new Dictionary<string, object>());
                }
                catch (Exception)
                {
                    // Meetly's settings page can disconnect it too
                }
            }
            using (RegistryKey run = Registry.CurrentUser.OpenSubKey(RunKey, true))
            {
                if (run != null)
                {
                    run.DeleteValue(RunName, false);
                    run.DeleteValue(App.Name, false);
                }
            }
            Quietly(delegate { Registry.CurrentUser.DeleteSubKeyTree(AppsKey + App.Id, false); });
            Quietly(delegate { File.Delete(ShortcutPath); });
            Quietly(delegate { File.Delete(OldShortcutPath); });
            Quietly(delegate { if (Directory.Exists(Account.FolderPath)) Directory.Delete(Account.FolderPath, true); });
            MessageBox.Show(App.Name + " was removed from this computer.\r\n\r\nIts file is still in " + Where + " (" + Path.GetFileName(Me) + "). You can delete it.", App.Name, MessageBoxButtons.OK, MessageBoxIcon.Information);
        }

        private static void Quietly(Action what)
        {
            try
            {
                what();
            }
            catch (Exception)
            {
                // already gone, or not there
            }
        }
    }

    /// <summary>Named events between copies of the app: "show" its window, "quit" (for an update or a removal).</summary>
    public static class Signal
    {
        [DllImport("user32.dll")]
        private static extern bool AllowSetForegroundWindow(int processId);

        public static EventWaitHandle Make(string what)
        {
            return new EventWaitHandle(false, EventResetMode.AutoReset, App.Id + "-" + what + "-" + Environment.UserName);
        }

        public static void Send(string what)
        {
            try
            {
                AllowSetForegroundWindow(-1); // the open app may bring its window to the front
            }
            catch (Exception)
            {
                // an older Windows
            }
            using (EventWaitHandle e = Make(what)) e.Set();
        }
    }
}
