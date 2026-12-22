#Requires -Version 5.1
<#
.SYNOPSIS
  Turns the FHSIS files and deck and the UUC for PHC chart and map on or off on the server
  (docs/DASHBOARD_VISUALS.md).

.DESCRIPTION
  Run from an ADMIN PowerShell on the server. It backs up <BhwRoot>\.env with its permissions, changes the
  one BHW_VISUALS_DASHBOARDS line, restarts the bhw-connect service (a few seconds without BHW Connect), and
  reads the UUC for PHC overview to see that the additions really are on or off. If anything fails it puts .env
  back and restarts again. It never prints .env. Plain ASCII on purpose.

.EXAMPLE
  .\dashboard-visuals-switch.ps1 -Turn on
  .\dashboard-visuals-switch.ps1 -Turn off
#>
param(
    [Parameter(Mandatory = $true)][ValidateSet('on', 'off')][string]$Turn,
    [string]$BhwRoot = 'C:\meridian\bhw',
    [string]$BhwService = 'bhw-connect',
    [string]$App = 'http://127.0.0.1:3100/bhw-connect',
    [int]$Seconds = 90
)

$ErrorActionPreference = 'Stop'
$Name = 'BHW_VISUALS_DASHBOARDS'
$EnvFile = Join-Path $BhwRoot '.env'
if (-not (Test-Path -LiteralPath $EnvFile)) { throw "$EnvFile is missing. Nothing changed." }

# The overview links its chart's files only while the switch is on. $null: no answer yet.
function Get-VisualsOn {
    $deadline = (Get-Date).AddSeconds($Seconds)
    do {
        try {
            $page = Invoke-WebRequest -UseBasicParsing -Uri "$App/uuc-phc" -TimeoutSec 20
            if ($page.StatusCode -eq 200) { return $page.Content.Contains('figure=uuc-regions') }
        } catch { }
        Start-Sleep -Seconds 2
    } while ((Get-Date) -lt $deadline)
    return $null
}

$backup = "$EnvFile.before-dashboard-visuals." + (Get-Date -Format 'yyyyMMdd-HHmmss')
Copy-Item -LiteralPath $EnvFile -Destination $backup
Get-Acl -LiteralPath $EnvFile | Set-Acl -LiteralPath $backup
Write-Host "Backed up to $backup"
try {
    $text = [IO.File]::ReadAllText($EnvFile)
    $text = [regex]::Replace($text, "(?m)^[ \t]*$Name[ \t]*=.*(\r?\n|\z)", '')
    if ($Turn -eq 'on') {
        if ($text.Length -and -not $text.EndsWith("`n")) { $text += "`r`n" }
        $text += "$Name=on`r`n"
    }
    [IO.File]::WriteAllText($EnvFile, $text, (New-Object System.Text.UTF8Encoding($false)))
    Restart-Service -Name $BhwService
    $on = Get-VisualsOn
    if ($null -eq $on) { throw "$App/uuc-phc did not answer after the restart." }
    if ($on -ne ($Turn -eq 'on')) { throw "The app answers, but the dashboard visuals are not $Turn. Is the version with them deployed?" }
    Write-Host "DONE: the dashboard visuals are $Turn." -ForegroundColor Green
} catch {
    Write-Host "FAILED: $($_.Exception.Message) Putting .env back." -ForegroundColor Red
    [IO.File]::WriteAllBytes($EnvFile, [IO.File]::ReadAllBytes($backup))
    Restart-Service -Name $BhwService
    if ($null -eq (Get-VisualsOn)) { Write-Host "CHECK BHW CONNECT NOW: $App/uuc-phc does not answer after the restore." -ForegroundColor Red }
    throw
}
