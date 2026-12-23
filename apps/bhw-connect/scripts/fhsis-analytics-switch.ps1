#Requires -Version 5.1
<#
.SYNOPSIS
  Turns the Health services (FHSIS) pages as charts on or off on the server (docs/ANALYTICS_VISUALS.md).

.DESCRIPTION
  Run from an ADMIN PowerShell on the server. It backs up <BhwRoot>\.env with its permissions, changes the
  one BHW_ANALYTICS_FHSIS line, restarts the bhw-connect service (a few seconds without BHW Connect), and
  reads the Health services page to see that the charts really are on or off. If anything fails it puts .env
  back and restarts again. It never prints .env. Plain ASCII on purpose.

.EXAMPLE
  .\fhsis-analytics-switch.ps1 -Turn on
  .\fhsis-analytics-switch.ps1 -Turn off
#>
param(
    [Parameter(Mandatory = $true)][ValidateSet('on', 'off')][string]$Turn,
    [string]$BhwRoot = 'C:\meridian\bhw',
    [string]$BhwService = 'bhw-connect',
    [string]$App = 'http://127.0.0.1:3100/bhw-connect',
    [int]$Seconds = 90
)

$ErrorActionPreference = 'Stop'
$Name = 'BHW_ANALYTICS_FHSIS'
$EnvFile = Join-Path $BhwRoot '.env'
if (-not (Test-Path -LiteralPath $EnvFile)) { throw "$EnvFile is missing. Nothing changed." }

# The page links the headline figure's files only while the switch is on. $null: no answer yet.
function Get-ChartsOn {
    $deadline = (Get-Date).AddSeconds($Seconds)
    do {
        try {
            $page = Invoke-WebRequest -UseBasicParsing -Uri "$App/health-services" -TimeoutSec 20
            if ($page.StatusCode -eq 200) { return $page.Content.Contains('figure=fhsis-headlines') }
        } catch { }
        Start-Sleep -Seconds 2
    } while ((Get-Date) -lt $deadline)
    return $null
}

$backup = "$EnvFile.before-fhsis-analytics." + (Get-Date -Format 'yyyyMMdd-HHmmss')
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
    $on = Get-ChartsOn
    if ($null -eq $on) { throw "$App/health-services did not answer after the restart." }
    if ($on -ne ($Turn -eq 'on')) { throw "The app answers, but the Health services charts are not $Turn. Is the version with them deployed?" }
    Write-Host "DONE: the Health services charts are $Turn." -ForegroundColor Green
} catch {
    Write-Host "FAILED: $($_.Exception.Message) Putting .env back." -ForegroundColor Red
    [IO.File]::WriteAllBytes($EnvFile, [IO.File]::ReadAllBytes($backup))
    Restart-Service -Name $BhwService
    if ($null -eq (Get-ChartsOn)) { Write-Host "CHECK BHW CONNECT NOW: $App/health-services does not answer after the restore." -ForegroundColor Red }
    throw
}
