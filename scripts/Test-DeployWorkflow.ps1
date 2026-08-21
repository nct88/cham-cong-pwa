param(
    [Parameter(Mandatory = $true)][string]$CandidateDirectory
)

$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$candidate = (Resolve-Path -LiteralPath $CandidateDirectory).Path
$failures = @()

foreach ($script in Get-ChildItem -LiteralPath $PSScriptRoot -Filter '*.ps1' -File) {
    $tokens = $null
    $errors = $null
    [System.Management.Automation.Language.Parser]::ParseFile($script.FullName, [ref]$tokens, [ref]$errors) | Out-Null
    if ($errors.Count -gt 0) { $failures += "PowerShell parse: $($script.Name)" }
}

$bash = 'C:\Program Files\Git\bin\bash.exe'
if (-not (Test-Path -LiteralPath $bash)) { $failures += 'Git Bash unavailable' }
else {
    & $bash -n (Join-Path $PSScriptRoot 'remote_apply.sh')
    if ($LASTEXITCODE -ne 0) { $failures += 'remote_apply.sh syntax' }
}

$dryRunOutput = & powershell.exe -NoProfile -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot 'Deploy-Production.ps1') -CandidateDirectory $candidate 2>&1
if ($LASTEXITCODE -ne 0 -or ($dryRunOutput | Out-String) -notmatch 'DRY-RUN') { $failures += 'local dry-run' }

$previousErrorAction = $ErrorActionPreference
$ErrorActionPreference = 'SilentlyContinue'
& powershell.exe -NoProfile -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot 'Deploy-Production.ps1') -CandidateDirectory $candidate -Apply -ApprovalSha256 ('0' * 64) 2>$null | Out-Null
$wrongApprovalExit = $LASTEXITCODE
$ErrorActionPreference = $previousErrorAction
if ($wrongApprovalExit -eq 0) { $failures += 'wrong approval was accepted' }

$manifestPath = Join-Path $candidate 'deploy-manifest.json'
$manifest = Get-Content -Raw -LiteralPath $manifestPath | ConvertFrom-Json
$approval = (Get-FileHash $manifestPath -Algorithm SHA256).Hash
$recordedApproval = (Get-Content -Raw -LiteralPath (Join-Path $candidate 'APPROVAL_SHA256.txt')).Trim()
if ($approval -ne $recordedApproval) { $failures += 'approval hash mismatch' }
if ($manifest.summary.removed -ne 0) { $failures += 'candidate contains removals' }

$forbidden = @('devices.json', '.env', 'config.local.php', 'employees.local.php', 'employee_credentials.json', 'push_test.php', '_gdcheck.php', '_genvapid.php', '_pushcheck.php')
$deployFiles = @(Get-Content -LiteralPath (Join-Path $candidate 'deploy-files.txt'))
foreach ($path in $deployFiles) {
    if ($path -in $forbidden -or $path -match '(^|/)(logs|_backup_|temp|releases)(/|$)') {
        $failures += "forbidden candidate path: $path"
    }
}

if ($failures.Count -gt 0) {
    $failures | ForEach-Object { Write-Error $_ }
    exit 1
}

[pscustomobject]@{
    Candidate = $candidate
    PowerShellSyntax = 'PASS'
    BashSyntax = 'PASS'
    DryRun = 'PASS'
    WrongApprovalBlocked = 'PASS'
    ApprovalHash = 'PASS'
    RemovalCount = 0
    ForbiddenPathGate = 'PASS'
}
