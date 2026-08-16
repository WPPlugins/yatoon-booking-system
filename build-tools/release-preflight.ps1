param(
    [Parameter(Mandatory = $false)]
    [string] $PluginRoot = (Split-Path -Parent $PSScriptRoot),
    [string] $ExpectedVersion = '4.5.5'
)

$ErrorActionPreference = 'Stop'
$failures = [System.Collections.Generic.List[string]]::new()
$main = Join-Path $PluginRoot 'yatoon-booking-system.php'
$readme = Join-Path $PluginRoot 'readme.txt'

if (-not (Test-Path -LiteralPath $main)) { $failures.Add('Missing yatoon-booking-system.php') }
if (-not (Test-Path -LiteralPath $readme)) { $failures.Add('Missing readme.txt') }

if ($failures.Count -eq 0) {
    $mainText = Get-Content -Raw -LiteralPath $main
    $readmeText = Get-Content -Raw -LiteralPath $readme
    foreach ($pattern in @(
        "(?m)^\s*\* Version:\s+$([regex]::Escape($ExpectedVersion))\s*$",
        "define\(\s*'YATOON_VERSION'\s*,\s*'$([regex]::Escape($ExpectedVersion))'\s*\)",
        "define\(\s*'YATOON_DB_VERSION'\s*,\s*'$([regex]::Escape($ExpectedVersion))'\s*\)"
    )) {
        if ($mainText -notmatch $pattern) { $failures.Add("Main plugin version mismatch: $pattern") }
    }
    if ($readmeText -notmatch "(?mi)^Stable tag:\s+$([regex]::Escape($ExpectedVersion))\s*$") {
        $failures.Add("readme.txt Stable tag is not $ExpectedVersion")
    }
}

$phpFiles = Get-ChildItem -LiteralPath $PluginRoot -Recurse -File -Filter '*.php' |
    Where-Object { $_.FullName -notmatch '[\\/]vendor[\\/]' }
$registrations = [System.Collections.Generic.List[object]]::new()
$dynamicCount = 0
foreach ($file in $phpFiles) {
    $text = Get-Content -Raw -LiteralPath $file.FullName
    $literal = [regex]::Matches($text, 'add_action\s*\(\s*[''"]wp_ajax(_nopriv)?_([^''"]+)[''"]')
    foreach ($match in $literal) {
        $registrations.Add([pscustomobject]@{
            Action = $match.Groups[2].Value
            Public = $match.Groups[1].Success
            File = $file.FullName
        })
    }
    $dynamicCount += [regex]::Matches($text, 'add_action\s*\(\s*[''"]wp_ajax(_nopriv)?_[''"]\s*\.').Count
}

$privileged = @{}
foreach ($registration in $registrations | Where-Object { -not $_.Public }) {
    $privileged[$registration.Action] = $true
}
foreach ($registration in $registrations | Where-Object Public) {
    if (-not $privileged.ContainsKey($registration.Action)) {
        $failures.Add("Public AJAX action lacks authenticated twin: $($registration.Action)")
    }
}

$publicFiles = $registrations | Where-Object Public | Group-Object File
foreach ($group in $publicFiles) {
    $text = Get-Content -Raw -LiteralPath $group.Name
    if ($text -notmatch 'check_ajax_referer|wp_verify_nonce') {
        $failures.Add("Public AJAX file has no nonce/state verification primitive: $($group.Name)")
    }
    if ($text -notmatch 'YATOON_Request_Guard|yatoon_public_rate_limit|validate_staff_session|portal_token|manage_token|current_user_can|hash_equals') {
        $failures.Add("Public AJAX file has no rate/auth/token primitive: $($group.Name)")
    }
}

$unsafe = Get-ChildItem -LiteralPath $PluginRoot -Recurse -Force -File |
    Where-Object { $_.Name -in @('.env', '.DS_Store') -or $_.Extension -in @('.log', '.sql') }
foreach ($file in $unsafe) { $failures.Add("Unsafe release artifact: $($file.FullName)") }

Write-Output "First-party PHP files: $($phpFiles.Count)"
Write-Output "Literal AJAX registrations: $($registrations.Count)"
Write-Output "Unique AJAX actions: $(($registrations.Action | Sort-Object -Unique).Count)"
Write-Output "Public AJAX registrations: $(($registrations | Where-Object Public).Count)"
Write-Output "Dynamic registration sites: $dynamicCount"

if ($failures.Count -gt 0) {
    $failures | ForEach-Object { Write-Error $_ }
    exit 1
}
Write-Output "Release preflight passed for $ExpectedVersion."
