<?php
require_once 'config.php';

header('Content-Type: application/json; charset=utf-8');

try {
    if (empty($_SESSION['is_admin'])) {
        http_response_code(403);
        throw new Exception('Không có quyền admin');
    }

    $date = !empty($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'])
        ? $_GET['date']
        : getNow()->format('Y-m-d');

    $snapshot = getDailyAttendanceSnapshot($date);
    $logsByUser = [];
    foreach ($snapshot['daily_logs'] as $log) {
        $username = $log['username'] ?? '';
        if ($username === '') {
            continue;
        }
        if (!isset($logsByUser[$username])) {
            $logsByUser[$username] = [];
        }
        $logsByUser[$username][] = $log;
    }

    $branches = [];
    foreach (getReportStructure() as $branch => $groups) {
        $branchItem = [
            'name' => $branch,
            'groups' => [],
        ];

        foreach ($groups as $groupName => $members) {
            $groupItem = [
                'name' => $groupName,
                'employees' => [],
            ];

            foreach ($members as $username) {
                $employeeSnapshot = $snapshot['employees'][$username] ?? null;
                if (!$employeeSnapshot) {
                    continue;
                }

                $userLogs = $logsByUser[$username] ?? [];
                $latestOut = null;
                foreach ($userLogs as $log) {
                    if (($log['type'] ?? '') === 'out' && (!array_key_exists('effective', $log) || !empty($log['effective']))) {
                        $latestOut = $log;
                    }
                }

                $groupItem['employees'][] = [
                    'username' => $username,
                    'name' => $employeeSnapshot['name'] ?? '',
                    'role' => $employeeSnapshot['role'] ?? '',
                    'status' => $employeeSnapshot['status'] ?? 'no_checkin',
                    'status_label' => $employeeSnapshot['status_label'] ?? '',
                    'shift' => $employeeSnapshot['shift'] ?? '',
                    'replacement_note' => $employeeSnapshot['replacement_note'] ?? '',
                    'swap_partner' => $employeeSnapshot['swap_partner'] ?? '',
                    'swap_partner_name' => $employeeSnapshot['swap_partner_name'] ?? '',
                    'swap_kind' => $employeeSnapshot['swap_kind'] ?? '',
                    'swap_from_shift' => $employeeSnapshot['swap_from_shift'] ?? '',
                    'latest_in' => $employeeSnapshot['latest_in'],
                    'latest_out' => $latestOut,
                    'timing_info' => $employeeSnapshot['timing_info'],
                    'logs' => $userLogs,
                ];
            }

            $branchItem['groups'][] = $groupItem;
        }

        $branches[] = $branchItem;
    }

    echo json_encode([
        'ok' => true,
        'date' => $date,
        'branches' => $branches,
        'late_entries' => $snapshot['late_entries'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    if (http_response_code() < 400) {
        http_response_code(400);
    }
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
?>
