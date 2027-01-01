# Saves a picture of the whole screen.
param([string]$Path)
Add-Type -AssemblyName System.Windows.Forms, System.Drawing
$b = [System.Windows.Forms.Screen]::PrimaryScreen.Bounds
$bmp = New-Object System.Drawing.Bitmap $b.Width, $b.Height
[System.Drawing.Graphics]::FromImage($bmp).CopyFromScreen($b.Location, [System.Drawing.Point]::Empty, $b.Size)
$bmp.Save($Path)

# The icon Windows finds for the installed app.
$exe = "$env:LOCALAPPDATA\Programs\Medimine MHS\MedimineMHS.exe"
if (Test-Path $exe) { [System.Drawing.Icon]::ExtractAssociatedIcon($exe).ToBitmap().Save((Join-Path (Split-Path $Path) 'icon.png')) }

# TEMP PROBE
Add-Type -ReferencedAssemblies System.Drawing -TypeDefinition @'
using System; using System.Runtime.InteropServices;
public static class Sh { [StructLayout(LayoutKind.Sequential, CharSet=CharSet.Unicode)] public struct I { public IntPtr h; public int i; public uint a; [MarshalAs(UnmanagedType.ByValTStr,SizeConst=260)] public string d; [MarshalAs(UnmanagedType.ByValTStr,SizeConst=80)] public string t; }
[DllImport("shell32.dll", CharSet=CharSet.Unicode)] public static extern IntPtr SHGetFileInfo(string p, uint a, ref I i, uint c, uint f); }
'@
$lnk = "$env:APPDATA\Microsoft\Windows\Start Menu\Programs\Medimine MHS.lnk"
foreach ($f in @($exe, $lnk)) { if (Test-Path $f) { $i = New-Object Sh+I; [void][Sh]::SHGetFileInfo($f, 0, [ref]$i, [System.Runtime.InteropServices.Marshal]::SizeOf($i), 0x100)
  [System.Drawing.Icon]::FromHandle($i.h).ToBitmap().Save((Join-Path (Split-Path $Path) ('probe' + [IO.Path]::GetExtension($f) + '.png'))) } }
