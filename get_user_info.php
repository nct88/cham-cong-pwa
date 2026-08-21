<?php
require_once 'config.php';
header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['username'])) {
    echo json_encode(['ok' => false]);
    exit;
}

$username = $_SESSION['username'] ?? '';
$isAdmin = !empty($_SESSION['is_admin']);

// Nguồn cấu hình ca: mặc định là chính user; admin có thể chọn hồ sơ bộ phận để test
$configUser = $username;
$activeProfile = '';
if ($isAdmin) {
    $requestedProfile = sanitizeText($_GET['profile'] ?? '');
    $resolvedProfile = resolveTestProfileUsername($requestedProfile);
    if ($resolvedProfile !== null) {
        $configUser = $resolvedProfile;
        $activeProfile = $resolvedProfile;
    }
}

$location = getEmployeeLocationConfig($configUser);
$shiftGuide = getShiftGuideData($configUser);

global $employees;
$configEmployee = $employees[$configUser] ?? [];
$usesFull = ($activeProfile !== '')
    ? usesFullShiftLabel($configEmployee)
    : ((($_SESSION['key'] ?? '') === 'thu-ngan') || (($_SESSION['shift_label_mode'] ?? '') === 'full'));
$today = getNow()->format('Y-m-d');
$todaySwap = getSwapForUser($configUser, $today);

$response = [
    'ok' => true,
    'username' => $username,
    'name' => $_SESSION['name'] ?? '',
    'role' => ($activeProfile !== '')
        ? ($configEmployee['report_role'] ?? ($configEmployee['role'] ?? ''))
        : ($_SESSION['role'] ?? ''),
    'key' => $_SESSION['key'] ?? '',
    'shift_label_mode' => $_SESSION['shift_label_mode'] ?? '',
    'uses_full_shift_label' => $usesFull,
    'is_admin' => $isAdmin,
    'location' => $location,
    'shift_guide' => $shiftGuide,
    'gps_max_accuracy' => GPS_MAX_ACCURACY_METERS,
    'late_grace_seconds' => LATE_GRACE_PERIOD_SECONDS,
    'late_report_threshold_seconds' => LATE_REPORT_THRESHOLD_SECONDS,
    'shift_recommendations' => getRecommendedShifts($configUser, $today),
    'registered_shift' => $todaySwap['shift'] ?? '',
    'registered_shift_kind' => $todaySwap['kind'] ?? '',
    'vapid_public_key' => getVapidConfig()['publicKey'] ?? '',
];

if ($isAdmin) {
    $response['profiles'] = getTestableProfiles();
    $response['active_profile'] = $activeProfile;
}

echo json_encode($response);
?>
