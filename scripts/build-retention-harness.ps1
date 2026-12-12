<#
.SYNOPSIS
    Runs deploy.ps1's Copy-RetainedBuildAssets, the shipped function and not a copy of it, against a
    scratch tree, and says whether it keeps the files an open tab may still ask for.

.DESCRIPTION
    M278 (R-4b57090b). A deploy swaps public\build and then deletes the previous build, so a tab opened
    before the swap can no longer fetch the parts it loads later (a map, a signature pad). The function
    under test carries the previous release's files into the new build and ages them out after
    $BuildRetentionDays. Until M278 it measured that age from when a file was BUILT, so a release that
    stayed live longer than the window lost every file at the next swap: the deploy of 2026-12-04
    (run 47312346680) carried 0 and aged out 1,548. It now measures from when a file stopped being
    served.

    CI cannot run this: deploy.ps1 runs on Windows PowerShell 5.1 on the testing box, and the suite runs
    in a Linux container. tests/Feature/Deploy/BuildRetentionTest.php pins the function's shape
    statically; this file proves its behaviour. M109's equivalent was never committed, so nothing could
    re-run it, and the clock defect above went unseen for eleven weeks.

    The function is taken out of deploy.ps1 by its syntax tree, so an edit to deploy.ps1 is what runs
    here. Each case builds its own previous and new build under %TEMP% and removes them afterwards.

    Run it on the host:
        powershell -NoProfile -ExecutionPolicy Bypass -File scripts\build-retention-harness.ps1

    Exit 0: every case passed. Exit 1: a case failed, named above the summary. Exit 2: not measured,
    because deploy.ps1 did not parse or no longer declares the function.

.PARAMETER DeployScript
    The deploy script to read. Defaults to the repository's deploy.ps1.
#>
param(
    [string]$DeployScript = (Join-Path (Split-Path -Parent $PSScriptRoot) 'deploy.ps1')
)

$ErrorActionPreference = 'Stop'

$tokens = $null
$parseErrors = $null
$ast = [System.Management.Automation.Language.Parser]::ParseFile($DeployScript, [ref]$tokens, [ref]$parseErrors)
if ($parseErrors.Count -gt 0) {
    Write-Host "NOT MEASURED: $DeployScript does not parse: $($parseErrors[0].Message)"
    exit 2
}
$definition = $ast.Find({
        param($node)
        $node -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -eq 'Copy-RetainedBuildAssets'
    }, $true)
if ($null -eq $definition) {
    Write-Host "NOT MEASURED: $DeployScript no longer declares Copy-RetainedBuildAssets."
    exit 2
}
. ([ScriptBlock]::Create($definition.Extent.Text))

$Window = 7
$root = Join-Path ([IO.Path]::GetTempPath()) ('build-retention-' + [Guid]::NewGuid().ToString('N').Substring(0, 8))

# One case's two builds: prev (the release being replaced) and live (the new build, already swapped in).
function New-Case([string]$Name) {
    $case = Join-Path $root $Name
    [void][IO.Directory]::CreateDirectory((Join-Path $case 'prev\assets'))
    [void][IO.Directory]::CreateDirectory((Join-Path $case 'live\assets'))
    return $case
}

function Write-Asset([string]$BuildDir, [string]$FileName, [string]$Content, [datetime]$Stamp) {
    $path = Join-Path (Join-Path $BuildDir 'assets') $FileName
    [IO.File]::WriteAllText($path, $Content)
    [IO.File]::SetLastWriteTime($path, $Stamp)
}

# A manifest shaped as Vite writes it: every file of the build named as "assets/<name>".
function Write-Manifest([string]$BuildDir, [string[]]$FileNames) {
    $entries = @()
    $i = 0
    foreach ($fileName in $FileNames) {
        $entries += ('  "resources/js/entry-{0}.ts": {{ "file": "assets/{1}", "src": "resources/js/entry-{0}.ts" }}' -f $i, $fileName)
        $i++
    }
    [IO.File]::WriteAllText((Join-Path $BuildDir 'manifest.json'), "{`n" + ($entries -join ",`n") + "`n}`n")
}

function Invoke-Retain([string]$Case) {
    $lines = @(& { Copy-RetainedBuildAssets -FromBuild (Join-Path $Case 'prev') -ToBuild (Join-Path $Case 'live') -RetentionDays $Window } 6>&1 | ForEach-Object { "$_" })
    return $lines
}

function Get-LiveAsset([string]$Case, [string]$FileName) {
    return Join-Path $Case ('live\assets\' + $FileName)
}

$results = New-Object 'System.Collections.Generic.List[object]'
function Test-Case([string]$Name, [scriptblock]$Body) {
    $failure = $null
    try {
        $failure = & $Body
    }
    catch {
        $failure = 'threw: ' + $_.Exception.Message
    }
    $results.Add([pscustomobject]@{ Name = $Name; Failure = $failure })
}

try {
    Test-Case 'a release live longer than the window: its own files are carried, stamped with the swap' {
        $case = New-Case 'own-old'
        $prev = Join-Path $case 'prev'
        $live = Join-Path $case 'live'
        Write-Asset $prev 'map-aaaa1111.js' 'previous' (Get-Date).AddDays(-18)
        Write-Manifest $prev @('map-aaaa1111.js')
        Write-Asset $live 'app-bbbb2222.js' 'new' (Get-Date)
        Write-Manifest $live @('app-bbbb2222.js')
        $before = (Get-Date).AddSeconds(-2)
        Invoke-Retain $case | Out-Null
        $kept = Get-LiveAsset $case 'map-aaaa1111.js'
        if (-not [IO.File]::Exists($kept)) { return 'the previous release''s own file, built 18 days ago and served until this swap, was aged out' }
        if ([IO.File]::GetLastWriteTime($kept) -lt $before) { return 'the carried file kept its build time, so it would age out at the next deploy however recently it was served' }
        if ([IO.File]::ReadAllText($kept) -ne 'previous') { return 'the carried file''s bytes changed' }
    }

    Test-Case 'a file carried earlier and orphaned longer than the window ages out' {
        $case = New-Case 'carried-old'
        $prev = Join-Path $case 'prev'
        Write-Asset $prev 'own-cccc3333.js' 'own' (Get-Date).AddDays(-1)
        Write-Asset $prev 'carried-dddd4444.js' 'carried' (Get-Date).AddDays(-8)
        Write-Manifest $prev @('own-cccc3333.js')
        Write-Manifest (Join-Path $case 'live') @()
        Invoke-Retain $case | Out-Null
        if ([IO.File]::Exists((Get-LiveAsset $case 'carried-dddd4444.js'))) { return 'a file orphaned 8 days ago was carried again, so the build directory never shrinks' }
        if (-not [IO.File]::Exists((Get-LiveAsset $case 'own-cccc3333.js'))) { return 'the previous release''s own file was not carried' }
    }

    Test-Case 'a file carried earlier inside the window is carried and keeps its stamp' {
        $case = New-Case 'carried-recent'
        $prev = Join-Path $case 'prev'
        $stamp = (Get-Date).AddDays(-3)
        Write-Asset $prev 'carried-eeee5555.js' 'carried' $stamp
        Write-Manifest $prev @()
        Write-Manifest (Join-Path $case 'live') @()
        Invoke-Retain $case | Out-Null
        $kept = Get-LiveAsset $case 'carried-eeee5555.js'
        if (-not [IO.File]::Exists($kept)) { return 'a file orphaned 3 days ago was aged out inside the window' }
        if ([Math]::Abs(([IO.File]::GetLastWriteTime($kept) - $stamp).TotalSeconds) -gt 2) { return 'a file carried earlier was re-stamped, so it would never age out' }
    }

    Test-Case 'a name in both builds keeps the new build''s bytes and time' {
        $case = New-Case 'collision'
        $prev = Join-Path $case 'prev'
        $live = Join-Path $case 'live'
        Write-Asset $prev 'same-ffff6666.js' 'old bytes' (Get-Date).AddDays(-1)
        Write-Manifest $prev @('same-ffff6666.js')
        $newStamp = (Get-Date).AddMinutes(-5)
        Write-Asset $live 'same-ffff6666.js' 'new bytes' $newStamp
        Write-Manifest $live @('same-ffff6666.js')
        Invoke-Retain $case | Out-Null
        $file = Get-LiveAsset $case 'same-ffff6666.js'
        if ([IO.File]::ReadAllText($file) -ne 'new bytes') { return 'the previous release''s bytes overwrote the new build''s' }
        if ([Math]::Abs(([IO.File]::GetLastWriteTime($file) - $newStamp).TotalSeconds) -gt 2) { return 'the new build''s own file was re-stamped' }
    }

    Test-Case 'no previous assets folder: nothing is carried and nothing fails' {
        $case = New-Case 'no-prev-assets'
        [IO.Directory]::Delete((Join-Path $case 'prev\assets'), $true)
        Write-Asset (Join-Path $case 'live') 'app-11112222.js' 'new' (Get-Date)
        Invoke-Retain $case | Out-Null
        if (@([IO.Directory]::GetFiles((Join-Path $case 'live\assets'))).Count -ne 1) { return 'the new build''s assets changed' }
    }

    Test-Case 'a new build with no assets folder throws rather than passing' {
        $case = New-Case 'no-live-assets'
        Write-Asset (Join-Path $case 'prev') 'old-33334444.js' 'old' (Get-Date)
        [IO.Directory]::Delete((Join-Path $case 'live\assets'), $true)
        try {
            Invoke-Retain $case | Out-Null
        }
        catch {
            return $null
        }
        return 'a swap that produced no usable build passed silently'
    }

    Test-Case 'no previous manifest: every file is judged by its own time, and the log says so' {
        $case = New-Case 'no-prev-manifest'
        $prev = Join-Path $case 'prev'
        Write-Asset $prev 'old-55556666.js' 'old' (Get-Date).AddDays(-18)
        Write-Asset $prev 'recent-77778888.js' 'recent' (Get-Date).AddDays(-2)
        Write-Manifest (Join-Path $case 'live') @()
        $log = Invoke-Retain $case
        if ([IO.File]::Exists((Get-LiveAsset $case 'old-55556666.js'))) { return 'with no manifest to read, an 18-day-old file was carried' }
        if (-not [IO.File]::Exists((Get-LiveAsset $case 'recent-77778888.js'))) { return 'with no manifest to read, a 2-day-old file was aged out' }
        if (-not (($log -join "`n") -match 'manifest')) { return 'the log does not say that the previous manifest was missing' }
    }

    Test-Case 'neither manifest is copied or changed' {
        $case = New-Case 'manifests'
        $prev = Join-Path $case 'prev'
        $live = Join-Path $case 'live'
        Write-Asset $prev 'old-9999aaaa.js' 'old' (Get-Date).AddDays(-1)
        Write-Manifest $prev @('old-9999aaaa.js')
        Write-Manifest $live @()
        $prevBytes = [IO.File]::ReadAllText((Join-Path $prev 'manifest.json'))
        $liveBytes = [IO.File]::ReadAllText((Join-Path $live 'manifest.json'))
        Invoke-Retain $case | Out-Null
        if ([IO.File]::ReadAllText((Join-Path $live 'manifest.json')) -ne $liveBytes) { return 'the new build''s manifest changed, so the previous release would describe the new one' }
        if ([IO.File]::ReadAllText((Join-Path $prev 'manifest.json')) -ne $prevBytes) { return 'the previous manifest changed' }
        if ([IO.File]::Exists((Get-LiveAsset $case 'manifest.json'))) { return 'a manifest was copied into the assets folder' }
    }

    Test-Case 'own-file matching is exact: naming x.js.map does not make x.js the release''s own' {
        $case = New-Case 'exact-name'
        $prev = Join-Path $case 'prev'
        Write-Asset $prev 'x-bbbbcccc.js' 'carried' (Get-Date).AddDays(-18)
        Write-Asset $prev 'x-bbbbcccc.js.map' 'own' (Get-Date).AddDays(-18)
        Write-Manifest $prev @('x-bbbbcccc.js.map')
        Write-Manifest (Join-Path $case 'live') @()
        Invoke-Retain $case | Out-Null
        if (-not [IO.File]::Exists((Get-LiveAsset $case 'x-bbbbcccc.js.map'))) { return 'the file the manifest names was aged out' }
        if ([IO.File]::Exists((Get-LiveAsset $case 'x-bbbbcccc.js'))) { return 'a file the manifest does not name was treated as the release''s own because a longer name contains it' }
    }
}
finally {
    if ([IO.Directory]::Exists($root)) {
        [IO.Directory]::Delete($root, $true)
    }
}

$failed = @($results | Where-Object { $null -ne $_.Failure })
foreach ($result in $results) {
    if ($null -eq $result.Failure) {
        Write-Host ('PASS  ' + $result.Name)
    }
    else {
        Write-Host ('FAIL  ' + $result.Name + ': ' + $result.Failure)
    }
}
Write-Host ('{0} of {1} cases passed, against {2}' -f ($results.Count - $failed.Count), $results.Count, $DeployScript)
if ($failed.Count -gt 0) {
    exit 1
}
exit 0
