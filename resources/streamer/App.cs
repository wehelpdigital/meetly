using System;
using System.Collections;
using System.Collections.Generic;
using System.IO;
using System.Net;
using System.Reflection;
using System.Security.Cryptography;
using System.Text;
using System.Threading;
using System.Web.Script.Serialization;
using System.Windows.Forms;

[assembly: AssemblyTitle("LemonJuice Streamer")]
[assembly: AssemblyProduct("LemonJuice Streamer")]
[assembly: AssemblyDescription("Sends your LemonJuice meeting live to Facebook, YouTube, TikTok and other platforms")]
[assembly: AssemblyCompany("Dragon Scale Web Company")]
[assembly: AssemblyCopyright("Dragon Scale Web Company")]
[assembly: AssemblyVersion(Meetly.Streamer.App.Version + ".0")]
[assembly: AssemblyFileVersion(Meetly.Streamer.App.Version + ".0")]

namespace Meetly.Streamer
{
    public static class App
    {
        public const string Version = "1.2.0";

        /// <summary>The Meetly site this app belongs to (--server=http://127.0.0.1:8000 while developing).</summary>
        public static string Server = Build.Server;

        /// <summary>
        /// Opened with --server: a copy for trying the app against another site. It keeps its
        /// sign-in, its Start menu and Settings › Apps entries and its start with Windows under
        /// names of its own, so it never touches the real app on the same computer.
        /// </summary>
        public static bool Dev;

        /// <summary>The name people see: window, tray, Start menu, Settings › Apps (LemonJuice Streamer since 1.2.0).</summary>
        public static string Name
        {
            get { return Dev ? "LemonJuice Streamer (test)" : "LemonJuice Streamer"; }
        }

        /// <summary>
        /// The name 1.0.0 and 1.1.0 went by. It stays the name of the start-with-Windows entry,
        /// so an update finds and replaces the entry the older version made instead of adding a
        /// second one, and the older Start menu shortcut is removed by it.
        /// </summary>
        public static string OldName
        {
            get { return Dev ? "Meetly Streamer (test)" : "Meetly Streamer"; }
        }

        public static string Id
        {
            get { return Dev ? "MeetlyStreamer-test" : "MeetlyStreamer"; }
        }

        public static string MutexName
        {
            get { return Id + "-" + Environment.UserName; }
        }

        /// <summary>What the installed app is opened with again (Start menu, Windows start-up): the other site, if any.</summary>
        public static string Extra
        {
            get { return Dev ? "--server=" + Server : ""; }
        }

        /// <summary>
        ///   (nothing)       opened by the person: its window opens (a newer file takes the open one's place)
        ///   --background    as Windows starts: no window, only the icon by the clock (the window opens if the licence code is needed)
        ///   --uninstall     Settings › Apps removes it
        /// </summary>
        [STAThread]
        public static void Main(string[] args)
        {
            bool background = false, uninstall = false;
            foreach (string a in args)
            {
                if (a.StartsWith("--server=", StringComparison.Ordinal))
                {
                    Uri u;
                    // plain http only to this computer itself
                    if (Uri.TryCreate(a.Substring(9), UriKind.Absolute, out u) && (u.Scheme == "https" || (u.Scheme == "http" && u.IsLoopback)))
                    {
                        Server = u.GetLeftPart(UriPartial.Authority);
                        Dev = Server != Build.Server;
                    }
                }
                else if (a == "--background")
                {
                    background = true;
                }
                else if (a == "--uninstall")
                {
                    uninstall = true;
                }
            }
            ServicePointManager.SecurityProtocol = SecurityProtocolType.Tls12 | (SecurityProtocolType)12288;
            ServicePointManager.Expect100Continue = false;
            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);
            if (uninstall)
            {
                Setup.Remove();
                return;
            }
            bool only;
            using (Mutex one = new Mutex(true, MutexName, out only))
            {
                if (!only)
                {
                    // opened again (Start menu, the download): the open app shows its window, or this newer file takes its place
                    if (!Setup.TakeOver(background)) return;
                    try
                    {
                        only = one.WaitOne(5000);
                    }
                    catch (AbandonedMutexException)
                    {
                        only = true;
                    }
                    if (!only) return;
                }
                Application.Run(new MainForm(background));
            }
        }
    }

    /// <summary>A small log for support, in the app's folder: never a key, a token or a licence code.</summary>
    public static class Log
    {
        private static readonly object gate = new object();

        public static void Write(string line)
        {
            try
            {
                lock (gate)
                {
                    string file = Path.Combine(Account.Folder, "log.txt");
                    if (File.Exists(file) && new FileInfo(file).Length > 512 * 1024) File.Delete(file);
                    File.AppendAllText(file, DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss") + "  " + line + Environment.NewLine);
                }
            }
            catch (Exception)
            {
                // a full or read-only disk must not stop a live video
            }
        }
    }

    /// <summary>This computer's sign-in, kept in the Windows account's own encrypted storage (DPAPI).</summary>
    public sealed class Account
    {
        public string Token;
        public string Name = "";
        public string Server = "";

        /// <summary>%APPDATA%\Meetly Streamer: the folder keeps the first name, so an update stays signed in.</summary>
        public static string FolderPath
        {
            get { return Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ApplicationData), App.OldName); }
        }

        public static string Folder
        {
            get
            {
                string dir = FolderPath;
                Directory.CreateDirectory(dir);
                return dir;
            }
        }

        private static string FilePath
        {
            get { return Path.Combine(Folder, "account.dat"); }
        }

        public static Account Load()
        {
            try
            {
                byte[] plain = ProtectedData.Unprotect(File.ReadAllBytes(FilePath), null, DataProtectionScope.CurrentUser);
                Account a = new JavaScriptSerializer().Deserialize<Account>(Encoding.UTF8.GetString(plain));
                return a != null && !string.IsNullOrEmpty(a.Token) && a.Server == App.Server ? a : null;
            }
            catch (Exception)
            {
                return null; // never signed in, or another Windows account's file
            }
        }

        public void Save()
        {
            Server = App.Server;
            byte[] plain = Encoding.UTF8.GetBytes(new JavaScriptSerializer().Serialize(this));
            File.WriteAllBytes(FilePath, ProtectedData.Protect(plain, null, DataProtectionScope.CurrentUser));
        }

        public static void Forget()
        {
            try
            {
                File.Delete(FilePath);
            }
            catch (Exception)
            {
                // nothing to forget
            }
        }

        /// <summary>A number for this installation, so Meetly can tell computers apart (made here, not read from the hardware).</summary>
        public static string DeviceId()
        {
            string file = Path.Combine(Folder, "device.txt");
            try
            {
                string known = File.ReadAllText(file).Trim();
                if (known.Length == 32) return known;
            }
            catch (Exception)
            {
                // the first run
            }
            string made = Guid.NewGuid().ToString("N");
            File.WriteAllText(file, made);
            return made;
        }
    }

    /// <summary>Meetly's server said no, or could not be reached: Message is written for people.</summary>
    public class ApiException : Exception
    {
        public readonly int Status;

        public ApiException(string message, int status) : base(message)
        {
            Status = status;
        }
    }

    /// <summary>Calls to Meetly (routes/api.php, streamer/v1): {success, message, data}.</summary>
    public static class Api
    {
        public static Dictionary<string, object> Post(string path, string token, Dictionary<string, object> body)
        {
            HttpWebRequest r = (HttpWebRequest)WebRequest.Create(App.Server + "/api/streamer/v1/" + path);
            r.Method = "POST";
            r.ContentType = "application/json";
            r.Accept = "application/json";
            r.UserAgent = "MeetlyStreamer/" + App.Version;
            r.Timeout = 40000; // the site may have been asleep
            r.ReadWriteTimeout = 40000;
            r.AllowAutoRedirect = false;
            if (token != null) r.Headers["Authorization"] = "Bearer " + token;
            byte[] json = Encoding.UTF8.GetBytes(new JavaScriptSerializer().Serialize(body));
            try
            {
                using (Stream s = r.GetRequestStream()) s.Write(json, 0, json.Length);
                using (HttpWebResponse answer = (HttpWebResponse)r.GetResponse()) return Data(answer);
            }
            catch (WebException e)
            {
                HttpWebResponse answer = e.Response as HttpWebResponse;
                if (answer == null)
                {
                    throw new ApiException("LemonJuice could not be reached. Check your internet connection and try again.", 0);
                }
                using (answer) return Data(answer);
            }
        }

        private static Dictionary<string, object> Data(HttpWebResponse answer)
        {
            int status = (int)answer.StatusCode;
            Dictionary<string, object> all = null;
            using (StreamReader reader = new StreamReader(answer.GetResponseStream(), Encoding.UTF8))
            {
                try
                {
                    all = new JavaScriptSerializer().DeserializeObject(reader.ReadToEnd()) as Dictionary<string, object>;
                }
                catch (ArgumentException)
                {
                    // not JSON: an error page
                }
            }
            if (status >= 200 && status < 300 && all != null)
            {
                object data;
                all.TryGetValue("data", out data);
                return data as Dictionary<string, object> ?? new Dictionary<string, object>();
            }
            string message = Text(all, "message");
            throw new ApiException(message.Length > 0 && status < 500 ? message : "LemonJuice had a problem (" + status + "). Try again in a moment.", status);
        }

        public static string Text(Dictionary<string, object> map, string name)
        {
            object v;
            return map != null && map.TryGetValue(name, out v) && v != null ? v.ToString() : "";
        }

        public static int Number(Dictionary<string, object> map, string name)
        {
            object v;
            if (map == null || !map.TryGetValue(name, out v) || v == null) return 0;
            try
            {
                return Convert.ToInt32(v);
            }
            catch (Exception)
            {
                return 0;
            }
        }

        public static IEnumerable<object> Items(Dictionary<string, object> map, string name)
        {
            object v;
            IEnumerable list = map != null && map.TryGetValue(name, out v) ? v as IEnumerable : null;
            if (list == null || list is string) yield break;
            foreach (object o in list) yield return o;
        }
    }
}
