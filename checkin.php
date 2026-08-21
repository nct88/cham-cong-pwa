<?php
require_once 'config.php';

header('Content-Type: application/json; charset=utf-8');

try {
    if (!isset($_SESSION['username'])) {
        throw new Exception('Chưa đăng nhập');
    }

    $username = $_SESSION['username'];
    $name = $_SESSION['name'] ?? $username;
    $role = $_SESSION['role'] ?? '';
    $isAdmin = !empty($_SESSION['is_admin']);

    $input = parseJsonInput();
    $type = sanitizeText($input['type'] ?? '');
    $shift = sanitizeText($input['shift'] ?? '');
    $profile = sanitizeText($input['profile'] ?? '');
    $latitude = isset($input['latitude']) ? (float) $input['latitude'] : null;
    $longitude = isset($input['longitude']) ? (float) $input['longitude'] : null;
    $accuracy = isset($input['accuracy']) ? (float) $input['accuracy'] : null;

    if (!in_array($type, ['in', 'out'], true)) {
        throw new Exception('Loại chấm công không hợp lệ');
    }

    if ($shift === '') {
        throw new Exception('Chưa chọn ca làm việc');
    }

    // Admin có thể chọn hồ sơ của một bộ phận để test khung giờ/ca của bộ phận đó.
    // Log vẫn ghi dưới username admin (không nằm trong báo cáo) nên không làm bẩn dữ liệu.
    $shiftUser = $username;
    if ($isAdmin && $profile !== '') {
        $resolvedProfile = resolveTestProfileUsername($profile);
        if ($resolvedProfile === null) {
            throw new Exception('Hồ sơ bộ phận để test không hợp lệ');
        }
        $shiftUser = $resolvedProfile;
    }

    $allowedShifts = array_keys(getShiftDefinitions($shiftUser, $type));
    if (!in_array($shift, $allowedShifts, true)) {
        throw new Exception('Ca làm việc không hợp lệ');
    }

    $now = getNow();
    $today = $now->format('Y-m-d');
    $time = $now->format('H:i:s');
    $datetime = $now->format('Y-m-d H:i:s');

    $countLogs = static function (array $logs, string $username, string $type): array {
        $checkinCount = 0;
        $currentTypeCount = 0;
        $latestInLog = null;
        $latestSameType = null;
        foreach ($logs as $log) {
            if (($log['username'] ?? '') !== $username) {
                continue;
            }
            if (($log['type'] ?? '') === 'in') {
                $checkinCount++;
                $latestInLog = $log;
            }
            if (($log['type'] ?? '') === $type) {
                $currentTypeCount++;
                if (!array_key_exists('effective', $log) || !empty($log['effective'])) {
                    $latestSameType = $log; // log cùng loại còn hiệu lực, mới nhất (logs đã sort tăng dần)
                }
            }
        }
        return [$checkinCount, $currentTypeCount, $latestInLog, $latestSameType];
    };

    $date = $today;
    $logs = getDailyLogsByDate($today);
    [$checkinCount, $currentTypeCount, $latestInLog, $latestSameType] = $countLogs($logs, $username, $type);
    $isCrossDayOut = false;

    if ($type === 'out' && $checkinCount === 0) {
        // Ca xuyên đêm: tìm lần VÀO chưa có RA của hôm trước để ghép cặp đúng ngày
        $yesterday = (clone $now)->modify('-1 day')->format('Y-m-d');
        $yLogs = getDailyLogsByDate($yesterday);
        $yIn = false;
        $yOut = false;
        foreach ($yLogs as $log) {
            if (($log['username'] ?? '') !== $username) {
                continue;
            }
            if (array_key_exists('effective', $log) && empty($log['effective'])) {
                continue;
            }
            if (sanitizeText($log['shift'] ?? '') !== $shift) {
                continue;
            }
            if (($log['type'] ?? '') === 'in') {
                $yIn = true;
            } elseif (($log['type'] ?? '') === 'out') {
                $yOut = true;
            }
        }

        if (!($yIn && !$yOut)) {
            throw new Exception('Bạn chưa chấm vào ca nào trong ngày hôm nay');
        }

        $date = $yesterday;
        $logs = $yLogs;
        $isCrossDayOut = true;
        [$checkinCount, $currentTypeCount, $latestInLog, $latestSameType] = $countLogs($logs, $username, $type);
    }

    $logFile = getLogFilePath($date);

    if ($type === 'out' && $latestInLog) {
        $latestShift = sanitizeText($latestInLog['shift'] ?? '');
        if ($latestShift !== '' && $latestShift !== $shift) {
            throw new Exception('Ca ra phải trùng với ca vào gần nhất (' . $latestShift . '). Vui lòng chọn lại đúng ca để tránh lệch báo cáo.');
        }
    }

    if ($currentTypeCount >= 2) {
        $actionLabel = $type === 'in' ? 'Vào ca' : 'Ra ca';
        throw new Exception("⚠️ {$name}, {$actionLabel} chỉ được chấm tối đa 2 lần trong ngày (1 lần chính + 1 lần chỉnh lại).");
    }

    // Mô tả nội dung chấm lại + chống bấm trùng
    $isRecheck = $currentTypeCount >= 1;
    $recheckChange = '';
    if ($isRecheck && is_array($latestSameType)) {
        $prevShift = sanitizeText($latestSameType['shift'] ?? '');
        $prevTime = substr(sanitizeText($latestSameType['time'] ?? ''), 0, 8);
        $prevTs = !empty($latestSameType['datetime']) ? strtotime($latestSameType['datetime']) : 0;
        $secsSince = $prevTs ? ($now->getTimestamp() - $prevTs) : 99999;

        // Bấm trùng: cùng ca + trong vòng 90 giây → coi là nhầm, không tạo bản ghi
        if ($prevShift === $shift && $secsSince >= 0 && $secsSince < 90) {
            $actionLabel = $type === 'in' ? 'VÀO' : 'RA';
            throw new Exception("Bạn vừa chấm {$actionLabel} ca \"{$shift}\" lúc {$prevTime} rồi, không cần chấm lại.");
        }

        if ($prevShift !== '' && $prevShift !== $shift) {
            $recheckChange = "đổi ca \"{$prevShift}\" → \"{$shift}\"";
        } else {
            $recheckChange = "cập nhật giờ (ca \"{$shift}\" giữ nguyên, giờ cũ {$prevTime})";
        }
    }

    if (!$isAdmin) {
        $locationValidation = validateCheckinLocation($username, $latitude, $longitude, $accuracy);
        if (empty($locationValidation['ok'])) {
            throw new Exception($locationValidation['error'] ?? 'Không thể xác minh vị trí chấm công.');
        }
    } else {
        $locationValidation = [
            'ok' => true,
            'distance' => ($latitude !== null && $longitude !== null)
                ? round(calculateDistance(
                    getEmployeeLocationConfig($shiftUser)['latitude'],
                    getEmployeeLocationConfig($shiftUser)['longitude'],
                    $latitude,
                    $longitude
                ))
                : null,
        ];
    }

    $logEntry = [
        'username' => $username,
        'name' => $name,
        'role' => $role,
        'type' => $type,
        'shift' => $shift,
        'time' => $time,
        'datetime' => $datetime,
        'attempt' => $currentTypeCount + 1,
        'is_recheck' => $isRecheck,
        'effective' => true,
    ];

    if ($isCrossDayOut) {
        // Chấm ra sau nửa đêm: ghép vào ngày của lần vào trước, không tính giờ trễ/sớm
        $logEntry['cross_day'] = true;
    }

    if ($shiftUser !== $username) {
        $logEntry['test_profile'] = $shiftUser;
    }

    if ($latitude !== null && $longitude !== null) {
        $logEntry['latitude'] = $latitude;
        $logEntry['longitude'] = $longitude;
        $logEntry['distance'] = $locationValidation['distance'] ?? round(calculateDistance(
            getEmployeeLocationConfig($shiftUser)['latitude'],
            getEmployeeLocationConfig($shiftUser)['longitude'],
            $latitude,
            $longitude
        ));
    }

    if ($accuracy !== null) {
        $logEntry['accuracy'] = $accuracy;
    }

    $savedLogs = appendLogEntry($logFile, $logEntry);

    $timingInfo = $isCrossDayOut ? null : getShiftTimingInfo($shiftUser, $shift, $type, $datetime);
    // Trễ có phép: nếu đã xin vào muộn (có lý do) cho ngày này
    if (is_array($timingInfo) && ($timingInfo['status'] ?? '') === 'late' && isLateExcused($username, $date)) {
        $timingInfo['status'] = 'late_excused';
        $timingInfo['reportable'] = false;
        $timingInfo['text'] = 'Trễ có phép';
    }
    $timeInfo = '';
    if ($isCrossDayOut) {
        $timeInfo = ' (RA bù ca "' . $shift . '" hôm trước)';
    } elseif (is_array($timingInfo)) {
        if (!empty($timingInfo['text'])) {
            $timeInfo = ' (' . $timingInfo['text'] . ')';
        } elseif (($timingInfo['status'] ?? '') === 'on_time') {
            $timeInfo = ' (Đúng giờ ✅)';
        }
    }

    $action = $type === 'in' ? 'VÀO CA' : 'RA CA';
    $messageLines = [
        '🔔 ' . $action,
        '',
        '👤 Nhân viên: ' . $name . ' (' . $role . ')',
        '⏰ Thời gian: ' . $now->format('d/m/Y H:i:s') . $timeInfo,
        '📅 Ca làm: ' . $shift,
    ];

    if (isset($logEntry['distance'])) {
        $messageLines[] = '📍 Khoảng cách: ' . (int) $logEntry['distance'] . 'm';
    }

    if ($isRecheck) {
        $changeText = $recheckChange !== '' ? ': ' . $recheckChange : '';
        $messageLines[] = '🔁 Chấm lại lần ' . $logEntry['attempt'] . $changeText . ' (lịch sử cũ vẫn được lưu)';
    }

    sendTelegram(implode("\n", $messageLines));

    logAudit($type === 'in' ? 'checkin' : 'checkout', $username, [
        'shift' => $shift,
        'date' => $date,
        'attempt' => $logEntry['attempt'],
        'is_recheck' => $isRecheck,
        'distance' => $logEntry['distance'] ?? null,
        'accuracy' => $accuracy,
        'timing_status' => $timingInfo['status'] ?? null,
    ], true);

    echo json_encode([
        'ok' => true,
        'attempt' => $logEntry['attempt'],
        'is_recheck' => $isRecheck,
        'timing_info' => $timingInfo,
        'distance' => $logEntry['distance'] ?? null,
        'history_count' => count($savedLogs),
    ]);
} catch (Throwable $e) {
    http_response_code(400);
    logAudit(
        (isset($type) && $type === 'out') ? 'checkout' : 'checkin',
        $_SESSION['username'] ?? 'unknown',
        [
            'shift' => $shift ?? null,
            'latitude' => $latitude ?? null,
            'longitude' => $longitude ?? null,
            'accuracy' => $accuracy ?? null,
        ],
        false,
        $e->getMessage()
    );
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
?>
