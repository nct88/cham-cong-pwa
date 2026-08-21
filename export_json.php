<?php
require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');

$provided = (string) ($_GET['token'] ?? '');
if (!isValidSharedSecret(SHEETS_SYNC_TOKEN, $provided)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Forbidden'], JSON_UNESCAPED_UNICODE);
    exit;
}

$month = (!empty($_GET['month']) && preg_match('/^\d{4}-\d{2}$/', $_GET['month']))
    ? $_GET['month']
    : getNow()->format('Y-m');

$monthStart = DateTime::createFromFormat('Y-m-d', $month . '-01', getAppTimezone());
if (!$monthStart) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Tháng không hợp lệ'], JSON_UNESCAPED_UNICODE);
    exit;
}
$monthEnd = (clone $monthStart)->modify('last day of this month');
$today = getNow();
// Chỉ đồng bộ tới hôm nay (không tính ngày tương lai)
$lastDay = ($monthEnd > $today) ? clone $today : clone $monthEnd;

$reportEmployees = getReportEmployees();
$groupMap = getEmployeeGroupMap();

$emps = [];
foreach ($reportEmployees as $username => $employee) {
    $emps[$username] = [
        'username' => $username,
        'name' => $employee['name'],
        'branch' => $groupMap[$username]['branch'] ?? ($employee['branch'] ?? ''),
        'group' => $groupMap[$username]['group'] ?? '',
        'role' => $employee['report_role'] ?? ($employee['role'] ?? ''),
        'cells' => new stdClass(),
        'work_days' => 0,
        'off_days' => 0,
        'inferred_off_days' => 0,
        'no_checkin_days' => 0,
        'late_days' => 0,
        'early_leave_days' => 0,
    ];
}

$cellsByUser = [];
foreach (array_keys($emps) as $username) {
    $cellsByUser[$username] = [];
}

$period = new DatePeriod($monthStart, new DateInterval('P1D'), (clone $lastDay)->modify('+1 day'));
foreach ($period as $dateObj) {
    $date = $dateObj->format('Y-m-d');
    $snapshot = getDailyAttendanceSnapshot($date);
    foreach ($emps as $username => &$row) {
        $es = $snapshot['employees'][$username] ?? null;
        if (!$es) {
            continue;
        }
        // Bỏ qua ngày trước khi nhân viên bắt đầu làm việc
        if ($date < getEmployeeStartDate($username)) {
            continue;
        }

        $status = $es['status'] ?? 'no_checkin';
        $timingIn = $es['timing_info'] ?? null;
        $timingOut = $es['timing_out'] ?? null;
        $late = is_array($timingIn) && ($timingIn['status'] ?? '') === 'late' && !empty($timingIn['reportable']);
        $early = is_array($timingOut) && ($timingOut['status'] ?? '') === 'early_out' && !empty($timingOut['reportable']);

        $cellsByUser[$username][$date] = [
            'status' => $status,
            'shift' => $es['shift'] ?? '',
            'late' => $late,
            'early' => $early,
            'swap' => $es['swap_partner_name'] ?? '',
        ];

        if ($status === 'worked') {
            $row['work_days']++;
            if ($late) {
                $row['late_days']++;
            }
            if ($early) {
                $row['early_leave_days']++;
            }
        } elseif ($status === 'off') {
            $row['off_days']++;
        } elseif ($status === 'off_inferred') {
            $row['inferred_off_days']++;
        } else {
            $row['no_checkin_days']++;
        }
    }
    unset($row);
}

foreach ($emps as $username => &$row) {
    $row['cells'] = $cellsByUser[$username] ?: new stdClass();
}
unset($row);

echo json_encode([
    'ok' => true,
    'month' => $month,
    'today' => $today->format('Y-m-d'),
    'days_in_month' => (int) $monthEnd->format('d'),
    'generated_at' => $today->format('Y-m-d H:i:s'),
    'employees' => array_values($emps),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
?>
