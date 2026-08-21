<?php
require_once 'config.php';

header('Content-Type: application/json; charset=utf-8');

try {
    if (!isset($_SESSION['username'])) {
        throw new Exception('Chưa đăng nhập');
    }

    $username = $_SESSION['username'];
    $isAdmin = !empty($_SESSION['is_admin']);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $today = getNow()->format('Y-m-d');

    $reasonOptions = ['Nghỉ bệnh', 'Việc cá nhân'];

    if ($method === 'GET') {
        $records = getOffRecords();
        $myDates = [];
        foreach ($records as $date => $entry) {
            if (array_key_exists($username, offEntryToMap($entry))) {
                $myDates[] = ['date' => $date, 'reason' => getOffReason($username, $date)];
            }
        }
        usort($myDates, static function ($a, $b) {
            return strcmp($a['date'], $b['date']);
        });
        echo json_encode([
            'ok' => true,
            'today' => $today,
            'off_dates' => $myDates,
            'reason_options' => $reasonOptions,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($method !== 'POST') {
        throw new Exception('Method not allowed');
    }

    $input = parseJsonInput();
    $off = !empty($input['off']);
    $reason = sanitizeText($input['reason'] ?? '');
    $empName = $_SESSION['name'] ?? $username;
    $empRole = $_SESSION['role'] ?? '';

    // Hỗ trợ đăng ký nhiều ngày cùng lúc (dates: []) và tương thích ngược với 1 ngày (date: '')
    $rawDates = [];
    if (isset($input['dates']) && is_array($input['dates'])) {
        $rawDates = $input['dates'];
    } elseif (isset($input['date'])) {
        $rawDates = [$input['date']];
    }

    $dates = [];
    foreach ($rawDates as $d) {
        $d = sanitizeText($d);
        if ($d !== '' && !in_array($d, $dates, true)) {
            $dates[] = $d;
        }
    }

    if (empty($dates)) {
        throw new Exception('Vui lòng chọn ít nhất 1 ngày');
    }

    foreach ($dates as $d) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
            throw new Exception('Ngày không hợp lệ: ' . $d);
        }
        if (!$isAdmin && $d < $today) {
            throw new Exception('Chỉ được đăng ký nghỉ từ hôm nay trở đi (' . date('d/m/Y', strtotime($d)) . ')');
        }
    }

    if ($off) {
        // Đăng ký nghỉ nhiều ngày
        if ($reason !== '' && !in_array($reason, $reasonOptions, true)) {
            throw new Exception('Lý do nghỉ không hợp lệ');
        }

        // Gộp ngày đã nghỉ sẵn có + các ngày đang đăng ký để tính đúng số ngày nghỉ/tháng và chuỗi ngày liên tiếp
        // (đọc 1 lần trước khi ghi để tránh dữ liệu lệch giữa các lượt ghi liên tiếp)
        $existingRecords = getOffRecords();
        $existingDatesForUser = [];
        foreach ($existingRecords as $d => $entry) {
            if (array_key_exists($username, offEntryToMap($entry))) {
                $existingDatesForUser[$d] = true;
            }
        }
        $allDatesForUser = $existingDatesForUser;
        foreach ($dates as $d) {
            $allDatesForUser[$d] = true;
        }
        $allDatesSorted = array_keys($allDatesForUser);
        sort($allDatesSorted);

        // 1) Mỗi tháng nhân viên được OFF miễn phí tối đa 4 ngày; từ ngày thứ 5 trở đi trong
        //    cùng tháng (Y-m) bắt buộc phải nêu lý do (vẫn cho đăng ký, chỉ chặn nếu thiếu lý do).
        $monthCounts = [];
        foreach ($allDatesSorted as $d) {
            $ym = substr($d, 0, 7);
            $monthCounts[$ym] = ($monthCounts[$ym] ?? 0) + 1;
        }

        // 2) OFF liên tiếp từ 2 ngày liền kề trở lên (gồm cả ngày đã đăng ký sẵn) cũng bắt buộc lý do
        $consecutiveDates = [];
        $countDates = count($allDatesSorted);
        for ($i = 0; $i < $countDates; $i++) {
            $cur = $allDatesSorted[$i];
            $prevAdjacent = $i > 0 && (strtotime($cur) - strtotime($allDatesSorted[$i - 1])) === 86400;
            $nextAdjacent = $i < $countDates - 1 && (strtotime($allDatesSorted[$i + 1]) - strtotime($cur)) === 86400;
            if ($prevAdjacent || $nextAdjacent) {
                $consecutiveDates[$cur] = true;
            }
        }

        if ($reason === '') {
            foreach ($dates as $d) {
                $ym = substr($d, 0, 7);
                if (($monthCounts[$ym] ?? 0) >= 5) {
                    throw new Exception('Bạn OFF từ ngày thứ 5 trở lên trong tháng ' . $ym . ' — vui lòng chọn lý do (Nghỉ bệnh / Việc cá nhân).');
                }
                if (!empty($consecutiveDates[$d])) {
                    throw new Exception('Bạn đăng ký OFF liên tiếp — vui lòng chọn lý do (Nghỉ bệnh / Việc cá nhân).');
                }
            }
        }

        foreach ($dates as $d) {
            setEmployeeOff($username, $d, true, $reason);
        }

        $sortedDates = $dates;
        sort($sortedDates);
        $msgLines = [
            '🟡 ĐĂNG KÝ NGHỈ (OFF)',
            '',
            '👤 Nhân viên: ' . $empName . ($empRole !== '' ? ' (' . $empRole . ')' : ''),
            '📅 Các ngày nghỉ (' . count($sortedDates) . ' ngày):',
        ];
        foreach ($sortedDates as $d) {
            $msgLines[] = '  • ' . date('d/m/Y', strtotime($d));
        }
        $msgLines[] = '📝 Lý do: ' . ($reason !== '' ? $reason : 'Không ghi');
        $msgLines[] = '🕒 Đăng ký lúc: ' . getNow()->format('H:i - d/m/Y');
        sendTelegram(implode("\n", $msgLines));

        logAudit('off_register', $username, ['dates' => $sortedDates, 'reason' => $reason], true);
    } else {
        // Hủy nghỉ: chỉ 1 ngày/lượt, bắt buộc nêu lý do hủy
        if (count($dates) !== 1) {
            throw new Exception('Chỉ được hủy 1 ngày mỗi lượt');
        }
        $date = $dates[0];
        $cancelReason = sanitizeText($input['cancel_reason'] ?? '');
        if ($cancelReason === '') {
            throw new Exception('Vui lòng nêu lý do hủy ngày nghỉ');
        }

        setEmployeeOff($username, $date, false, '');

        $displayDate = date('d/m/Y', strtotime($date));
        $msgLines = [
            '↩️ HỦY ĐĂNG KÝ NGHỈ',
            '',
            '👤 Nhân viên: ' . $empName,
            '📅 Ngày: ' . $displayDate,
            '📝 Lý do hủy: ' . $cancelReason,
            '🕒 Lúc: ' . getNow()->format('H:i - d/m/Y'),
        ];
        sendTelegram(implode("\n", $msgLines));

        logAudit('off_cancel', $username, ['date' => $date, 'cancel_reason' => $cancelReason], true);
    }

    echo json_encode([
        'ok' => true,
        'dates' => $dates,
        'off' => $off,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(400);
    logAudit('off_request', $_SESSION['username'] ?? 'unknown', ['input' => $input ?? null], false, $e->getMessage());
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
?>
