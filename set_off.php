<?php
require_once 'config.php';

header('Content-Type: application/json; charset=utf-8');

try {
    if (empty($_SESSION['is_admin'])) {
        http_response_code(403);
        throw new Exception('Không có quyền admin');
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        throw new Exception('Method not allowed');
    }

    $input = parseJsonInput();
    $targetUser = sanitizeText($input['username'] ?? '');
    $date = sanitizeText($input['date'] ?? '');
    $off = !empty($input['off']);
    $reason = sanitizeText($input['reason'] ?? '');

    if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $date = getNow()->format('Y-m-d');
    }

    $reportEmployees = getReportEmployees();
    if (!isset($reportEmployees[$targetUser])) {
        throw new Exception('Nhân viên không hợp lệ');
    }

    // Admin chấm OFF (thường là nghỉ đột xuất) → mặc định lý do "Nghỉ đột xuất"
    if ($off && $reason === '') {
        $reason = 'Nghỉ đột xuất';
    }

    setEmployeeOff($targetUser, $date, $off, $reason);

    echo json_encode([
        'ok' => true,
        'username' => $targetUser,
        'date' => $date,
        'off' => $off,
        'reason' => $off ? $reason : '',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    if (http_response_code() < 400) {
        http_response_code(400);
    }
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
?>
