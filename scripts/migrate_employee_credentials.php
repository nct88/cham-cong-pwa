<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

$options = getopt('', ['source-config:', 'output:']);
$sourceConfig = isset($options['source-config']) ? realpath((string) $options['source-config']) : false;
$output = isset($options['output']) ? (string) $options['output'] : '';

if ($sourceConfig === false || !is_file($sourceConfig) || $output === '') {
    fwrite(STDERR, "Usage: php migrate_employee_credentials.php --source-config=/absolute/config.php --output=/absolute/employee_credentials.json\n");
    exit(2);
}

$outputDirectory = dirname($output);
if (!is_dir($outputDirectory) && !mkdir($outputDirectory, 0700, true) && !is_dir($outputDirectory)) {
    fwrite(STDERR, "Cannot create credential directory.\n");
    exit(3);
}

require $sourceConfig;
if (!isset($employees) || !is_array($employees)) {
    fwrite(STDERR, "Employee configuration is unavailable.\n");
    exit(4);
}

$hashes = [];
foreach ($employees as $username => $employee) {
    $password = is_array($employee) ? (string) ($employee['password'] ?? '') : '';
    if (!is_string($username) || $username === '' || $password === '') {
        continue;
    }
    $hash = password_hash($password, PASSWORD_DEFAULT);
    if (!is_string($hash) || $hash === '') {
        fwrite(STDERR, "Cannot hash all employee credentials.\n");
        exit(5);
    }
    $hashes[$username] = $hash;
}

if (count($hashes) !== count($employees)) {
    fwrite(STDERR, "Credential count does not match employee count.\n");
    exit(6);
}

$payload = json_encode($hashes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
if (!is_string($payload)) {
    fwrite(STDERR, "Cannot encode credential store.\n");
    exit(7);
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

fwrite(STDOUT, 'Migrated credential hashes: ' . count($hashes) . PHP_EOL);

