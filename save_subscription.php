<?php
require_once __DIR__ . '/push_lib.php';

header('Content-Type: application/json; charset=utf-8');

try {
    if (!isset($_SESSION['username'])) {
        throw new Exception('Chưa đăng nhập');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        throw new Exception('Method not allowed');
    }

    $username = $_SESSION['username'];
    $input = parseJsonInput();
    $action = sanitizeText($input['action'] ?? 'subscribe');

    if ($action === 'unsubscribe') {
        removePushSub($username, sanitizeText($input['endpoint'] ?? ''));
        echo json_encode(['ok' => true, 'unsubscribed' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $sub = $input['subscription'] ?? null;
    if (!is_array($sub) || empty($sub['endpoint'])) {
        throw new Exception('Subscription không hợp lệ');
    }

    savePushSub($username, $sub);
    echo json_encode(['ok' => true, 'saved' => true], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
?>
