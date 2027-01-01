# Presses a button in the app window by its name. Exit code 1 when it is not there.
param([string]$Name, [switch]$Find)
Add-Type -AssemblyName UIAutomationClient, UIAutomationTypes
$A = [System.Windows.Automation.AutomationElement]
function Cond($p, $v) { New-Object System.Windows.Automation.PropertyCondition($p, $v) }
$window = $A::RootElement.FindFirst('Children', (Cond $A::NameProperty 'Medimine MHS'))
if (-not $window) { exit 1 }
$button = $window.FindFirst('Descendants', (Cond $A::NameProperty $Name))
if (-not $button) { exit 1 }
if (-not $Find) { $button.GetCurrentPattern([System.Windows.Automation.InvokePattern]::Pattern).Invoke() }
