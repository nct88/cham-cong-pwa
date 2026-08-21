<?php
require_once 'config.php';

header('Content-Type: application/json; charset=utf-8');

try {
    if (!isset($_SESSION['username'])) {
        throw new Exception('Chưa đăng nhập');
    }

    $username = $_SESSION['username'];
    $today = getNow()->format('Y-m-d');

    $requestedDate = trim($_GET['date'] ?? '');
    if ($requestedDate === '') {
        $date = $today;
    } else {
        $parsed = DateTime::createFromFormat('Y-m-d', $requestedDate);
        if (!$parsed || $parsed->format('Y-m-d') !== $requestedDate) {
            throw new Exception('Ngày không hợp lệ');
        }
        $date = $requestedDate > $today ? $today : $requestedDate;
    }

    $allLogs = getDailyLogsByDate($date);

    $userLogs = array_values(array_filter($allLogs, static function ($log) use ($username) {
        return isset($log['username']) && $log['username'] === $username;
    }));

    foreach ($userLogs as &$log) {
        $timingInfo = getShiftTimingInfo(
            $username,
            $log['shift'] ?? '',
            $log['type'] ?? 'in',
            $log['datetime'] ?? ($date . ' ' . ($log['time'] ?? '00:00:00'))
        );

        if (is_array($timingInfo) && !empty($timingInfo['text'])) {
            $log['timing_text'] = $timingInfo['text'];
            $log['timing_status'] = $timingInfo['status'] ?? '';
            $log['timing_minutes'] = $timingInfo['minutes'] ?? 0;
        }

        $log['attempt'] = (int) ($log['attempt'] ?? 1);
        $log['is_recheck'] = !empty($log['is_recheck']) || $log['attempt'] > 1;
        $log['effective'] = array_key_exists('effective', $log) ? !empty($log['effective']) : true;
    }
    unset($log);

    usort($userLogs, static function ($a, $b) {
        return compareLogEntries($b, $a);
    });

    echo json_encode(['ok' => true, 'date' => $date, 'today' => $today, 'logs' => $userLogs]);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
?>
