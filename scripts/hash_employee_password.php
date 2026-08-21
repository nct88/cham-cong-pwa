<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

$options = getopt('', ['username:', 'password:', 'output:', 'from-plain:', 'print-only', 'help']);
if (isset($options['help'])) {
    fwrite(STDOUT, <<<TXT
Tạo hoặc cập nhật hash mật khẩu nhân viên (PASSWORD_DEFAULT).

Một người (nhập mật khẩu từ stdin nếu bỏ --password):
  php scripts/hash_employee_password.php --username=admin --output=/var/lib/dung.pro/employee_credentials.json

Nhiều người từ file JSON username => mật khẩu rõ (file này phải gitignore, xóa ngay sau khi chạy):
  php scripts/hash_employee_password.php --from-plain=passwords.plain.json --output=/var/lib/dung.pro/employee_credentials.json

Chỉ in hash, không ghi file:
  php scripts/hash_employee_password.php --username=admin --print-only

TXT);
    exit(0);
}

$output = isset($options['output']) ? (string) $options['output'] : '';
$printOnly = isset($options['print-only']);
$fromPlain = isset($options['from-plain']) ? (string) $options['from-plain'] : '';

$entries = [];
if ($fromPlain !== '') {
    if (!is_readable($fromPlain)) {
        fwrite(STDERR, "Cannot read --from-plain file.\n");
        exit(2);
    }
    $decoded = json_decode((string) file_get_contents($fromPlain), true);
    if (!is_array($decoded) || $decoded === []) {
        fwrite(STDERR, "--from-plain must be a non-empty JSON object of username => password.\n");
        exit(2);
    }
    foreach ($decoded as $username => $password) {
        if (!is_string($username) || $username === '' || !is_string($password) || $password === '') {
            fwrite(STDERR, "Invalid username/password pair in --from-plain.\n");
            exit(2);
        }
        $entries[$username] = $password;
    }
} else {
    $username = isset($options['username']) ? trim((string) $options['username']) : '';
    if ($username === '') {
        fwrite(STDERR, "Required: --username or --from-plain. See --help.\n");
        exit(2);
    }
    if (isset($options['password'])) {
        $password = (string) $options['password'];
    } else {
        fwrite(STDOUT, 'Password: ');
        $password = trim((string) fgets(STDIN));
    }
    if ($password === '') {
        fwrite(STDERR, "Password must not be empty.\n");
        exit(3);
    }
    $entries[$username] = $password;
}

if (!$printOnly && $output === '') {
    fwrite(STDERR, "Required: --output unless --print-only.\n");
    exit(2);
}

$hashes = [];
foreach ($entries as $username => $password) {
    $hash = password_hash($password, PASSWORD_DEFAULT);
    if (!is_string($hash) || $hash === '') {
        fwrite(STDERR, "Cannot hash password for {$username}.\n");
        exit(5);
    }
    $hashes[$username] = $hash;
}

if ($printOnly) {
    echo json_encode($hashes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
}

$existing = [];
if (is_readable($output)) {
    $decoded = json_decode((string) file_get_contents($output), true);
    if (is_array($decoded)) {
        $existing = $decoded;
    }
}

$merged = array_merge($existing, $hashes);
$payload = json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if (!is_string($payload)) {
    fwrite(STDERR, "Cannot encode credential store.\n");
    exit(7);
}

$directory = dirname($output);
if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
    fwrite(STDERR, "Cannot create credential directory.\n");
    exit(3);
}

$temporary = $output . '.tmp.' . bin2hex(random_bytes(6));
if (file_put_contents($temporary, $payload, LOCK_EX) === false) {
    fwrite(STDERR, "Cannot write credential store.\n");
    exit(8);
}
chmod($temporary, 0600);
if (!rename($temporary, $output)) {
    @unlink($temporary);
    fwrite(STDERR, "Cannot activate credential store.\n");
    exit(9);
}
chmod($output, 0600);

$rosterPath = dirname(__DIR__) . '/employees.local.php';
if (is_readable($rosterPath)) {
    $loaded = require $rosterPath;
    $employees = is_array($loaded['employees'] ?? null) ? $loaded['employees'] : (is_array($loaded) ? $loaded : []);
    foreach (array_keys($hashes) as $username) {
        if (!isset($employees[$username])) {
            fwrite(STDERR, "Warning: {$username} is not in employees.local.php\n");
        }
    }
}

fwrite(STDOUT, 'Updated credential hashes: ' . implode(', ', array_keys($hashes)) . PHP_EOL);
