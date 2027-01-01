using System;
using System.Configuration;
using System.Diagnostics;
using System.IO;
using System.Runtime.InteropServices;
using System.Threading;
using System.Windows.Forms;

namespace Medimine.Mhs
{
    static class Program
    {
        public const string AppName = "Medimine MHS";
        public static readonly string DataFolder = Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), AppName);

        // Lets the window that is already open come to the front.
        [DllImport("user32.dll")]
        static extern bool AllowSetForegroundWindow(int processId);

        [STAThread]
        static void Main()
        {
            using var mutex = new Mutex(true, @"Local\MedimineMHS", out var first);
            using var wake = new EventWaitHandle(false, EventResetMode.AutoReset, @"Local\MedimineMHS.Show");
            if (!first)   // already open: bring that window forward
            {
                AllowSetForegroundWindow(-1);
                wake.Set();
                return;
            }

            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);

            if (!TryReadSite(out var site))
            {
                MessageBox.Show("The site address in MedimineMHS.exe.config is not valid. It must start with https://",
                    AppName, MessageBoxButtons.OK, MessageBoxIcon.Error);
                return;
            }

            var form = new MainForm(site);
            var wait = ThreadPool.RegisterWaitForSingleObject(wake, (_, __) =>
            {
                try { form.BeginInvoke((Action)form.BringForward); }
                catch (InvalidOperationException) { /* window not ready yet, or closing */ }
            }, null, Timeout.Infinite, false);
            Application.Run(form);
            wait.Unregister(null);
        }

        static bool TryReadSite(out Uri site) =>
            Uri.TryCreate(ConfigurationManager.AppSettings["SiteUrl"], UriKind.Absolute, out site)
            && (site.Scheme == Uri.UriSchemeHttps || (site.Scheme == Uri.UriSchemeHttp && site.IsLoopback));

        public static void OpenOutside(string address)
        {
            try { Process.Start(new ProcessStartInfo(address) { UseShellExecute = true }); }
            catch (Exception) { MessageBox.Show("Windows could not open " + address, AppName); }
        }
    }
}
