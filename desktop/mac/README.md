# Medimine MHS for Mac

Opens https://mhs.medimine.com.bd/ in its own window. Pages come live from the site, so a change to MHS
shows in the app without a new version. Staff sign in with their normal MHS account.

- `Info.plist`: the site address (`SiteUrl`) and the version.
- `MainWindow.swift`: window, toolbar, which links stay inside, downloads, the no-internet screen.
- `AppDelegate.swift`: start-up and menus. `Views.swift`: the message screen and the "Saved to Downloads" strip.

Needs macOS 12 or newer, on Apple silicon or Intel.

## Build

`./build.sh` on a Mac with Xcode makes `build/Medimine-MHS-<version>.dmg`. Raise
`CFBundleShortVersionString` in `Info.plist` first. GitHub Actions builds it too and tests it on both kinds
of Mac (`test/run.mjs`).

The app is not signed with an Apple developer account, so macOS blocks it the first time. To allow it:
System Settings > Privacy & Security > Open Anyway.
