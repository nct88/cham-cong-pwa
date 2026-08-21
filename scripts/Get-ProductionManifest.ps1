param(
    [string]$SshTarget = $env:DUNG_SSH_TARGET,
    [string]$RemoteRoot = $(if ($env:DUNG_DOCUMENT_ROOT) { $env:DUNG_DOCUMENT_ROOT } else { '/var/www/dung.pro' }),
    [string]$OutputPath = '',
    [string]$ExpectedHost = $env:DUNG_VPS_HOST
)

$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
if ([string]::IsNullOrWhiteSpace($SshTarget) -or [string]::IsNullOrWhiteSpace($ExpectedHost)) {
    throw 'Set DUNG_SSH_TARGET and DUNG_VPS_HOST (or pass -SshTarget / -ExpectedHost). Do not hardcode production hosts in the repository.'
}
$expectedRoot = if ($env:DUNG_DOCUMENT_ROOT) { $env:DUNG_DOCUMENT_ROOT } else { '/var/www/dung.pro' }
if ($RemoteRoot -ne $expectedRoot) {
    throw 'RemoteRoot must match DUNG_DOCUMENT_ROOT (default /var/www/dung.pro).'
}
if ($SshTarget -notmatch ('@' + [regex]::Escape($ExpectedHost) + '$')) { throw 'Unexpected SSH target.' }

$knownHost = & ssh-keygen -F $ExpectedHost 2>$null
if (-not $knownHost) { throw 'The production host key is not present in known_hosts.' }

$sshArgs = @('-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', '-o', 'ConnectTimeout=10', $SshTarget)
$canonical = (& ssh @sshArgs "readlink -f '$RemoteRoot'").Trim()
if ($LASTEXITCODE -ne 0 -or $canonical -ne $RemoteRoot) { throw 'Production document root verification failed.' }

$remoteCommand = "cd '$RemoteRoot' && find . -type f ! -path './logs/*' ! -path './_backup_*/*' ! -name devices.json ! -name '*.zip' -print0 | sort -z | xargs -0 sha256sum"
$lines = @(& ssh @sshArgs $remoteCommand)
if ($LASTEXITCODE -ne 0) { throw 'Could not read the production manifest.' }

$files = @()
foreach ($line in $lines) {
    if ($line -match '^([0-9a-fA-F]{64})\s+\./(.+)$') {
        $files += [ordered]@{ path = $matches[2].Replace('\', '/'); sha256 = $matches[1].ToUpperInvariant() }
    }
}
if ($files.Count -eq 0) { throw 'The production manifest is empty.' }

if (-not $OutputPath) {
    $stamp = [DateTimeOffset]::Now.ToString('yyyyMMdd-HHmmss')
    $OutputPath = Join-Path $projectRoot "report\production-manifest-$stamp.json"
}
$outputFull = [IO.Path]::GetFullPath($OutputPath)
$reportRoot = [IO.Path]::GetFullPath((Join-Path $projectRoot 'report')).TrimEnd('\') + '\'
if (-not $outputFull.StartsWith($reportRoot, [StringComparison]::OrdinalIgnoreCase)) {
    throw 'Production manifests must be written under report/.'
}
New-Item -ItemType Directory -Force -Path (Split-Path -Parent $outputFull) | Out-Null

$manifest = [ordered]@{
    schemaVersion = 1
    environment = 'production'
    host = $ExpectedHost
    documentRoot = $RemoteRoot
    generatedAt = [DateTimeOffset]::UtcNow.ToString('o')
    exclusions = @('logs/**', '_backup_*/**', 'devices.json', '*.zip')
    files = @($files | Sort-Object path)
}
$manifest | ConvertTo-Json -Depth 6 | Set-Content -LiteralPath $outputFull -Encoding UTF8
[pscustomobject]@{ OutputPath = $outputFull; FileCount = $files.Count; SHA256 = (Get-FileHash $outputFull -Algorithm SHA256).Hash }

