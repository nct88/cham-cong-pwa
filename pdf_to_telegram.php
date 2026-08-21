<?php
require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');

$provided = (string) ($_POST['token'] ?? $_GET['token'] ?? '');
if (!isValidSharedSecret(SHEETS_SYNC_TOKEN, $provided)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Forbidden'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    if (empty($_FILES['pdf']) || ($_FILES['pdf']['error'] ?? 1) !== UPLOAD_ERR_OK) {
        throw new Exception('Thiếu file PDF tải lên');
    }

    $dry = !empty($_GET['dry']) || !empty($_POST['dry']);
    $caption = sanitizeText($_POST['caption'] ?? '');
    if ($caption === '') {
        $month = (!empty($_POST['month']) && preg_match('/^\d{4}-\d{2}$/', $_POST['month'])) ? $_POST['month'] : getNow()->format('Y-m');
        [$yy, $mm] = explode('-', $month);
        $caption = '📊 BẢNG CHẤM CÔNG THÁNG ' . $mm . '/' . $yy;
    }

    $tmpDir = sys_get_temp_dir();
    $base = $tmpDir . '/cc_' . bin2hex(random_bytes(6));
    $pdfPath = $base . '.pdf';
    if (!move_uploaded_file($_FILES['pdf']['tmp_name'], $pdfPath)) {
        // fallback cho trường hợp không phải uploaded file (test cli/curl -F vẫn là uploaded)
        if (!@copy($_FILES['pdf']['tmp_name'], $pdfPath)) {
            throw new Exception('Không lưu được file PDF tạm');
        }
    }

    // PDF -> PNG (trang đầu, 200 DPI)
    $pngPrefix = $base;
    $cmd = 'pdftoppm -png -r 200 -singlefile ' . escapeshellarg($pdfPath) . ' ' . escapeshellarg($pngPrefix) . ' 2>&1';
    exec($cmd, $out, $code);
    $pngPath = $pngPrefix . '.png';
    if ($code !== 0 || !is_file($pngPath)) {
        @unlink($pdfPath);
        throw new Exception('Lỗi pdftoppm: ' . implode(' ', $out));
    }

    // Cắt viền trắng thừa + thêm viền mỏng cho đẹp (nếu có ImageMagick)
    $finalPath = $pngPrefix . '_final.png';
    $convertOk = false;
    $cmd2 = 'convert ' . escapeshellarg($pngPath) . ' -trim +repage -bordercolor white -border 16 ' . escapeshellarg($finalPath) . ' 2>&1';
    @exec($cmd2, $o2, $c2);
    if ($c2 === 0 && is_file($finalPath)) {
        $convertOk = true;
    } else {
        $finalPath = $pngPath;
    }

    if ($dry) {
        // Trả ảnh trực tiếp để xem thử
        header_remove('Content-Type');
        header('Content-Type: image/png');
        readfile($finalPath);
        @unlink($pdfPath); @unlink($pngPath); if ($convertOk) @unlink($finalPath);
        exit;
    }

    // Gửi Telegram sendPhoto
    if (!function_exists('curl_init')) {
        throw new Exception('Server không có cURL');
    }
    $ch = curl_init('https://api.telegram.org/bot' . TELEGRAM_BOT_TOKEN . '/sendPhoto');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_TIMEOUT => 40,
        CURLOPT_POSTFIELDS => [
            'chat_id' => TELEGRAM_CHAT_ID,
            'caption' => $caption,
            'photo' => new CURLFile($finalPath, 'image/png', 'chamcong.png'),
        ],
    ]);
    $resp = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);

    @unlink($pdfPath); @unlink($pngPath); if ($convertOk) @unlink($finalPath);

    $r = json_decode((string) $resp, true);
    $ok = is_array($r) && !empty($r['ok']);
    echo json_encode([
        'ok' => $ok,
        'sent' => $ok,
        'error' => $ok ? '' : ($r['description'] ?? $err ?? 'unknown'),
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
?>
