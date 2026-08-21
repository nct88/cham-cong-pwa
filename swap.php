<?php
require_once 'config.php';

header('Content-Type: application/json; charset=utf-8');

try {
    if (!isset($_SESSION['username'])) {
        throw new Exception('Chưa đăng nhập');
    }

    global $employees;
    $username = $_SESSION['username'];
    $isAdmin = !empty($_SESSION['is_admin']);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $today = getNow()->format('Y-m-d');

    if ($method === 'GET') {
        // Đồng nghiệp cùng bộ phận
        $groupMap = getEmployeeGroupMap();
        $reportEmployees = getReportEmployees();
        $colleagues = [];

        // Với admin: nếu chưa nằm trong báo cáo, không có nhóm → trả toàn bộ để test
        $myGroup = $groupMap[$username] ?? null;
        foreach ($reportEmployees as $u => $emp) {
            if ($u === $username) {
                continue;
            }
            $g = $groupMap[$u] ?? null;
            if ($isAdmin || ($myGroup && $g && $g['branch'] === $myGroup['branch'] && $g['group'] === $myGroup['group'])) {
                $colleagues[] = ['username' => $u, 'name' => $emp['name']];
            }
        }

        $shiftOptions = array_keys(getShiftDefinitions($username, 'in'));

        $records = getSwapRecords();
        $mySwaps = [];
        foreach ($records as $date => $list) {
            if (!is_array($list)) {
                continue;
            }
            foreach ($list as $swap) {
                $a = $swap['a'] ?? '';
                $b = $swap['b'] ?? '';
                if ($a !== $username && $b !== $username) {
                    continue;
                }
                $isInitiator = ($a === $username);
                $partner = $isInitiator ? $b : $a;
                $kind = $swap['kind'] ?? 'partner';
                $myShift = $isInitiator ? ($swap['a_shift'] ?? '') : ($swap['b_shift'] ?? '');
                $mySwaps[] = [
                    'date' => $date,
                    'kind' => $kind,
                    'partner' => $partner,
                    'partner_name' => $employees[$partner]['name'] ?? $partner,
                    'my_shift' => $myShift,
                    'from_shift' => $kind === 'self' ? ($swap['from_shift'] ?? '') : '',
                    'to_shift' => $kind === 'self' ? $myShift : '',
                    'partner_shift' => $isInitiator ? ($swap['b_shift'] ?? '') : ($swap['a_shift'] ?? ''),
                    'is_initiator' => $isInitiator,
                ];
            }
        }
        usort($mySwaps, static function ($x, $y) {
            return strcmp($x['date'], $y['date']);
        });

        echo json_encode([
            'ok' => true,
            'today' => $today,
            'colleagues' => $colleagues,
            'shift_options' => $shiftOptions,
            'my_swaps' => $mySwaps,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($method !== 'POST') {
        throw new Exception('Method not allowed');
    }

    $input = parseJsonInput();
    $action = sanitizeText($input['action'] ?? 'create');

    if ($action === 'cancel') {
        $date = sanitizeText($input['date'] ?? '');
        if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new Exception('Ngày không hợp lệ');
        }
        // Admin huỷ được của bất kỳ ai; nhân viên chỉ huỷ của mình
        $targetUser = $isAdmin ? sanitizeText($input['username'] ?? $username) : $username;
        if ($targetUser === '') {
            $targetUser = $username;
        }

        $swapDetail = getSwapForUser($targetUser, $date);
        $changed = cancelSwapForUser($targetUser, $date);

        if ($changed) {
            $targetName = $employees[$targetUser]['name'] ?? $targetUser;
            $partnerName = ($swapDetail && !empty($swapDetail['partner']))
                ? ($employees[$swapDetail['partner']]['name'] ?? $swapDetail['partner'])
                : '';
            $msgLines = [
                '↩️ HỦY ĐỔI CA',
                '',
                '👤 ' . $targetName . ($partnerName !== '' ? ' ⇄ ' . $partnerName : ''),
                '📅 Ngày: ' . date('d/m/Y', strtotime($date)),
                '🕒 Lúc: ' . getNow()->format('H:i - d/m/Y'),
            ];
            sendTelegram(implode("\n", $msgLines));
        }

        logAudit('swap_cancel', $username, ['date' => $date, 'target_user' => $targetUser], true);
        echo json_encode([
            'ok' => true,
            'cancelled' => $changed,
            'date' => $date,
            'kind' => $swapDetail['kind'] ?? '',
            'restored_shift' => (($swapDetail['kind'] ?? '') === 'self') ? ($swapDetail['from_shift'] ?? '') : '',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'change_shift') {
        $fromShift = sanitizeText($input['from_shift'] ?? '');
        $toShift = sanitizeText($input['to_shift'] ?? '');
        $date = sanitizeText($input['date'] ?? '');

        if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new Exception('Ngày không hợp lệ');
        }
        if (!$isAdmin && $date < $today) {
            throw new Exception('Chỉ được đổi ca từ hôm nay trở đi');
        }

        $result = addPersonalShiftChangeRecord($username, $fromShift, $toShift, $date);
        $myName = $employees[$username]['name'] ?? $username;
        $msgLines = [
            '🔁 ĐỔI CA CÁ NHÂN',
            '',
            '👤 ' . $myName,
            '📅 Ngày: ' . date('d/m/Y', strtotime($date)),
            '🕒 Ca: "' . $result['from_shift'] . '" → "' . $result['to_shift'] . '"',
            '✍️ Đăng ký lúc: ' . getNow()->format('H:i - d/m/Y'),
        ];
        sendTelegram(implode("\n", $msgLines));

        logAudit('shift_change_create', $username, [
            'date' => $date,
            'from_shift' => $result['from_shift'],
            'to_shift' => $result['to_shift'],
        ], true);

        echo json_encode([
            'ok' => true,
            'kind' => 'self',
            'date' => $date,
            'from_shift' => $result['from_shift'],
            'to_shift' => $result['to_shift'],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action !== 'create') {
        throw new Exception('Thao tác đổi ca không hợp lệ');
    }

    // Tạo đổi ca
    $partner = sanitizeText($input['partner'] ?? '');
    $myShift = sanitizeText($input['my_shift'] ?? '');
    $partnerShift = sanitizeText($input['partner_shift'] ?? '');
    $date = sanitizeText($input['date'] ?? '');

    if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        throw new Exception('Ngày không hợp lệ');
    }
    if (!$isAdmin && $date < $today) {
        throw new Exception('Chỉ được đổi ca từ hôm nay trở đi');
    }

    $result = addSwapRecord($username, $partner, $myShift, $partnerShift, $date);

    $partnerName = $employees[$partner]['name'] ?? $partner;
    $myName = $employees[$username]['name'] ?? $username;

    $msgLines = [
        '🔄 ĐỔI CA',
        '',
        '📅 Ngày: ' . date('d/m/Y', strtotime($date)),
        '👤 ' . $myName . ' nhận ca "' . $result['a_shift'] . '"',
        '👤 ' . $partnerName . ' nhận ca "' . $result['b_shift'] . '"',
        '🕒 Đăng ký lúc: ' . getNow()->format('H:i - d/m/Y'),
    ];
    sendTelegram(implode("\n", $msgLines));

    logAudit('swap_create', $username, [
        'date' => $date,
        'partner' => $partner,
        'my_shift' => $result['a_shift'],
        'partner_shift' => $result['b_shift'],
    ], true);

    echo json_encode([
        'ok' => true,
        'date' => $date,
        'partner_name' => $partnerName,
        'my_shift' => $result['a_shift'],
        'partner_shift' => $result['b_shift'],
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(400);
    logAudit('swap_request', $_SESSION['username'] ?? 'unknown', ['input' => $input ?? null], false, $e->getMessage());
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
?>
