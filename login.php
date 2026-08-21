<?php
error_reporting(E_ALL);
ini_set('display_errors', '0');
require_once 'config.php';

header('Content-Type: application/json; charset=utf-8');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        throw new Exception('Method not allowed');
    }

    $input = parseJsonInput();
    if (empty($input)) {
        throw new Exception('Invalid JSON');
    }

    $username = sanitizeText($input['username'] ?? '');
    $password = sanitizeText($input['password'] ?? '');
    $deviceId = sanitizeText($input['deviceId'] ?? '');

    if ($username === '' || $password === '' || $deviceId === '') {
        throw new Exception('Thiếu thông tin đăng nhập');
    }

    global $employees;
    if (!isset($employees[$username]) || !verifyEmployeePassword($username, $password)) {
        throw new Exception('Tên đăng nhập hoặc mật khẩu không chính xác');
    }

    $deviceFile = getDeviceFilePath();
    $devices = safeReadJsonFile($deviceFile, []);
    if (!is_array($devices)) {
        $devices = [];
    }

    $cleanDevices = [];
    foreach ($devices as $registeredUsername => $registeredDeviceId) {
        if (isset($employees[$registeredUsername]) && sanitizeText($registeredDeviceId) !== '') {
            $cleanDevices[$registeredUsername] = (string) $registeredDeviceId;
        }
    }
    $devices = $cleanDevices;

    $existingUser = array_search($deviceId, $devices, true);
    if ($existingUser && $existingUser !== $username && !($employees[$username]['is_admin'] ?? false)) {
        throw new Exception('Thiết bị này đã được đăng ký cho nhân viên khác');
    }

    if (!($employees[$username]['is_admin'] ?? false)) {
        $devices[$username] = $deviceId;
        safeWriteJsonFile($deviceFile, $devices);
    }

    session_regenerate_id(true);
    $_SESSION['username'] = $username;
    $_SESSION['name'] = $employees[$username]['name'];
    $_SESSION['role'] = $employees[$username]['role'];
    $_SESSION['key'] = $employees[$username]['key'];
    $_SESSION['shift_label_mode'] = $employees[$username]['shift_label_mode'] ?? '';
    $_SESSION['is_admin'] = !empty($employees[$username]['is_admin']);

    echo json_encode(['ok' => true]);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
?>
