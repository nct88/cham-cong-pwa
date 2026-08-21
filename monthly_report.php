<?php
require_once __DIR__ . '/config.php';

if (PHP_SAPI !== 'cli') {
    $webToken = getenv('REPORT_WEB_TOKEN') ?: '';
    $requestToken = sanitizeText($_GET['token'] ?? '');
    if ($webToken === '' || !hash_equals($webToken, $requestToken)) {
        http_response_code(403);
        exit("Forbidden\n");
    }
}

$today = getNow();
$targetMonth = null;

if (PHP_SAPI === 'cli' && !empty($argv[1]) && preg_match('/^\d{4}-\d{2}$/', $argv[1])) {
    $targetMonth = $argv[1];
} elseif (!empty($_GET['month']) && preg_match('/^\d{4}-\d{2}$/', $_GET['month'])) {
    $targetMonth = $_GET['month'];
}

if ($targetMonth === null) {
    $tomorrow = clone $today;
    $tomorrow->modify('+1 day');
    if ($today->format('m') !== $tomorrow->format('m')) {
        $targetMonth = $today->format('Y-m');
    } else {
        exit("Không phải ngày cuối tháng\n");
    }
}

$message = buildMonthlyReportMessage($targetMonth);
sendTelegram($message);

echo "✅ Đã gửi báo cáo tháng {$targetMonth} lên Telegram\n";
?>
