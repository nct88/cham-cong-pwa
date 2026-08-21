<?php
// CLI cron: nhắc chấm VÀO CA (~6 phút trước giờ vào ca, nếu chưa chấm & không nghỉ hôm đó)
// và nhắc chấm RA CA (~6 phút trước giờ tan ca, cho người đã VÀO mà chưa RA).
require_once __DIR__ . '/push_lib.php';

$now = getNow();
$date = $now->format('Y-m-d');
$nowSec = ((int) $now->format('H')) * 3600 + ((int) $now->format('i')) * 60 + (int) $now->format('s');
$WINDOW_BEFORE = 6 * 60; // nhắc khi còn <= 6 phút tới mốc giờ

$reportEmployees = getReportEmployees();
$subsAll = loadPushSubs();

$sentFile = getLogsDirectory() . '/push_sent.json';
$sent = safeReadJsonFile($sentFile, []);
if (!is_array($sent)) {
    $sent = [];
}

$pushed = 0;

$sendReminderTo = static function (string $u, string $key) use (&$sent, $subsAll, $now, &$pushed) {
    if (!empty($sent[$key])) {
        return; // đã nhắc rồi
    }
    $subs = $subsAll[$u] ?? [];
    if (empty($subs)) {
        return;
    }
    $any = false;
    foreach ($subs as $sub) {
        $r = sendWebPush($sub);
        if ($r['ok']) {
            $any = true;
        } elseif (in_array($r['code'] ?? 0, [404, 410], true)) {
            removePushSub($u, $sub['endpoint'] ?? ''); // subscription hết hạn
        }
    }
    if ($any) {
        $sent[$key] = $now->format('H:i:s');
        $pushed++;
    }
};

foreach ($reportEmployees as $u => $emp) {
    // --- Nhắc VÀO CA: chưa chấm vào ca nào hôm nay & không nghỉ ---
    if (getEffectiveCheckinShift($u, $date, 'in') === null && !isEmployeeOff($u, $date)) {
        $inTimes = getShiftDefinitions($u, 'in');
        $seenStart = [];
        foreach ($inTimes as $timeStr) {
            if (isset($seenStart[$timeStr])) {
                continue; // nhiều ca cùng 1 mốc giờ (vd Ca 1 và Full cùng 08:00) chỉ nhắc 1 lần
            }
            $seenStart[$timeStr] = true;

            [$h, $m, $s] = array_map('intval', explode(':', $timeStr));
            $startSec = $h * 3600 + $m * 60 + $s;
            $diff = $startSec - $nowSec;
            if ($diff < 0 || $diff > $WINDOW_BEFORE) {
                continue; // chưa tới cửa sổ nhắc, hoặc đã qua giờ
            }
            $sendReminderTo($u, $date . '|' . $u . '|in|' . $timeStr);
        }
    }

    // --- Nhắc RA CA: đã vào ca, chưa ra ca ---
    $inShift = getEffectiveCheckinShift($u, $date, 'in');
    if ($inShift === null || $inShift === '') {
        continue; // chưa vào ca
    }
    if (getEffectiveCheckinShift($u, $date, 'out') !== null) {
        continue; // đã chấm ra rồi
    }
    $outTimes = getShiftDefinitions($u, 'out');
    if (!isset($outTimes[$inShift])) {
        continue;
    }
    [$h, $m, $s] = array_map('intval', explode(':', $outTimes[$inShift]));
    $outSec = $h * 3600 + $m * 60 + $s;
    $diff = $outSec - $nowSec;
    if ($diff < 0 || $diff > $WINDOW_BEFORE) {
        continue; // chưa tới cửa sổ nhắc, hoặc đã qua giờ
    }
    $sendReminderTo($u, $date . '|' . $u . '|out|' . $inShift);
}

safeWriteJsonFile($sentFile, $sent);
echo "Đã nhắc $pushed người lúc " . $now->format('H:i') . "\n";
?>
