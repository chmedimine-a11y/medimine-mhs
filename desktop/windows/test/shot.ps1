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
