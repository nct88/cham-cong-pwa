<?php
require_once __DIR__ . '/config.php';

function pushB64Url(string $d): string {
    return rtrim(strtr(base64_encode($d), '+/', '-_'), '=');
}

function loadPushSubs(): array {
    $r = safeReadJsonFile(getPushSubsFilePath(), []);
    return is_array($r) ? $r : [];
}

function savePushSub(string $username, array $sub): void {
    $file = getPushSubsFilePath();
    $h = fopen($file, file_exists($file) ? 'c+' : 'w+');
    if (!$h) {
        return;
    }
    try {
        flock($h, LOCK_EX);
        $raw = stream_get_contents($h);
        $data = $raw ? json_decode($raw, true) : [];
        if (!is_array($data)) {
            $data = [];
        }
        $list = isset($data[$username]) && is_array($data[$username]) ? $data[$username] : [];
        $ep = $sub['endpoint'] ?? '';
        $list = array_values(array_filter($list, static function ($s) use ($ep) {
            return ($s['endpoint'] ?? '') !== $ep;
        }));
        $list[] = $sub;
        $data[$username] = $list;
        $payload = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        rewind($h);
        ftruncate($h, 0);
        fwrite($h, $payload !== false ? $payload : '[]');
        fflush($h);
        flock($h, LOCK_UN);
    } finally {
        fclose($h);
    }
}

function removePushSub(string $username, string $endpoint): void {
    $file = getPushSubsFilePath();
    if (!file_exists($file)) {
        return;
    }
    $h = fopen($file, 'c+');
    if (!$h) {
        return;
    }
    try {
        flock($h, LOCK_EX);
        $raw = stream_get_contents($h);
        $data = $raw ? json_decode($raw, true) : [];
        if (!is_array($data)) {
            $data = [];
        }
        if (isset($data[$username]) && is_array($data[$username])) {
            $data[$username] = array_values(array_filter($data[$username], static function ($s) use ($endpoint) {
                return ($s['endpoint'] ?? '') !== $endpoint;
            }));
            if (empty($data[$username])) {
                unset($data[$username]);
            }
        }
        $payload = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        rewind($h);
        ftruncate($h, 0);
        fwrite($h, $payload !== false ? $payload : '[]');
        fflush($h);
        flock($h, LOCK_UN);
    } finally {
        fclose($h);
    }
}

// Chuyển chữ ký ECDSA DER -> raw 64 byte (r||s) cho VAPID ES256
function ecdsaDerToRaw(string $der): string {
    $off = 0;
    if (ord($der[$off++]) !== 0x30) {
        return $der;
    }
    $len = ord($der[$off++]);
    if ($len & 0x80) {
        $n = $len & 0x7f;
        while ($n-- > 0) {
            $off++;
        }
    }
    $off++; // 0x02
    $rlen = ord($der[$off++]);
    $r = substr($der, $off, $rlen);
    $off += $rlen;
    $off++; // 0x02
    $slen = ord($der[$off++]);
    $s = substr($der, $off, $slen);
    $r = ltrim($r, "\0");
    $s = ltrim($s, "\0");
    $r = str_pad($r, 32, "\0", STR_PAD_LEFT);
    $s = str_pad($s, 32, "\0", STR_PAD_LEFT);
    return $r . $s;
}

function vapidAuthHeader(string $audience): ?string {
    $v = getVapidConfig();
    if (empty($v['pem']) || empty($v['publicKey'])) {
        return null;
    }
    $header = pushB64Url(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $payload = pushB64Url(json_encode(['aud' => $audience, 'exp' => time() + 43200, 'sub' => VAPID_SUBJECT]));
    $signingInput = $header . '.' . $payload;
    $der = '';
    if (!openssl_sign($signingInput, $der, $v['pem'], OPENSSL_ALGO_SHA256)) {
        return null;
    }
    $jwt = $signingInput . '.' . pushB64Url(ecdsaDerToRaw($der));
    return 'vapid t=' . $jwt . ', k=' . $v['publicKey'];
}

// Gửi 1 web push (không kèm payload — service worker hiển thị nội dung cố định)
function sendWebPush(array $sub): array {
    $endpoint = $sub['endpoint'] ?? '';
    if ($endpoint === '' || !function_exists('curl_init')) {
        return ['ok' => false, 'code' => 0];
    }
    $parts = parse_url($endpoint);
    if (empty($parts['scheme']) || empty($parts['host'])) {
        return ['ok' => false, 'code' => 0];
    }
    $aud = $parts['scheme'] . '://' . $parts['host'];
    $auth = vapidAuthHeader($aud);
    if (!$auth) {
        return ['ok' => false, 'code' => 0, 'err' => 'no_vapid'];
    }
    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Authorization: ' . $auth, 'TTL: 120', 'Urgency: high', 'Content-Length: 0', 'Content-Type:', 'Expect:'],
        CURLOPT_POSTFIELDS => '',
    ]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['ok' => ($code >= 200 && $code < 300), 'code' => $code];
}
?>
