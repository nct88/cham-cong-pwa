<?php
declare(strict_types=1);

$path = $argv[1] ?? '';
$credentials = $path !== '' ? json_decode((string) file_get_contents($path), true) : null;
$valid = is_array($credentials)
    && count($credentials) === 2
    && password_verify('sample-password-a', (string) ($credentials['sample_a'] ?? ''))
    && password_verify('sample-password-b', (string) ($credentials['sample_b'] ?? ''));

exit($valid ? 0 : 1);

