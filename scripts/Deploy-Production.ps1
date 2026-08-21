param(
    [Parameter(Mandatory = $true)][string]$CandidateDirectory,
    [string]$SshTarget = $env:DUNG_SSH_TARGET,
    [string]$RemoteRoot = $(if ($env:DUNG_DOCUMENT_ROOT) { $env:DUNG_DOCUMENT_ROOT } else { '/var/www/dung.pro' }),
    [string]$ApprovalSha256 = '',
    [switch]$RemotePreflight,
    [switch]$Apply
)

$ErrorActionPreference = 'Stop'
$candidate = (Resolve-Path -LiteralPath $CandidateDirectory).Path
$manifestPath = Join-Path $candidate 'deploy-manifest.json'
$manifest = Get-Content -Raw -LiteralPath $manifestPath | ConvertFrom-Json
$expectedHost = $env:DUNG_VPS_HOST
$expectedRoot = if ($env:DUNG_DOCUMENT_ROOT) { $env:DUNG_DOCUMENT_ROOT } else { '/var/www/dung.pro' }
if ($Apply -or $RemotePreflight) {
    if ([string]::IsNullOrWhiteSpace($SshTarget) -or [string]::IsNullOrWhiteSpace($expectedHost)) {
        throw 'Set DUNG_SSH_TARGET and DUNG_VPS_HOST before remote operations. Do not hardcode production hosts in the repository.'
    }
}
if ($expectedHost -and ($manifest.target.host -ne $expectedHost -or $manifest.target.documentRoot -ne $expectedRoot -or $RemoteRoot -ne $expectedRoot)) {
    throw 'Candidate target does not match the configured production guard.'
}
if (-not $expectedHost -and $RemoteRoot -ne $manifest.target.documentRoot) {
    throw 'Candidate document root does not match -RemoteRoot.'
}
if (@($manifest.blockers).Count -gt 0) { throw 'Candidate contains unresolved blockers.' }

$actualApproval = (Get-FileHash $manifestPath -Algorithm SHA256).Hash
$artifactPath = Join-Path $candidate ("dung.pro-$($manifest.version).tar.gz")
$artifactHash = (Get-FileHash $artifactPath -Algorithm SHA256).Hash
$expectedLines = Get-Content -LiteralPath (Join-Path $candidate 'SHA256SUMS.txt')
if (-not ($expectedLines -contains "$artifactHash  $([IO.Path]::GetFileName($artifactPath))")) { throw 'Artifact checksum does not match SHA256SUMS.txt.' }

if ($Apply -and $RemotePreflight) { throw 'Choose either RemotePreflight or Apply, not both.' }

if (-not $Apply -and -not $RemotePreflight) {
    [pscustomobject]@{
        Mode = 'DRY-RUN'
        Candidate = $candidate
        Target = $SshTarget
        Added = $manifest.summary.added
        Modified = $manifest.summary.modified
        Removed = 0
        RequiredApprovalSHA256 = $actualApproval
        ProductionChanged = $false
    }
    return
}

if ($Apply -and ($ApprovalSha256 -notmatch '^[0-9A-Fa-f]{64}$' -or $ApprovalSha256.ToUpperInvariant() -ne $actualApproval)) {
    throw 'Approval SHA-256 is missing or does not match this exact candidate.'
}

$sshArgs = @('-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', '-o', 'ConnectTimeout=10', $SshTarget)
$canonical = (& ssh @sshArgs "readlink -f '$RemoteRoot'").Trim()
if ($LASTEXITCODE -ne 0 -or $canonical -ne $RemoteRoot) { throw 'Production root preflight failed.' }

$baselinePath = Join-Path $candidate 'remote-baseline.sha256'
if ((Get-Item $baselinePath).Length -gt 0) {
    Get-Content -LiteralPath $baselinePath | & ssh @sshArgs "cd '$RemoteRoot' && sha256sum -c -"
    if ($LASTEXITCODE -ne 0) { throw 'Production drift detected; rebuild the candidate.' }
}

$deployId = ([string]$manifest.version -replace '[^0-9A-Za-z._-]', '-') + '-' + [guid]::NewGuid().ToString('N')
$remoteTemp = "/tmp/dung-pro-deploy-$deployId"
& ssh @sshArgs "mkdir -m 700 '$remoteTemp'"
if ($LASTEXITCODE -ne 0) { throw 'Could not create the remote staging directory.' }

try {
    & scp -q -o BatchMode=yes -o StrictHostKeyChecking=yes $artifactPath "${SshTarget}:$remoteTemp/candidate.tar.gz"
    if ($LASTEXITCODE -ne 0) { throw 'Candidate upload failed.' }

    $preflightValue = if ($RemotePreflight) { '1' } else { '0' }
    $remoteCommand = "mkdir -m 700 '$remoteTemp/work' && tar -xzf '$remoteTemp/candidate.tar.gz' -C '$remoteTemp/work' && DUNG_DEPLOY_APPROVAL_SHA256='$actualApproval' DUNG_DEPLOY_PREFLIGHT_ONLY='$preflightValue' bash '$remoteTemp/work/tools/remote_apply.sh' '$remoteTemp/candidate.tar.gz' '$artifactHash' '$remoteTemp/work' '$RemoteRoot' '/var/backups/dung.pro' '/var/lib/dung.pro/employee_credentials.json' 'https://dung.pro/index.html'"
    & ssh @sshArgs $remoteCommand
    if ($LASTEXITCODE -ne 0) { throw 'Remote deployment failed or rolled back.' }
} finally {
    & ssh @sshArgs "case '$remoteTemp' in /tmp/dung-pro-deploy-*) rm -rf -- '$remoteTemp' ;; *) exit 2 ;; esac" | Out-Null
}

$mode = if ($RemotePreflight) { 'REMOTE-PREFLIGHT' } else { 'APPLIED' }
[pscustomobject]@{ Mode = $mode; Version = $manifest.version; ApprovalSHA256 = $actualApproval; Target = $SshTarget }
