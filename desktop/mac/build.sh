#!/bin/bash
# Runs on a Mac with Xcode: makes build/Medimine-MHS-<version>.dmg for Apple silicon and Intel.
set -euo pipefail
cd "$(dirname "$0")"
version=$(/usr/libexec/PlistBuddy -c 'Print CFBundleShortVersionString' Info.plist)
app="build/disk/Medimine MHS.app"
rm -rf build
mkdir -p "$app/Contents/MacOS" "$app/Contents/Resources" build/AppIcon.iconset

for arch in arm64 x86_64; do
  xcrun -sdk macosx swiftc -O -swift-version 5 -target "$arch-apple-macos12.0" -o "build/$arch" ./*.swift
done
lipo -create build/arm64 build/x86_64 -output "$app/Contents/MacOS/MedimineMHS"
cp Info.plist "$app/Contents/"

for size in 16 32 128 256 512; do
  sips -z $size $size icon.png --out "build/AppIcon.iconset/icon_${size}x${size}.png" >/dev/null
  sips -z $((size * 2)) $((size * 2)) icon.png --out "build/AppIcon.iconset/icon_${size}x${size}@2x.png" >/dev/null
done
iconutil -c icns build/AppIcon.iconset -o "$app/Contents/Resources/AppIcon.icns"

codesign --force --sign - "$app"   # no Apple developer account, so no developer name on it
ln -s /Applications build/disk/Applications
for try in 1 2 3; do   # hdiutil sometimes reports "Resource busy"
  hdiutil create -volname 'Medimine MHS' -srcfolder build/disk -format UDZO -ov "build/Medimine-MHS-$version.dmg" && exit 0
  sleep 5
done
exit 1
