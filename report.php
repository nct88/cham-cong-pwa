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

$reportDate = null;
if (PHP_SAPI === 'cli' && !empty($argv[1]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $argv[1])) {
    $reportDate = $argv[1];
} elseif (!empty($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'])) {
    $reportDate = $_GET['date'];
}

if ($reportDate === null) {
    $reportDate = getNow()->format('Y-m-d');
}

$message = buildDailyReportMessage($reportDate);
sendTelegram($message);

echo "✅ Đã gửi báo cáo ngày {$reportDate} lên Telegram\n";
?>
