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
if (-not $Find) { $button.GetCurrentPattern([System.Windows.Automation.InvokePattern]::Pattern).Invoke() }
