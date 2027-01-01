# Presses a button in the app window by its name. Exit code 1 when it is not there.
param([string]$Name, [switch]$Find)
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName UIAutomationClient, UIAutomationTypes
$A = [System.Windows.Automation.AutomationElement]
function Cond($p, $v) { New-Object System.Windows.Automation.PropertyCondition($p, $v) }
$window = $A::RootElement.FindFirst('Children', (Cond $A::NameProperty 'Medimine MHS'))
if (-not $window) { 'No app window'; exit 1 }
$button = $window.FindFirst('Descendants', (Cond $A::NameProperty $Name))
if (-not $button) {
  $window.FindAll('Descendants', [System.Windows.Automation.Condition]::TrueCondition) | Select-Object -First 30 |
    ForEach-Object { $_.Current.ControlType.ProgrammaticName + ' ' + $_.Current.Name }
  exit 1
}
if ($Find) { exit 0 }
if (-not $button.Current.IsEnabled) { 'Button is disabled'; exit 1 }
Add-Type -Namespace Native -Name Mouse -MemberDefinition @'
[DllImport("user32.dll")] public static extern bool SetCursorPos(int x, int y);
[DllImport("user32.dll")] public static extern void mouse_event(uint flags, uint x, uint y, uint data, UIntPtr extra);
'@
$r = $button.Current.BoundingRectangle
[void][Native.Mouse]::SetCursorPos([int]($r.X + $r.Width / 2), [int]($r.Y + $r.Height / 2))
foreach ($flag in 2, 4) { [Native.Mouse]::mouse_event($flag, 0, 0, 0, [UIntPtr]::Zero) }   # left down, left up
