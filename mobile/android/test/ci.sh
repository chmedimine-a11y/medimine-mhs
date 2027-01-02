#!/bin/sh
# Called by the emulator step of .github/workflows/android-app.yml.
adb logcat -c
node mobile/android/test/run.mjs apk/debug/app-debug.apk apk/release/app-release.apk shots && exit 0
adb logcat -d -v time MHS:V InputDispatcher:V WindowManager:I ActivityTaskManager:I chromium:I AndroidRuntime:E '*:S' | tail -200
exit 1
