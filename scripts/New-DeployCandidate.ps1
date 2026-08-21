param(
    [Parameter(Mandatory = $true)][ValidatePattern('^[0-9A-Za-z][0-9A-Za-z._-]+$')][string]$Version,
    [Parameter(Mandatory = $true)][string]$ProductionManifestPath
)

$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$productionManifestFull = (Resolve-Path -LiteralPath $ProductionManifestPath).Path
$production = Get-Content -Raw -LiteralPath $productionManifestFull | ConvertFrom-Json
$deployHost = $env:DUNG_VPS_HOST
$documentRoot = if ($env:DUNG_DOCUMENT_ROOT) { $env:DUNG_DOCUMENT_ROOT } else { '/var/www/dung.pro' }
if ([string]::IsNullOrWhiteSpace($deployHost)) {
    throw 'Set DUNG_VPS_HOST before creating a candidate. Do not hardcode production hosts in the repository.'
}
if ($production.documentRoot -ne $documentRoot -or $production.environment -ne 'production') {
    throw 'Unexpected production manifest target.'
}

$releaseRoot = Join-Path $projectRoot 'releases'
$candidateDir = Join-Path $releaseRoot $Version
if (Test-Path -LiteralPath $candidateDir) { throw "Candidate already exists: $candidateDir" }
New-Item -ItemType Directory -Path $candidateDir | Out-Null
$payloadDir = Join-Path $candidateDir 'payload'
$toolsDir = Join-Path $candidateDir 'tools'
New-Item -ItemType Directory -Path $payloadDir, $toolsDir | Out-Null

$rootFiles = @(
    'admin_audit_log.php', 'admin_status.php', 'auto_login.php', 'checkin.php', 'config.php',
    'export_image.php', 'export_json.php', 'get_user_info.php', 'history.php', 'index.html',
    'login.php', 'logout.php', 'manifest.json', 'monthly_report.php', 'pdf_to_telegram.php',
    'push_lib.php', 'push_reminders.php', 'report.php', 'request_late.php', 'request_off.php',
    'save_subscription.php', 'script.js', 'set_off.php', 'swap.php', 'sw.js', 'weekly_report.php',
    '.htaccess'
)
$deployable = @($rootFiles | Sort-Object -Unique)
$forbidden = @(
    'devices.json', '.env', 'config.local.php', 'employees.local.php', 'employee_credentials.json',
    'push_test.php', '_gdcheck.php', '_genvapid.php', '_pushcheck.php'
)
foreach ($relative in $deployable) {
    if ($relative -in $forbidden -or $relative -match '(^|/)(logs|_backup_|temp|releases)(/|$)') {
        throw "Forbidden deploy path: $relative"
    }
    if (-not (Test-Path -LiteralPath (Join-Path $projectRoot ($relative -replace '/', '\')))) {
        throw "Missing deploy source: $relative"
    }
}

$textToScan = @($deployable | Where-Object { $_ -match '\.(php|js|html|json)$' })
$secretPatterns = @(
    '\d{6,}:[A-Za-z0-9_-]{20,}',
    '-----BEGIN (?:RSA |OPENSSH |EC )?PRIVATE KEY-----',
    '[?&]token=[A-Za-z0-9_-]{16,}',
    '[''\"]password[''\"]\s*=>\s*[''\"][^''\"]+[''\"]'
)
foreach ($relative in $textToScan) {
    $content = Get-Content -Raw -LiteralPath (Join-Path $projectRoot ($relative -replace '/', '\'))
    foreach ($pattern in $secretPatterns) {
        if ($content -match $pattern) { throw "Secret-pattern gate failed for: $relative" }
    }
}

$productionMap = @{}
foreach ($file in $production.files) { $productionMap[[string]$file.path] = ([string]$file.sha256).ToUpperInvariant() }
$localFiles = @()
foreach ($relative in $deployable) {
    $source = Join-Path $projectRoot ($relative -replace '/', '\')
    $hash = (Get-FileHash -LiteralPath $source -Algorithm SHA256).Hash
    $status = if (-not $productionMap.ContainsKey($relative)) { 'added' } elseif ($productionMap[$relative] -ne $hash) { 'modified' } else { 'unchanged' }
    $localFiles += [ordered]@{ path = $relative; sha256 = $hash; size = (Get-Item -LiteralPath $source).Length; status = $status; productionSha256 = $productionMap[$relative] }
}
$changes = @($localFiles | Where-Object status -in @('added', 'modified'))
if ($changes.Count -eq 0) { throw 'There are no production changes to package.' }

foreach ($file in $changes) {
    $source = Join-Path $projectRoot ($file.path -replace '/', '\')
    $destination = Join-Path $payloadDir ($file.path -replace '/', '\')
    New-Item -ItemType Directory -Force -Path (Split-Path -Parent $destination) | Out-Null
    Copy-Item -LiteralPath $source -Destination $destination -Force
}
Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'migrate_employee_credentials.php') -Destination (Join-Path $toolsDir 'migrate_employee_credentials.php') -Force
Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'remote_apply.sh') -Destination (Join-Path $toolsDir 'remote_apply.sh') -Force

$deployList = @($changes | ForEach-Object path)
$deployList | Set-Content -LiteralPath (Join-Path $candidateDir 'deploy-files.txt') -Encoding ASCII
@($changes | Where-Object status -eq 'added' | ForEach-Object path) | Set-Content -LiteralPath (Join-Path $candidateDir 'added-files.txt') -Encoding ASCII
@($changes | Where-Object status -eq 'modified' | ForEach-Object { "$($_.productionSha256)  $($_.path)" }) | Set-Content -LiteralPath (Join-Path $candidateDir 'remote-baseline.sha256') -Encoding ASCII
@($changes | ForEach-Object { "$($_.sha256)  payload/$($_.path)" }) | Set-Content -LiteralPath (Join-Path $candidateDir 'payload.sha256') -Encoding ASCII

$persistent = @(
    '/var/www/dung.pro/devices.json', '/var/www/dung.pro/logs/**', '/var/www/dung.pro/.well-known/**',
    '/var/www/dung.pro/android/**',
    '/var/www/dung.pro/_backup_*/**', '/var/www/.vapid_dung.json', '/var/lib/dung.pro/vapid.json',
    '/var/lib/dung.pro/employee_credentials.json', '/var/lib/dung.pro/employees.php',
    'employees.local.php', 'config.local.php', 'PHP session storage'
)
$candidateManifest = [ordered]@{
    schemaVersion = 1
    project = 'dung.pro'
    version = $Version
    status = 'review'
    target = [ordered]@{ host = $deployHost; documentRoot = $documentRoot }
    createdAt = [DateTimeOffset]::UtcNow.ToString('o')
    productionManifestSha256 = (Get-FileHash $productionManifestFull -Algorithm SHA256).Hash
    summary = [ordered]@{
        added = @($changes | Where-Object status -eq 'added').Count
        modified = @($changes | Where-Object status -eq 'modified').Count
        unchanged = @($localFiles | Where-Object status -eq 'unchanged').Count
        removed = 0
    }
    files = $localFiles
    persistent = $persistent
    deploymentPolicy = [ordered]@{
        removeRemoteOnlyFiles = $false
        preserveSessions = $true
        preserveDeviceRegistration = $true
        requireApprovalSha256 = $true
        requireProductionDriftCheck = $true
        rollbackOnHealthCheckFailure = $true
    }
    blockers = @()
}
$manifestPath = Join-Path $candidateDir 'deploy-manifest.json'
$candidateManifest | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath $manifestPath -Encoding UTF8
$approvalHash = (Get-FileHash $manifestPath -Algorithm SHA256).Hash
$approvalHash | Set-Content -LiteralPath (Join-Path $candidateDir 'APPROVAL_SHA256.txt') -Encoding ASCII

$artifactName = "dung.pro-$Version.tar.gz"
$artifactPath = Join-Path $candidateDir $artifactName
& tar -czf $artifactPath -C $candidateDir 'payload' 'tools' 'deploy-files.txt' 'added-files.txt' 'remote-baseline.sha256' 'payload.sha256' 'deploy-manifest.json'
if ($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath $artifactPath)) { throw 'Could not create deploy artifact.' }
$artifactHash = (Get-FileHash $artifactPath -Algorithm SHA256).Hash
@("$artifactHash  $artifactName", "$approvalHash  deploy-manifest.json") | Set-Content -LiteralPath (Join-Path $candidateDir 'SHA256SUMS.txt') -Encoding ASCII

$changedRows = @($changes | ForEach-Object { "| $($_.status) | ``$($_.path)`` | ``$($_.sha256)`` |" }) -join "`n"
$review = @"
# Review candidate dung.pro $Version

Status: **REVIEW ONLY — NOT DEPLOYED**

Approval SHA-256: ``$approvalHash``

## Summary

- Added: $($candidateManifest.summary.added)
- Modified: $($candidateManifest.summary.modified)
- Removed: 0
- Unchanged deployable files: $($candidateManifest.summary.unchanged)

## Files requiring deployment

| Status | Path | Local SHA-256 |
|---|---|---|
$changedRows

## Preserved production state

$($persistent | ForEach-Object { '- ' + $_ } | Out-String)

Deployment is blocked until the user approves the exact SHA-256 above. A later source change creates a different hash and invalidates that approval.
"@
$review | Set-Content -LiteralPath (Join-Path $candidateDir 'REVIEW.md') -Encoding UTF8

$notes = @"
# Release notes — $Version

- Prepared a review-gated production candidate from the verified dung.pro workspace.
- Preserves PHP sessions, device registrations, logs, VAPID state and production-only data.
- Migrates existing plaintext employee passwords to an external password-hash store before replacing config.php.
- Adds drift detection, server-side PHP lint, health check and rollback.
- Candidate has not been deployed.
"@
$notes | Set-Content -LiteralPath (Join-Path $candidateDir 'RELEASE_NOTES.md') -Encoding UTF8

$releaseRecord = [ordered]@{
    schemaVersion = 1
    project = 'dung.pro'
    version = $Version
    status = 'review'
    tool = 'PowerShell review-gated PHP/static deploy candidate'
    command = "scripts/New-DeployCandidate.ps1 -Version '$Version' -ProductionManifestPath '$ProductionManifestPath'"
    artifact = $artifactName
    artifactSha256 = $artifactHash
    approvalSha256 = $approvalHash
    createdAt = [DateTimeOffset]::UtcNow.ToString('o')
    published = $false
}
$releaseRecord | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath (Join-Path $candidateDir 'release.json') -Encoding UTF8

[pscustomobject]@{
    Candidate = $candidateDir
    Version = $Version
    Added = $candidateManifest.summary.added
    Modified = $candidateManifest.summary.modified
    Removed = 0
    ApprovalSHA256 = $approvalHash
    ArtifactSHA256 = $artifactHash
}
