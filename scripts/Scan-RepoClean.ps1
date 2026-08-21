param()

$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$failures = @()

$forbiddenExact = @(
    '.env',
    'config.local.php',
    'employees.local.php',
    'employee_credentials.json',
    'devices.json',
    'push_test.php',
    '_gdcheck.php',
    '_genvapid.php',
    '_pushcheck.php'
)

foreach ($name in $forbiddenExact) {
    $path = Join-Path $projectRoot $name
    if (Test-Path -LiteralPath $path) {
        $failures += "Forbidden path present: $name"
    }
}

foreach ($dirName in @('logs', 'releases', 'temp', '.project-memory')) {
    $path = Join-Path $projectRoot $dirName
    if (Test-Path -LiteralPath $path) {
        $failures += "Forbidden directory present: $dirName"
    }
}

$skipDirNames = @('.git', 'android')
$textExtensions = @('.php', '.js', '.html', '.json', '.md', '.ps1', '.sh', '.example', '.htaccess', '.env.example')
$secretPatterns = @(
    @{ Name = 'telegram-bot-token'; Regex = '\d{8,}:[A-Za-z0-9_-]{30,}' },
    @{ Name = 'private-key'; Regex = '-----BEGIN (?:RSA |OPENSSH |EC )?PRIVATE KEY-----' },
    @{ Name = 'query-token-literal'; Regex = '[?&]token=[A-Za-z0-9_-]{16,}' }
)

$files = Get-ChildItem -LiteralPath $projectRoot -Recurse -File | Where-Object {
    $rel = $_.FullName.Substring($projectRoot.Length).TrimStart('\', '/')
    $parts = $rel -split '[\\/]'
    -not ($parts | Where-Object { $_ -in $skipDirNames })
}

foreach ($file in $files) {
    $rel = $file.FullName.Substring($projectRoot.Length).TrimStart('\', '/').Replace('\', '/')
    if ($rel -match '(?i)\.(zip|tar|gz|pem|p12|ppk)$') {
        $failures += "Archive or key file: $rel"
        continue
    }
    $ext = $file.Extension.ToLowerInvariant()
    $isDotfile = $file.Name.StartsWith('.')
    if (-not $isDotfile -and $ext -notin $textExtensions -and $file.Name -ne '.htaccess' -and $file.Name -ne '.env.example') {
        continue
    }
    $content = Get-Content -Raw -LiteralPath $file.FullName
    foreach ($pattern in $secretPatterns) {
        if ($content -match $pattern.Regex) {
            $failures += "$($pattern.Name) in $rel"
        }
    }
    $passwordAssignment = "['""]password['""]\s*=>\s*['""][^'""]+['""]"
    if ($rel -notmatch '^(tests/|examples/|employees\.example\.php$)' -and $content -match $passwordAssignment) {
        $failures += "plaintext password assignment in $rel"
    }
}

if ($failures.Count -gt 0) {
    $failures | ForEach-Object { Write-Error $_ }
    exit 1
}

[pscustomobject]@{
    Root = $projectRoot
    FilesScanned = $files.Count
    Status = 'CLEAN'
}
