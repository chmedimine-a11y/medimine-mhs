#!/usr/bin/env bash
# Builds build/Medimine-MHS-Setup-<version>.exe. Needs: .NET SDK 8+, nsis, curl.
set -euo pipefail
cd "$(dirname "$0")"
version=$(sed -n 's:.*<Version>\(.*\)</Version>.*:\1:p' MedimineMHS.csproj)
rm -rf build/app && mkdir -p build/app
dotnet build -c Release -o build/app
rm -f build/app/*.xml build/app/Microsoft.Web.WebView2.Wpf.dll
[ -s build/MicrosoftEdgeWebview2Setup.exe ] ||
  curl -fsSL -o build/MicrosoftEdgeWebview2Setup.exe 'https://go.microsoft.com/fwlink/p/?LinkId=2124703'
makensis -V2 -WX "-DVERSION=$version" installer.nsi
ls -l build/*.exe
