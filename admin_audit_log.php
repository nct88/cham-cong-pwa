<?php
require_once 'config.php';

header('Content-Type: application/json; charset=utf-8');

try {
    if (empty($_SESSION['is_admin'])) {
        http_response_code(403);
        throw new Exception('Không có quyền admin');
    }

    $today = getNow();
    $usernameFilter = sanitizeText($_GET['username'] ?? '');
    $fromDate = sanitizeText($_GET['from'] ?? '');
    $toDate = sanitizeText($_GET['to'] ?? $today->format('Y-m-d'));

    if ($fromDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
        $fromDate = (clone $today)->modify('-30 days')->format('Y-m-d');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
        $toDate = $today->format('Y-m-d');
    }

    $fromYm = substr($fromDate, 0, 7);
    $toYm = substr($toDate, 0, 7);

    $entries = readAuditLog($fromYm, $toYm, $usernameFilter);

    // readAuditLog chỉ lọc theo tháng — lọc lại chính xác theo khoảng ngày đã chọn
    $entries = array_values(array_filter($entries, static function ($e) use ($fromDate, $toDate) {
        $d = substr($e['ts'] ?? '', 0, 10);
        return $d >= $fromDate && $d <= $toDate;
    }));

    usort($entries, static function ($a, $b) {
        return strcmp($b['ts'] ?? '', $a['ts'] ?? '');
    });

    echo json_encode([
        'ok' => true,
        'from' => $fromDate,
        'to' => $toDate,
        'username' => $usernameFilter,
        'entries' => $entries,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    if (http_response_code() < 400) {
        http_response_code(400);
    }
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
?>
