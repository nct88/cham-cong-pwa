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

    $deviceId = sanitizeText($input['deviceId'] ?? '');
    if ($deviceId === '') {
        throw new Exception('Device ID không hợp lệ');
    }

    global $employees;
    $deviceFile = getDeviceFilePath();
    $devices = safeReadJsonFile($deviceFile, []);
    if (!is_array($devices) || empty($devices)) {
        throw new Exception('Thiết bị chưa được đăng ký');
    }

    $devicesChanged = false;
    foreach ($devices as $registeredUsername => $registeredDeviceId) {
        if (!isset($employees[$registeredUsername]) || sanitizeText($registeredDeviceId) === '') {
            unset($devices[$registeredUsername]);
            $devicesChanged = true;
        }
    }

    if ($devicesChanged) {
        safeWriteJsonFile($deviceFile, $devices);
    }

    $username = array_search($deviceId, $devices, true);
    if (!$username || !isset($employees[$username])) {
        throw new Exception('Thiết bị chưa được đăng ký');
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
