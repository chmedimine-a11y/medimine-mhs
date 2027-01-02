# Medimine MHS for Android

Opens https://mhs.medimine.com.bd/ as a phone app. Pages come live from the site, so a change to MHS
shows in the app without a new version. Staff sign in with their normal MHS account.

- `MainActivity.kt`: the screen, which links stay inside, Back, uploads, printing, the no-internet screen.
- `Downloads.kt`: saves receipts and reports to the phone.
- `app/build.gradle.kts`: the site address (`SITE_URL`) and the version.

Needs Android 8 or newer. The app itself never stores passwords.

## Build

1. Create `local.properties` with `sdk.dir=<Android SDK folder>`.
2. For an installable release, copy `keystore.properties` next to this file. It names the signing key
   and its password. Neither is in git. Every update must be signed with the same key, or phones
   refuse to install it over the old version.
3. Raise `versionCode` and `versionName` in `app/build.gradle.kts`.
4. Run `./gradlew assembleRelease`. The file is `app/build/outputs/apk/release/app-release.apk`.

GitHub Actions builds it with a throwaway key and tests it on Android emulators (`test/run.mjs`).
