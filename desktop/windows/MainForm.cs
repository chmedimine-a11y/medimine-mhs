using System;
using System.Drawing;
using System.IO;
using System.Threading.Tasks;
using System.Windows.Forms;
using Microsoft.Web.WebView2.Core;
using Microsoft.Web.WebView2.WinForms;

namespace Medimine.Mhs
{
    /// <summary>One window: a slim toolbar above the live MHS site.</summary>
    sealed class MainForm : Form
    {
        static readonly Color Ink = Color.FromArgb(0x18, 0x38, 0x44);
        static readonly Color Teal = Color.FromArgb(0x08, 0x7d, 0x75);

        readonly Uri site;
        readonly WebView2 web = new WebView2 { Dock = DockStyle.Fill, Visible = false };
        readonly FlowLayoutPanel bar = new FlowLayoutPanel
        {
            Dock = DockStyle.Top, AutoSize = true, AutoSizeMode = AutoSizeMode.GrowAndShrink, WrapContents = false,
            BackColor = Color.White, ForeColor = Ink, Padding = new Padding(6, 3, 6, 3),
        };
        readonly ToolTip tips = new ToolTip();
        readonly Button back, print;
        readonly Panel notice = new Panel { Dock = DockStyle.Fill, BackColor = Color.White };
        readonly Label noticeTitle = new Label(), noticeText = new Label();
        readonly Button noticeButton = new Button();
        Action noticeAction;
        string lastAddress;
        bool retried;
        FormWindowState shownState = FormWindowState.Maximized;

        public MainForm(Uri site)
        {
            this.site = site;
            lastAddress = site.AbsoluteUri;
            AutoScaleDimensions = new SizeF(96, 96);
            AutoScaleMode = AutoScaleMode.Dpi;
            Text = Program.AppName;
            using (var icon = typeof(MainForm).Assembly.GetManifestResourceStream("app.ico")) Icon = new Icon(icon);
            Font = new Font("Segoe UI", 9.75f);
            ClientSize = new Size(1200, 760);
            MinimumSize = new Size(480, 400);
            StartPosition = FormStartPosition.CenterScreen;
            WindowState = FormWindowState.Maximized;

            back = AddButton("Back", "Alt+Left", () => web.CoreWebView2?.GoBack());
            back.Enabled = false;
            AddButton("Home", null, () => Go(site.AbsoluteUri));
            AddButton("Refresh", "F5", Refetch);
            print = AddButton("Print", "Ctrl+P", () => web.CoreWebView2?.ShowPrintUI(CoreWebView2PrintDialogKind.Browser));
            print.Enabled = false;

            BuildNotice();
            Controls.Add(web);
            Controls.Add(notice);
            Controls.Add(bar);
            ShowNotice("Opening Medimine MHS…", "", null, null);
        }

        Button AddButton(string text, string shortcut, Action action)
        {
            var button = new Button
            {
                Text = text, AutoSize = true, AutoSizeMode = AutoSizeMode.GrowAndShrink,
                FlatStyle = FlatStyle.Flat, Padding = new Padding(6, 2, 6, 2), Margin = new Padding(0, 0, 4, 0),
            };
            button.FlatAppearance.BorderSize = 0;
            button.FlatAppearance.MouseOverBackColor = Color.FromArgb(0xed, 0xf4, 0xf5);
            button.FlatAppearance.MouseDownBackColor = Color.FromArgb(0xdc, 0xe7, 0xe9);
            if (shortcut != null) tips.SetToolTip(button, shortcut);
            button.Click += (_, __) => action();
            bar.Controls.Add(button);
            return button;
        }

        protected override bool ProcessCmdKey(ref Message message, Keys keys)
        {
            // The page handles F5 itself; the no-internet screen has no page to do so.
            if (keys == Keys.F5 && notice.Visible) { Refetch(); return true; }
            return base.ProcessCmdKey(ref message, keys);
        }

        void BuildNotice()
        {
            var column = new TableLayoutPanel
            {
                AutoSize = true, AutoSizeMode = AutoSizeMode.GrowAndShrink, ColumnCount = 1, Anchor = AnchorStyles.None,
            };
            noticeTitle.Font = new Font("Segoe UI Semibold", 16f);
            noticeTitle.ForeColor = Ink;
            noticeText.ForeColor = Color.FromArgb(0x63, 0x78, 0x81);
            noticeText.Font = new Font("Segoe UI", 11f);
            noticeText.MaximumSize = new Size(440, 0);
            noticeText.TextAlign = ContentAlignment.MiddleCenter;
            noticeButton.BackColor = Teal;
            noticeButton.ForeColor = Color.White;
            noticeButton.FlatStyle = FlatStyle.Flat;
            noticeButton.FlatAppearance.BorderSize = 0;
            noticeButton.Padding = new Padding(16, 6, 16, 6);
            noticeButton.Click += (_, __) => noticeAction?.Invoke();
            foreach (var control in new Control[] { noticeTitle, noticeText, noticeButton })
            {
                control.AutoSize = true;
                control.Anchor = AnchorStyles.None;
                control.Margin = new Padding(0, 0, 0, 16);
                column.Controls.Add(control);
            }
            var centre = new TableLayoutPanel { Dock = DockStyle.Fill, ColumnCount = 1, RowCount = 1 };
            centre.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100));
            centre.RowStyles.Add(new RowStyle(SizeType.Percent, 100));
            centre.Controls.Add(column);
            notice.Controls.Add(centre);
        }

        void ShowNotice(string title, string text, string button, Action action)
        {
            noticeTitle.Text = title;
            noticeText.Text = text;
            noticeText.Visible = text.Length > 0;
            noticeButton.Text = button ?? "";
            noticeButton.Visible = button != null;
            noticeAction = action;
            web.Visible = false;
            notice.Visible = true;
            print.Enabled = false;
            if (button != null) noticeButton.Focus();
        }

        void ShowPage()
        {
            notice.Visible = false;
            web.Visible = true;
            print.Enabled = true;
            web.Focus();
        }

        protected override async void OnLoad(EventArgs e)
        {
            base.OnLoad(e);
            try
            {
                var options = new CoreWebView2EnvironmentOptions { AllowSingleSignOnUsingOSPrimaryAccount = false };
                var environment = await CoreWebView2Environment.CreateAsync(
                    null, Path.Combine(Program.DataFolder, "WebView"), options);
                await web.EnsureCoreWebView2Async(environment);
            }
            catch (WebView2RuntimeNotFoundException)
            {
                ShowNotice("One Windows part is missing",
                    "This app needs Microsoft Edge WebView2. Install it, then open Medimine MHS again.",
                    "Get it from Microsoft",
                    () => Program.OpenOutside("https://go.microsoft.com/fwlink/p/?LinkId=2124703"));
                return;
            }
            catch (Exception error)
            {
                if (IsDisposed) return;
                ShowNotice("Medimine MHS could not start", error.Message, "Close", Close);
                return;
            }

            var core = web.CoreWebView2;
            // Shared clinic computers: never keep passwords or typed patient details.
            core.Settings.IsPasswordAutosaveEnabled = false;
            core.Settings.IsGeneralAutofillEnabled = false;
            core.Settings.AreDevToolsEnabled = false;
            core.Settings.AreHostObjectsAllowed = false;
            core.Settings.IsWebMessageEnabled = false;
            core.Settings.IsStatusBarEnabled = false;
            core.NavigationStarting += OnNavigationStarting;
            core.NavigationCompleted += OnNavigationCompleted;
            core.NewWindowRequested += OnNewWindow;
            core.HistoryChanged += (_, __) => back.Enabled = core.CanGoBack;
            core.ProcessFailed += OnProcessFailed;
            Go(site.AbsoluteUri);
        }

        bool IsOurs(Uri address) =>
            address.Scheme == site.Scheme && address.Host == site.Host && address.Port == site.Port;

        void Go(string address)
        {
            lastAddress = address;
            web.CoreWebView2?.Navigate(address);
        }

        void Refetch()
        {
            if (notice.Visible) Go(lastAddress);
            else web.CoreWebView2?.Reload();
        }

        void OnNavigationStarting(object sender, CoreWebView2NavigationStartingEventArgs e)
        {
            if (!Uri.TryCreate(e.Uri, UriKind.Absolute, out var address)) { e.Cancel = true; return; }
            if (IsOurs(address)) { lastAddress = e.Uri; return; }
            if (address.Scheme == "about" || address.Scheme == "blob") return;
            // Only MHS itself is shown in this window. Everything else belongs in the normal browser.
            e.Cancel = true;
            if (e.IsUserInitiated) OpenLinkOutside(address);
        }

        void OnNewWindow(object sender, CoreWebView2NewWindowRequestedEventArgs e)
        {
            e.Handled = true;
            if (!Uri.TryCreate(e.Uri, UriKind.Absolute, out var address)) return;
            if (IsOurs(address)) Go(e.Uri);
            else if (e.IsUserInitiated) OpenLinkOutside(address);
        }

        static void OpenLinkOutside(Uri address)
        {
            if (address.Scheme == Uri.UriSchemeHttps || address.Scheme == Uri.UriSchemeHttp
                || address.Scheme == Uri.UriSchemeMailto || address.Scheme == "tel")
                Program.OpenOutside(address.AbsoluteUri);
        }

        async void OnNavigationCompleted(object sender, CoreWebView2NavigationCompletedEventArgs e)
        {
            // Cancelled means a newer page is loading or a link was sent outside.
            if (e.WebErrorStatus == CoreWebView2WebErrorStatus.OperationCanceled) return;
            if (!e.IsSuccess && e.HttpStatusCode == 0 && !IsCertificateError(e.WebErrorStatus))
            {
                // A download also ends this way, but it leaves the page in place. Only a real failure
                // replaces the page with the browser's own error page.
                var failed = lastAddress;
                if (!await IsErrorPage() || IsDisposed) return;
                if (!retried)
                {
                    // One quiet retry: covers a short drop, and reopening the app right after closing it.
                    retried = true;
                    await Task.Delay(1500);
                    if (!IsDisposed && lastAddress == failed) Go(failed);
                    return;
                }
                ShowNotice("MHS can't be reached",
                    "Check this computer's internet connection, then try again.", "Try again", Refetch);
                return;
            }
            retried = false;
            ShowPage();
        }

        async Task<bool> IsErrorPage()
        {
            try { return await web.CoreWebView2.ExecuteScriptAsync("location.protocol") == "\"chrome-error:\""; }
            catch (Exception) { return true; }   // the browser part is gone, so there is no page either
        }

        static bool IsCertificateError(CoreWebView2WebErrorStatus status) =>
            status == CoreWebView2WebErrorStatus.CertificateCommonNameIsIncorrect
            || status == CoreWebView2WebErrorStatus.CertificateExpired
            || status == CoreWebView2WebErrorStatus.CertificateIsInvalid
            || status == CoreWebView2WebErrorStatus.CertificateRevoked
            || status == CoreWebView2WebErrorStatus.ClientCertificateContainsErrors;

        void OnProcessFailed(object sender, CoreWebView2ProcessFailedEventArgs e)
        {
            if (e.ProcessFailedKind == CoreWebView2ProcessFailedKind.BrowserProcessExited)
                ShowNotice("Medimine MHS stopped", "Restart the app to continue.", "Restart", Application.Restart);
            else if (e.ProcessFailedKind == CoreWebView2ProcessFailedKind.RenderProcessExited)
                ShowNotice("This page stopped working", "Anything not yet saved may need to be typed again.",
                    "Open it again", Refetch);
        }

        protected override void OnResize(EventArgs e)
        {
            base.OnResize(e);
            if (WindowState != FormWindowState.Minimized) shownState = WindowState;
        }

        public void BringForward()
        {
            if (WindowState == FormWindowState.Minimized) WindowState = shownState;
            Activate();
        }
    }
}
