<?php
require_once __DIR__ . '/config.php';

$provided = (string) ($_GET['token'] ?? '');
if (!isValidSharedSecret(SHEETS_SYNC_TOKEN, $provided)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'Forbidden'], JSON_UNESCAPED_UNICODE);
    exit;
}

$month = (!empty($_GET['month']) && preg_match('/^\d{4}-\d{2}$/', $_GET['month']))
    ? $_GET['month']
    : getNow()->format('Y-m');
$send = !empty($_GET['send']);

$monthStart = DateTime::createFromFormat('Y-m-d', $month . '-01', getAppTimezone());
$monthEnd = (clone $monthStart)->modify('last day of this month');
$daysInMonth = (int) $monthEnd->format('d');
$todayStr = getNow()->format('Y-m-d');

[$y, $m] = explode('-', $month);

// ============ DỰNG DỮ LIỆU ============
$reportEmployees = getReportEmployees();
$groupMap = getEmployeeGroupMap();

$order = [];
foreach (getReportStructure() as $branch => $groups) {
    foreach ($groups as $groupName => $members) {
        foreach ($members as $u) {
            if (isset($reportEmployees[$u])) {
                $order[] = $u;
            }
        }
    }
}

$shiftCode = ['Ca 1' => 'C1', 'Ca 2' => 'C2', 'Gãy' => 'G', 'Full' => 'F'];

$rows = [];
foreach ($order as $i => $u) {
    $rows[$u] = [
        'stt' => $i + 1,
        'name' => $reportEmployees[$u]['name'],
        'dept' => $groupMap[$u]['group'] ?? ($reportEmployees[$u]['report_role'] ?? ''),
        'cells' => [],
        'work' => 0,
        'off' => 0,
    ];
}

for ($d = 1; $d <= $daysInMonth; $d++) {
    $date = sprintf('%s-%02d', $month, $d);
    if ($date > $todayStr) {
        break;
    }
    $snap = getDailyAttendanceSnapshot($date);
    foreach ($order as $u) {
        if ($date < getEmployeeStartDate($u)) {
            continue;
        }
        $es = $snap['employees'][$u] ?? null;
        if (!$es) {
            continue;
        }
        $status = $es['status'] ?? 'no_checkin';
        if ($status === 'worked') {
            $code = $shiftCode[$es['shift'] ?? ''] ?? 'G';
            $late = is_array($es['timing_info'] ?? null) && ($es['timing_info']['status'] ?? '') === 'late' && !empty($es['timing_info']['reportable']);
            if ($late) {
                $code .= '*';
            }
            $rows[$u]['cells'][$d] = ['code' => $code, 'type' => 'work'];
            $rows[$u]['work']++;
        } elseif ($status === 'off' || $status === 'off_inferred') {
            $rows[$u]['cells'][$d] = ['code' => 'OFF', 'type' => $status === 'off' ? 'off' : 'offi'];
            $rows[$u]['off']++;
        } else {
            $rows[$u]['cells'][$d] = ['code' => 'KCC', 'type' => 'kcc'];
        }
    }
}

// ============ HÌNH HỌC ============
$padX = 12; $padY = 12;
$wTT = 34; $wName = 158; $wDept = 92; $wDay = 34; $wTong = 66; $wOff = 60;
$leftBlock = $wTT + $wName + $wDept;
$gridW = $daysInMonth * $wDay;
$tableW = $leftBlock + $gridW + $wTong + $wOff;
$imgW = $tableW + $padX * 2;

$titleH = 38;
$headerH = 46;
$rowH = 30;
$nRows = count($order);
$tableTop = $padY + $titleH;
$bodyTop = $tableTop + $headerH;
$imgH = $bodyTop + $nRows * $rowH + $padY;

$im = imagecreatetruecolor($imgW, $imgH);
$C = [
    'white'   => imagecolorallocate($im, 255, 255, 255),
    'black'   => imagecolorallocate($im, 0, 0, 0),
    'grid'    => imagecolorallocate($im, 170, 170, 170),
    'hgreen'  => imagecolorallocate($im, 56, 118, 29),
    'hwhite'  => imagecolorallocate($im, 255, 255, 255),
    'sun'     => imagecolorallocate($im, 255, 235, 60),
    'workbg'  => imagecolorallocate($im, 217, 234, 211),
    'worktx'  => imagecolorallocate($im, 30, 90, 30),
    'offbg'   => imagecolorallocate($im, 30, 30, 30),
    'offtx'   => imagecolorallocate($im, 255, 255, 255),
    'offibg'  => imagecolorallocate($im, 252, 229, 205),
    'offitx'  => imagecolorallocate($im, 150, 80, 0),
    'kccbg'   => imagecolorallocate($im, 244, 204, 204),
    'kcctx'   => imagecolorallocate($im, 160, 0, 0),
    'late'    => imagecolorallocate($im, 200, 0, 0),
    'namebg'  => imagecolorallocate($im, 247, 247, 247),
];
imagefilledrectangle($im, 0, 0, $imgW, $imgH, $C['white']);

$font = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
$fontB = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';

$centerText = function ($size, $x, $w, $yTop, $h, $text, $color, $bold = false) use ($im, $font, $fontB) {
    $f = $bold ? $fontB : $font;
    $bb = imagettfbbox($size, 0, $f, $text);
    $tw = abs($bb[4] - $bb[0]);
    $th = abs($bb[5] - $bb[1]);
    $tx = $x + (int) (($w - $tw) / 2);
    $ty = $yTop + (int) (($h - $th) / 2) + $th;
    imagettftext($im, $size, 0, $tx, $ty, $color, $f, $text);
};
$leftText = function ($size, $x, $yTop, $h, $text, $color, $bold = false) use ($im, $font, $fontB) {
    $f = $bold ? $fontB : $font;
    $bb = imagettfbbox($size, 0, $f, $text);
    $th = abs($bb[5] - $bb[1]);
    $ty = $yTop + (int) (($h - $th) / 2) + $th;
    imagettftext($im, $size, 0, $x, $ty, $color, $f, $text);
};

// Tiêu đề
$centerText(15, $padX, $tableW, $padY, $titleH, 'BẢNG CHẤM CÔNG THÁNG ' . $m . '/' . $y, $C['black'], true);

// ===== HEADER =====
$x = $padX;
$drawCellBg = function ($x, $yTop, $w, $h, $bg) use ($im, $C) {
    imagefilledrectangle($im, $x, $yTop, $x + $w, $yTop + $h, $bg);
    imagerectangle($im, $x, $yTop, $x + $w, $yTop + $h, $C['grid']);
};

$drawCellBg($x, $tableTop, $wTT, $headerH, $C['hgreen']);
$centerText(9, $x, $wTT, $tableTop, $headerH, 'TT', $C['hwhite'], true); $x += $wTT;
$drawCellBg($x, $tableTop, $wName, $headerH, $C['hgreen']);
$centerText(9, $x, $wName, $tableTop, $headerH, 'Họ và tên', $C['hwhite'], true); $x += $wName;
$drawCellBg($x, $tableTop, $wDept, $headerH, $C['hgreen']);
$centerText(9, $x, $wDept, $tableTop, $headerH, 'Bộ phận', $C['hwhite'], true); $x += $wDept;

$weekdayMap = [1 => 'T2', 2 => 'T3', 3 => 'T4', 4 => 'T5', 5 => 'T6', 6 => 'T7', 7 => 'CN'];
$dayX = [];
for ($d = 1; $d <= $daysInMonth; $d++) {
    $dObj = DateTime::createFromFormat('Y-m-d', sprintf('%s-%02d', $month, $d), getAppTimezone());
    $wd = (int) $dObj->format('N');
    $isSun = ($wd === 7);
    $bg = $isSun ? $C['sun'] : $C['hgreen'];
    $tx = $isSun ? $C['black'] : $C['hwhite'];
    $half = (int) ($headerH / 2);
    imagefilledrectangle($im, $x, $tableTop, $x + $wDay, $tableTop + $headerH, $bg);
    imagerectangle($im, $x, $tableTop, $x + $wDay, $tableTop + $headerH, $C['grid']);
    $centerText(9, $x, $wDay, $tableTop, $half, sprintf('%02d', $d), $tx, true);
    $centerText(7, $x, $wDay, $tableTop + $half, $headerH - $half, $weekdayMap[$wd], $tx);
    $dayX[$d] = $x;
    $x += $wDay;
}
$drawCellBg($x, $tableTop, $wTong, $headerH, $C['hgreen']);
$centerText(8, $x, $wTong, $tableTop, $headerH, 'Tổng công', $C['hwhite'], true); $x += $wTong;
$drawCellBg($x, $tableTop, $wOff, $headerH, $C['hgreen']);
$centerText(8, $x, $wOff, $tableTop, $headerH, 'Số OFF', $C['hwhite'], true);

// ===== BODY =====
$rowIdx = 0;
foreach ($order as $u) {
    $r = $rows[$u];
    $yTop = $bodyTop + $rowIdx * $rowH;
    $x = $padX;
    // TT
    $drawCellBg($x, $yTop, $wTT, $rowH, $C['white']);
    $centerText(9, $x, $wTT, $yTop, $rowH, (string) $r['stt'], $C['black']); $x += $wTT;
    // Tên
    $drawCellBg($x, $yTop, $wName, $rowH, $C['namebg']);
    $leftText(9, $x + 6, $yTop, $rowH, $r['name'], $C['black'], true); $x += $wName;
    // Bộ phận
    $drawCellBg($x, $yTop, $wDept, $rowH, $C['namebg']);
    $leftText(8, $x + 5, $yTop, $rowH, $r['dept'], $C['black']); $x += $wDept;
    // Ngày
    for ($d = 1; $d <= $daysInMonth; $d++) {
        $cx = $dayX[$d];
        $cell = $r['cells'][$d] ?? null;
        $bg = $C['white']; $tx = $C['black']; $code = '';
        if ($cell) {
            $code = $cell['code'];
            if ($cell['type'] === 'work') { $bg = $C['workbg']; $tx = $C['worktx']; }
            elseif ($cell['type'] === 'off') { $bg = $C['offbg']; $tx = $C['offtx']; }
            elseif ($cell['type'] === 'offi') { $bg = $C['offibg']; $tx = $C['offitx']; }
            elseif ($cell['type'] === 'kcc') { $bg = $C['kccbg']; $tx = $C['kcctx']; }
        }
        imagefilledrectangle($im, $cx, $yTop, $cx + $wDay, $yTop + $rowH, $bg);
        imagerectangle($im, $cx, $yTop, $cx + $wDay, $yTop + $rowH, $C['grid']);
        if ($code !== '') {
            $centerText(8, $cx, $wDay, $yTop, $rowH, $code, $tx, $cell['type'] === 'work');
        }
    }
    // Tổng
    $xT = $padX + $leftBlock + $gridW;
    $drawCellBg($xT, $yTop, $wTong, $rowH, $C['white']);
    $centerText(9, $xT, $wTong, $yTop, $rowH, (string) $r['work'], $C['black'], true);
    $drawCellBg($xT + $wTong, $yTop, $wOff, $rowH, $C['white']);
    $centerText(9, $xT + $wTong, $wOff, $yTop, $rowH, (string) $r['off'], $C['black'], true);
    $rowIdx++;
}

// ============ XUẤT / GỬI ============
if ($send) {
    $tmp = tempnam(sys_get_temp_dir(), 'cc') . '.png';
    imagepng($im, $tmp);
    imagedestroy($im);

    $caption = '📊 BẢNG CHẤM CÔNG THÁNG ' . $m . '/' . $y;
    $ok = false; $desc = '';
    if (function_exists('curl_init')) {
        $ch = curl_init('https://api.telegram.org/bot' . TELEGRAM_BOT_TOKEN . '/sendPhoto');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_POSTFIELDS => [
                'chat_id' => TELEGRAM_CHAT_ID,
                'caption' => $caption,
                'photo' => new CURLFile($tmp, 'image/png', 'chamcong_' . $month . '.png'),
            ],
        ]);
        $resp = curl_exec($ch);
        $desc = curl_error($ch);
        curl_close($ch);
        $r = json_decode((string) $resp, true);
        $ok = is_array($r) && !empty($r['ok']);
        if (!$ok && is_array($r)) { $desc = $r['description'] ?? $desc; }
    } else {
        $desc = 'Server không có cURL — không gửi được sendPhoto.';
    }
    @unlink($tmp);

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => $ok, 'sent' => $ok, 'error' => $ok ? '' : $desc, 'month' => $month], JSON_UNESCAPED_UNICODE);
    exit;
}

header('Content-Type: image/png');
imagepng($im);
imagedestroy($im);
?>
