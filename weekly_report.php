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

$anchorDate = null;
if (PHP_SAPI === 'cli' && !empty($argv[1]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $argv[1])) {
    $anchorDate = $argv[1];
} elseif (!empty($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'])) {
    $anchorDate = $_GET['date'];
}

$anchor = $anchorDate
    ? DateTime::createFromFormat('Y-m-d', $anchorDate, getAppTimezone())
    : getNow();

if (!$anchor) {
    exit("Ngày không hợp lệ\n");
}

$weekStart = clone $anchor;
$weekStart->modify('monday this week');
$weekEnd = clone $anchor;

$message = buildWeeklyReportMessage($weekStart->format('Y-m-d'), $weekEnd->format('Y-m-d'));
sendTelegram($message);

echo "✅ Đã gửi báo cáo tuần từ {$weekStart->format('Y-m-d')} đến {$weekEnd->format('Y-m-d')} lên Telegram\n";
?>
