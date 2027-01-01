# Medimine MHS for Windows

Opens https://mhs.medimine.com.bd/ in its own window. Pages come live from the site, so a change to MHS
shows in the app without a new version. Staff sign in with their normal MHS account.

- `app.config`: the site address (`SiteUrl`). On an installed computer it is `MedimineMHS.exe.config`.
- `MainForm.cs`: window, toolbar, which links stay inside, the no-internet screen.
- `installer.nsi`: per-user setup, shortcuts, uninstall. Adds Microsoft Edge WebView2 if it is missing.

Needs Windows 10 or 11. The app never stores passwords or form entries.

## Build

`./build.sh` on Linux makes `build/Medimine-MHS-Setup-<version>.exe`. Raise `<Version>` in
`MedimineMHS.csproj` first. GitHub Actions builds it too and tests it on Windows (`test/run.mjs`).

The setup file is not code-signed, so Windows SmartScreen warns the first time it is opened.
