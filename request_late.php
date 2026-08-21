<?php
require_once 'config.php';

header('Content-Type: application/json; charset=utf-8');

try {
    if (!isset($_SESSION['username'])) {
        throw new Exception('Chưa đăng nhập');
    }

    $username = $_SESSION['username'];
    $isAdmin = !empty($_SESSION['is_admin']);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $today = getNow()->format('Y-m-d');

    if ($method === 'GET') {
        $records = getLateExcuseRecords();
        $mine = [];
        foreach ($records as $date => $entry) {
            $map = offEntryToMap($entry);
            if (array_key_exists($username, $map)) {
                $mine[] = ['date' => $date, 'reason' => sanitizeText($map[$username] ?? '')];
            }
        }
        usort($mine, static function ($a, $b) {
            return strcmp($a['date'], $b['date']);
        });
        echo json_encode(['ok' => true, 'today' => $today, 'requests' => $mine], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($method !== 'POST') {
        throw new Exception('Method not allowed');
    }

    $input = parseJsonInput();
    $date = sanitizeText($input['date'] ?? '');
    $on = array_key_exists('on', $input) ? !empty($input['on']) : true;
    $reason = sanitizeText($input['reason'] ?? '');

    if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        throw new Exception('Ngày không hợp lệ');
    }
    if (!$isAdmin && $date < $today) {
        throw new Exception('Chỉ được xin vào muộn từ hôm nay trở đi');
    }
    if ($on && $reason === '') {
        throw new Exception('Vui lòng nhập lý do xin vào muộn');
    }

    setLateExcuse($username, $date, $on, $reason);

    $empName = $_SESSION['name'] ?? $username;
    $empRole = $_SESSION['role'] ?? '';
    $displayDate = date('d/m/Y', strtotime($date));
    if ($on) {
        $msgLines = [
            '🅿️ XIN VÀO MUỘN (trễ có phép)',
            '',
            '👤 Nhân viên: ' . $empName . ($empRole !== '' ? ' (' . $empRole . ')' : ''),
            '📅 Ngày: ' . $displayDate,
            '📝 Lý do: ' . $reason,
            '🕒 Đăng ký lúc: ' . getNow()->format('H:i - d/m/Y'),
        ];
    } else {
        $msgLines = [
            '↩️ HỦY XIN VÀO MUỘN',
            '',
            '👤 Nhân viên: ' . $empName,
            '📅 Ngày: ' . $displayDate,
        ];
    }
    sendTelegram(implode("\n", $msgLines));

    logAudit($on ? 'late_register' : 'late_cancel', $username, ['date' => $date, 'reason' => $reason], true);

    echo json_encode(['ok' => true, 'date' => $date, 'on' => $on, 'reason' => $reason], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(400);
    logAudit('late_request', $_SESSION['username'] ?? 'unknown', ['input' => $input ?? null], false, $e->getMessage());
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
?>
