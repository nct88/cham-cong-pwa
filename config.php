<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    $isHttps = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

date_default_timezone_set('Asia/Ho_Chi_Minh');

if (is_readable(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
}

function envString(string $key, string $default = ''): string {
    $value = getenv($key);
    return ($value === false || $value === '') ? $default : $value;
}

// ============================================
// CẤU HÌNH TELEGRAM
// ============================================
define('TELEGRAM_BOT_TOKEN', envString('TELEGRAM_BOT_TOKEN'));
define('TELEGRAM_CHAT_ID', envString('TELEGRAM_CHAT_ID'));
define('TELEGRAM_MESSAGE_SOFT_LIMIT', 3500);

// ============================================
// TỌA ĐỘ CỬA HÀNG MẶC ĐỊNH (giá trị mẫu; production đặt qua env hoặc config.local.php)
// ============================================
if (!defined('STORE_LATITUDE')) {
    define('STORE_LATITUDE', (float) envString('STORE_LATITUDE', '10.762622'));
}
if (!defined('STORE_LONGITUDE')) {
    define('STORE_LONGITUDE', (float) envString('STORE_LONGITUDE', '106.660172'));
}
if (!defined('STORE_RADIUS_METERS')) {
    define('STORE_RADIUS_METERS', (float) envString('STORE_RADIUS_METERS', '100'));
}
if (!defined('STORE_NAME')) {
    define('STORE_NAME', envString('STORE_NAME', 'Chi nhánh mẫu'));
}
define('GPS_MAX_ACCURACY_METERS', 200);
define('LATE_GRACE_PERIOD_MINUTES', 5);
define('LATE_GRACE_PERIOD_SECONDS', LATE_GRACE_PERIOD_MINUTES * 60);
define('LATE_REPORT_THRESHOLD_SECONDS', 360); // Từ phút thứ 6 trở đi (vd 8:06) tính là đi trễ
define('EARLY_LEAVE_REPORT_THRESHOLD_SECONDS', 330); // Về sớm từ 5 phút 30 giây trở lên ghi vào báo cáo

// ============================================
// NGÀY BẮT ĐẦU TÍNH CÔNG
// ============================================
if (!defined('START_DATE')) {
    define('START_DATE', envString('START_DATE', '2025-12-16'));
}

// ============================================
// TOKEN ĐỒNG BỘ GOOGLE SHEET (dùng cho export_json.php)
// ============================================
define('SHEETS_SYNC_TOKEN', envString('SHEETS_SYNC_TOKEN'));
define('VAPID_FILE', envString('VAPID_FILE', '/var/www/.vapid_dung.json'));
define('VAPID_SUBJECT', envString('VAPID_SUBJECT', 'mailto:admin@example.com'));
define('EMPLOYEE_CREDENTIALS_FILE', envString('EMPLOYEE_CREDENTIALS_FILE', '/var/lib/dung.pro/employee_credentials.json'));

function getVapidConfig(): array {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = is_readable(VAPID_FILE) ? (json_decode((string) file_get_contents(VAPID_FILE), true) ?: []) : [];
    return $cache;
}

function getPushSubsFilePath(): string {
    return getLogsDirectory() . '/push_subs.json';
}

// ============================================
// HÀM DÙNG CHUNG
// ============================================
function getAppTimezone(): DateTimeZone {
    static $timezone = null;
    if ($timezone === null) {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
    }
    return $timezone;
}

function getNow(): DateTime {
    return new DateTime('now', getAppTimezone());
}

function ensureDirectory(string $path): void {
    if (!is_dir($path)) {
        mkdir($path, 0755, true);
    }
}

function getLogsDirectory(): string {
    return getenv('DUNG_LOGS_DIR') ?: (__DIR__ . '/logs');
}

function getLogFilePath(string $date): string {
    return getLogsDirectory() . '/' . $date . '.json';
}

function getDeviceFilePath(): string {
    return getenv('DUNG_DEVICES_FILE') ?: (__DIR__ . '/devices.json');
}

function getEmployeeCredentialHashes(): array {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $cache = [];
    if (!is_readable(EMPLOYEE_CREDENTIALS_FILE)) {
        return $cache;
    }

    $decoded = json_decode((string) file_get_contents(EMPLOYEE_CREDENTIALS_FILE), true);
    if (!is_array($decoded)) {
        return $cache;
    }

    foreach ($decoded as $username => $hash) {
        if (is_string($username) && is_string($hash) && $username !== '' && $hash !== '') {
            $cache[$username] = $hash;
        }
    }
    return $cache;
}

function verifyEmployeePassword(string $username, string $password): bool {
    $hashes = getEmployeeCredentialHashes();
    $hash = $hashes[$username] ?? '';
    return $hash !== '' && password_verify($password, $hash);
}

function isValidSharedSecret(string $expected, string $provided): bool {
    return $expected !== '' && hash_equals($expected, $provided);
}

function loadEmployeeDirectory(): array {
    $candidates = [];
    $localPhp = __DIR__ . '/employees.local.php';
    if (is_readable($localPhp)) {
        $candidates[] = $localPhp;
    }

    $envFile = envString('EMPLOYEES_FILE');
    if ($envFile !== '') {
        $candidates[] = $envFile;
    }

    $allowExample = envString('DUNG_ALLOW_EXAMPLE_ROSTER') === '1';
    $example = __DIR__ . '/employees.example.php';
    if ($allowExample && is_readable($example)) {
        $candidates[] = $example;
    }

    foreach ($candidates as $path) {
        if (!is_readable($path)) {
            continue;
        }

        $loaded = null;
        if (str_ends_with(strtolower($path), '.json')) {
            $decoded = json_decode((string) file_get_contents($path), true);
            $loaded = is_array($decoded) ? $decoded : null;
        } else {
            $loaded = require $path;
        }

        if (!is_array($loaded) || $loaded === []) {
            continue;
        }

        if (isset($loaded['employees']) && is_array($loaded['employees'])) {
            $structure = $loaded['report_structure'] ?? null;
            return [
                'employees' => $loaded['employees'],
                'report_structure' => is_array($structure) ? $structure : null,
            ];
        }

        $first = reset($loaded);
        if (is_array($first) && (isset($first['name']) || isset($first['role']) || array_key_exists('password', $first))) {
            return [
                'employees' => $loaded,
                'report_structure' => null,
            ];
        }
    }

    return [
        'employees' => [],
        'report_structure' => null,
    ];
}

function getEmployeeDirectory(): array {
    static $directory = null;
    if ($directory === null) {
        $directory = loadEmployeeDirectory();
    }
    return $directory;
}

function safeReadJsonFile(string $filePath, $default = []) {
    if (!file_exists($filePath)) {
        return $default;
    }

    $content = @file_get_contents($filePath);
    if ($content === false || trim($content) === '') {
        return $default;
    }

    $decoded = json_decode($content, true);
    return json_last_error() === JSON_ERROR_NONE ? $decoded : $default;
}

function safeWriteJsonFile(string $filePath, $data): bool {
    $directory = dirname($filePath);
    ensureDirectory($directory);

    $payload = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($payload === false) {
        return false;
    }

    return file_put_contents($filePath, $payload, LOCK_EX) !== false;
}

function appendLogEntry(string $filePath, array $logEntry): array {
    $directory = dirname($filePath);
    ensureDirectory($directory);

    $handle = fopen($filePath, file_exists($filePath) ? 'c+' : 'w+');
    if ($handle === false) {
        throw new RuntimeException('Không thể mở file log để ghi dữ liệu.');
    }

    try {
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Không thể khóa file log.');
        }

        $rawContent = stream_get_contents($handle);
        $logs = $rawContent ? json_decode($rawContent, true) : [];
        if (!is_array($logs)) {
            $logs = [];
        }

        if (!empty($logEntry['effective'])) {
            $entryUsername = $logEntry['username'] ?? '';
            $entryType = $logEntry['type'] ?? '';
            foreach ($logs as &$existingLog) {
                if (
                    ($existingLog['username'] ?? '') === $entryUsername
                    && ($existingLog['type'] ?? '') === $entryType
                ) {
                    $existingLog['effective'] = false;
                }
            }
            unset($existingLog);
        }

        $logs[] = $logEntry;
        normalizeLogs($logs);

        $payload = json_encode($logs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            throw new RuntimeException('Không thể mã hóa dữ liệu log.');
        }

        rewind($handle);
        ftruncate($handle, 0);
        fwrite($handle, $payload);
        fflush($handle);
        flock($handle, LOCK_UN);

        return $logs;
    } finally {
        fclose($handle);
    }
}

// ============================================
// AUDIT LOG (tra cứu lịch sử khi nhân viên phản hồi)
// ============================================
function getAuditLogFilePath(): string {
    return getLogsDirectory() . '/audit-' . getNow()->format('Y-m') . '.log';
}

// Ghi 1 dòng JSON (JSONL) mô tả hành động của nhân viên/hệ thống — không throw để tránh làm hỏng luồng chính nếu ghi log lỗi
function logAudit(string $action, string $username, array $context = [], bool $success = true, ?string $error = null): void {
    $entry = [
        'ts' => getNow()->format('Y-m-d H:i:s'),
        'action' => $action,
        'username' => $username,
        'success' => $success,
    ];
    if ($error !== null) {
        $entry['error'] = $error;
    }
    if (!empty($context)) {
        $entry['context'] = $context;
    }

    $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($line === false) {
        return;
    }

    $filePath = getAuditLogFilePath();
    ensureDirectory(dirname($filePath));
    $handle = @fopen($filePath, 'a');
    if ($handle === false) {
        return;
    }
    try {
        if (flock($handle, LOCK_EX)) {
            fwrite($handle, $line . "\n");
            flock($handle, LOCK_UN);
        }
    } finally {
        fclose($handle);
    }
}

// Đọc log audit trong khoảng tháng [fromYm, toYm] (định dạng Y-m), lọc theo username nếu có
function readAuditLog(string $fromYm, string $toYm, string $usernameFilter = ''): array {
    $entries = [];
    $from = DateTime::createFromFormat('Y-m-d', $fromYm . '-01', getAppTimezone());
    $to = DateTime::createFromFormat('Y-m-d', $toYm . '-01', getAppTimezone());
    if (!$from || !$to) {
        return $entries;
    }
    $cursor = clone $from;
    while ($cursor <= $to) {
        $filePath = getLogsDirectory() . '/audit-' . $cursor->format('Y-m') . '.log';
        if (file_exists($filePath)) {
            $lines = @file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach ($lines as $line) {
                $decoded = json_decode($line, true);
                if (!is_array($decoded)) {
                    continue;
                }
                if ($usernameFilter !== '' && ($decoded['username'] ?? '') !== $usernameFilter) {
                    continue;
                }
                $entries[] = $decoded;
            }
        }
        $cursor->modify('+1 month');
    }
    return $entries;
}

function parseJsonInput(): array {
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function sanitizeText($value): string {
    return trim((string) $value);
}

function normalizeDateTimeString(?string $datetime, ?string $time = null): string {
    $datetime = sanitizeText($datetime);
    if ($datetime !== '') {
        return $datetime;
    }

    $time = sanitizeText($time);
    if ($time !== '') {
        return getNow()->format('Y-m-d') . ' ' . $time;
    }

    return getNow()->format('Y-m-d H:i:s');
}

function compareLogEntries(array $a, array $b): int {
    $aDateTime = normalizeDateTimeString($a['datetime'] ?? null, $a['time'] ?? null);
    $bDateTime = normalizeDateTimeString($b['datetime'] ?? null, $b['time'] ?? null);
    $compare = strcmp($aDateTime, $bDateTime);
    if ($compare !== 0) {
        return $compare;
    }

    return (int) ($a['attempt'] ?? 1) <=> (int) ($b['attempt'] ?? 1);
}

function normalizeLogs(array &$logs): void {
    foreach ($logs as &$log) {
        $log['attempt'] = (int) ($log['attempt'] ?? 1);
        $log['is_recheck'] = !empty($log['is_recheck']) || $log['attempt'] > 1;
        if (!array_key_exists('effective', $log)) {
            $log['effective'] = true;
        }
        if (empty($log['datetime']) && !empty($log['time'])) {
            $log['datetime'] = getNow()->format('Y-m-d') . ' ' . $log['time'];
        }
    }
    unset($log);

    usort($logs, 'compareLogEntries');
}

function splitTelegramMessage(string $message, int $limit = TELEGRAM_MESSAGE_SOFT_LIMIT): array {
    $message = trim($message);
    if ($message === '') {
        return [];
    }

    if (mb_strlen($message) <= $limit) {
        return [$message];
    }

    $lines = preg_split('/\R/u', $message) ?: [$message];
    $chunks = [];
    $buffer = '';

    foreach ($lines as $line) {
        $candidate = $buffer === '' ? $line : $buffer . "\n" . $line;
        if (mb_strlen($candidate) <= $limit) {
            $buffer = $candidate;
            continue;
        }

        if ($buffer !== '') {
            $chunks[] = $buffer;
            $buffer = '';
        }

        while (mb_strlen($line) > $limit) {
            $chunks[] = mb_substr($line, 0, $limit);
            $line = mb_substr($line, $limit);
        }

        $buffer = $line;
    }

    if ($buffer !== '') {
        $chunks[] = $buffer;
    }

    return $chunks;
}

// ============================================
// TÍNH KHOẢNG CÁCH GPS
// ============================================
function calculateDistance($lat1, $lon1, $lat2, $lon2): float {
    $R = 6371000;
    $phi1 = $lat1 * M_PI / 180;
    $phi2 = $lat2 * M_PI / 180;
    $deltaPhi = ($lat2 - $lat1) * M_PI / 180;
    $deltaLambda = ($lon2 - $lon1) * M_PI / 180;
    $a = sin($deltaPhi / 2) * sin($deltaPhi / 2) +
         cos($phi1) * cos($phi2) *
         sin($deltaLambda / 2) * sin($deltaLambda / 2);
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return $R * $c;
}

function getEmployeeLocationConfig($username = null): array {
    global $employees;

    $defaultLocation = [
        'name' => STORE_NAME,
        'latitude' => STORE_LATITUDE,
        'longitude' => STORE_LONGITUDE,
        'radius' => STORE_RADIUS_METERS,
    ];

    if (!$username || !isset($employees[$username])) {
        return $defaultLocation;
    }

    $employeeLocation = $employees[$username]['location'] ?? null;
    if (!is_array($employeeLocation)) {
        return $defaultLocation;
    }

    return [
        'name' => $employeeLocation['name'] ?? $defaultLocation['name'],
        'latitude' => isset($employeeLocation['latitude']) ? (float) $employeeLocation['latitude'] : $defaultLocation['latitude'],
        'longitude' => isset($employeeLocation['longitude']) ? (float) $employeeLocation['longitude'] : $defaultLocation['longitude'],
        'radius' => isset($employeeLocation['radius']) ? (float) $employeeLocation['radius'] : $defaultLocation['radius'],
    ];
}

function checkLocation($latitude, $longitude, $username = null): bool {
    $location = getEmployeeLocationConfig($username);
    return calculateDistance($location['latitude'], $location['longitude'], $latitude, $longitude) <= $location['radius'];
}

function validateCheckinLocation(string $username, ?float $latitude, ?float $longitude, ?float $accuracy = null): array {
    $location = getEmployeeLocationConfig($username);

    if ($latitude === null || $longitude === null) {
        return [
            'ok' => false,
            'error' => 'Thiếu dữ liệu GPS, vui lòng bật định vị rồi chấm công lại.',
            'distance' => null,
            'location' => $location,
        ];
    }

    if ($accuracy !== null && $accuracy > GPS_MAX_ACCURACY_METERS) {
        return [
            'ok' => false,
            'error' => 'GPS chưa đủ chính xác, vui lòng đứng yên và thử lại.',
            'distance' => null,
            'location' => $location,
        ];
    }

    $distance = round(calculateDistance($location['latitude'], $location['longitude'], $latitude, $longitude));
    if ($distance > $location['radius']) {
        return [
            'ok' => false,
            'error' => 'Bạn đang ngoài khu vực ' . $location['name'] . ' (' . $distance . 'm).',
            'distance' => $distance,
            'location' => $location,
        ];
    }

    return [
        'ok' => true,
        'error' => '',
        'distance' => $distance,
        'location' => $location,
    ];
}

// ============================================
// GỬI TELEGRAM
// ============================================
function sendTelegram(string $message): bool {
    if (getenv('DISABLE_TELEGRAM_SEND') === '1') {
        return true;
    }

    if (TELEGRAM_BOT_TOKEN === '' || TELEGRAM_CHAT_ID === '') {
        return false;
    }

    $chunks = splitTelegramMessage($message);
    if (empty($chunks)) {
        return true;
    }

    $url = 'https://api.telegram.org/bot' . TELEGRAM_BOT_TOKEN . '/sendMessage';
    foreach ($chunks as $chunk) {
        $data = [
            'chat_id' => TELEGRAM_CHAT_ID,
            'text' => $chunk,
            'parse_mode' => 'HTML',
        ];

        $options = [
            'http' => [
                'header' => "Content-type: application/x-www-form-urlencoded\r\n",
                'method' => 'POST',
                'content' => http_build_query($data),
                'timeout' => 10,
            ],
        ];

        $context = stream_context_create($options);
        @file_get_contents($url, false, $context);
    }

    return true;
}

// ============================================
// DANH SÁCH NHÂN VIÊN
// ============================================
// Roster thật nằm ngoài Git: employees.local.php hoặc EMPLOYEES_FILE.
// employees.example.php chỉ nạp khi DUNG_ALLOW_EXAMPLE_ROSTER=1 (demo local).
$employees = getEmployeeDirectory()['employees'];

function getReportStructure(): array {
    static $structure = null;
    if ($structure !== null) {
        return $structure;
    }

    $directory = getEmployeeDirectory();
    if (is_array($directory['report_structure'] ?? null) && $directory['report_structure'] !== []) {
        $structure = $directory['report_structure'];
        return $structure;
    }

    $structure = [];
    foreach ($directory['employees'] as $username => $employee) {
        if (!is_array($employee) || empty($employee['include_in_reports'])) {
            continue;
        }
        $branch = $employee['branch'] ?? 'Khác';
        $group = $employee['report_role'] ?? ($employee['role'] ?? 'Khác');
        $structure[$branch][$group][] = $username;
    }
    return $structure;
}


function getReportUsernames(): array {
    static $usernames = null;
    if ($usernames !== null) {
        return $usernames;
    }

    $usernames = [];
    foreach (getReportStructure() as $groups) {
        foreach ($groups as $members) {
            foreach ($members as $username) {
                $usernames[] = $username;
            }
        }
    }

    return $usernames;
}

function getReportEmployees(): array {
    global $employees;
    static $result = null;
    if ($result !== null) {
        return $result;
    }

    $result = [];
    foreach (getReportUsernames() as $username) {
        if (isset($employees[$username]) && ($employees[$username]['include_in_reports'] ?? false)) {
            $result[$username] = $employees[$username];
        }
    }

    return $result;
}

function getEmployeeGroupMap(): array {
    static $map = null;
    if ($map !== null) {
        return $map;
    }

    $map = [];
    foreach (getReportStructure() as $branch => $groups) {
        foreach ($groups as $groupName => $members) {
            foreach ($members as $username) {
                $map[$username] = [
                    'branch' => $branch,
                    'group' => $groupName,
                ];
            }
        }
    }

    return $map;
}

function getEmployeeStartDate(string $username): string {
    global $employees;
    $employeeStart = sanitizeText($employees[$username]['start_date'] ?? '');
    if ($employeeStart !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $employeeStart) && $employeeStart > START_DATE) {
        return $employeeStart;
    }
    return START_DATE;
}

// ============================================
// QUẢN LÝ NGÀY NGHỈ (OFF) CÓ CHỦ ĐÍCH
// ============================================
function getOffFilePath(): string {
    return getLogsDirectory() . '/off.json';
}

function getOffRecords(): array {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $records = safeReadJsonFile(getOffFilePath(), []);
    $cache = is_array($records) ? $records : [];
    return $cache;
}

// Một ngày trong off.json có thể ở 2 dạng (tương thích dữ liệu cũ):
//  - List cũ:  ["sales1", ...]
//  - Map mới:  {"sales1": "Nghỉ bệnh", ...}  (kèm lý do)
function offEntryToMap($entry): array {
    if (!is_array($entry)) {
        return [];
    }
    if (array_is_list($entry)) {
        $map = [];
        foreach ($entry as $name) {
            $map[(string) $name] = '';
        }
        return $map;
    }
    return $entry;
}

function isEmployeeOff(string $username, string $date): bool {
    $records = getOffRecords();
    $map = offEntryToMap($records[$date] ?? []);
    return array_key_exists($username, $map);
}

function getOffReason(string $username, string $date): string {
    $records = getOffRecords();
    $map = offEntryToMap($records[$date] ?? []);
    return sanitizeText($map[$username] ?? '');
}

function setEmployeeOff(string $username, string $date, bool $off, string $reason = ''): bool {
    $filePath = getOffFilePath();
    $handle = fopen($filePath, file_exists($filePath) ? 'c+' : 'w+');
    if ($handle === false) {
        throw new RuntimeException('Không thể mở file ngày nghỉ để ghi dữ liệu.');
    }

    try {
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Không thể khóa file ngày nghỉ.');
        }

        $rawContent = stream_get_contents($handle);
        $records = $rawContent ? json_decode($rawContent, true) : [];
        if (!is_array($records)) {
            $records = [];
        }

        $map = offEntryToMap($records[$date] ?? []);
        unset($map[$username]);

        if ($off) {
            $map[$username] = sanitizeText($reason);
        }

        if (empty($map)) {
            unset($records[$date]);
        } else {
            $records[$date] = $map;
        }

        $payload = json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            throw new RuntimeException('Không thể mã hóa dữ liệu ngày nghỉ.');
        }

        rewind($handle);
        ftruncate($handle, 0);
        fwrite($handle, $payload);
        fflush($handle);
        flock($handle, LOCK_UN);

        return true;
    } finally {
        fclose($handle);
    }
}

// ============================================
// XIN VÀO MUỘN (trễ có phép)
// ============================================
function getLateExcuseFilePath(): string {
    return getLogsDirectory() . '/late_excuse.json';
}

function getLateExcuseRecords(): array {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $records = safeReadJsonFile(getLateExcuseFilePath(), []);
    $cache = is_array($records) ? $records : [];
    return $cache;
}

function isLateExcused(string $username, string $date): bool {
    $map = offEntryToMap(getLateExcuseRecords()[$date] ?? []);
    return array_key_exists($username, $map);
}

function getLateExcuseReason(string $username, string $date): string {
    $map = offEntryToMap(getLateExcuseRecords()[$date] ?? []);
    return sanitizeText($map[$username] ?? '');
}

function setLateExcuse(string $username, string $date, bool $on, string $reason = ''): bool {
    $filePath = getLateExcuseFilePath();
    $handle = fopen($filePath, file_exists($filePath) ? 'c+' : 'w+');
    if ($handle === false) {
        throw new RuntimeException('Không thể mở file xin vào muộn.');
    }
    try {
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Không thể khóa file xin vào muộn.');
        }
        $rawContent = stream_get_contents($handle);
        $records = $rawContent ? json_decode($rawContent, true) : [];
        if (!is_array($records)) {
            $records = [];
        }
        $map = offEntryToMap($records[$date] ?? []);
        unset($map[$username]);
        if ($on) {
            $map[$username] = sanitizeText($reason);
        }
        if (empty($map)) {
            unset($records[$date]);
        } else {
            $records[$date] = $map;
        }
        $payload = json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        rewind($handle);
        ftruncate($handle, 0);
        fwrite($handle, $payload !== false ? $payload : '[]');
        fflush($handle);
        flock($handle, LOCK_UN);
        return true;
    } finally {
        fclose($handle);
    }
}

// ============================================
// ĐỔI CA (shift swap) — một chiều, "đã chấm = không ghi đè ngược"
// ============================================
function getSwapFilePath(): string {
    return getLogsDirectory() . '/swaps.json';
}

function getSwapRecords(): array {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $records = safeReadJsonFile(getSwapFilePath(), []);
    $cache = is_array($records) ? $records : [];
    return $cache;
}

function getSwapForUser(string $username, string $date): ?array {
    $records = getSwapRecords();
    $list = $records[$date] ?? [];
    if (!is_array($list)) {
        return null;
    }
    foreach ($list as $swap) {
        if (($swap['a'] ?? '') === $username) {
            return [
                'shift' => $swap['a_shift'] ?? '',
                'partner' => $swap['b'] ?? '',
                'partner_shift' => $swap['b_shift'] ?? '',
                'kind' => $swap['kind'] ?? 'partner',
                'from_shift' => $swap['from_shift'] ?? '',
            ];
        }
        if (($swap['b'] ?? '') === $username) {
            return [
                'shift' => $swap['b_shift'] ?? '',
                'partner' => $swap['a'] ?? '',
                'partner_shift' => $swap['a_shift'] ?? '',
                'kind' => $swap['kind'] ?? 'partner',
                'from_shift' => $swap['from_shift'] ?? '',
            ];
        }
    }
    return null;
}

// Tìm ca thực tế đã chấm (effective) của 1 người trong ngày, theo loại in/out
function getEffectiveCheckinShift(string $username, string $date, string $type): ?string {
    $logs = getDailyLogsByDate($date);
    $shift = null;
    foreach ($logs as $log) {
        if (($log['username'] ?? '') !== $username) {
            continue;
        }
        if (($log['type'] ?? '') !== $type) {
            continue;
        }
        if (array_key_exists('effective', $log) && empty($log['effective'])) {
            continue;
        }
        $shift = sanitizeText($log['shift'] ?? '');
    }
    return $shift;
}

function hasCheckedIn(string $username, string $date): bool {
    return getEffectiveCheckinShift($username, $date, 'in') !== null;
}

// Gợi ý ca cho người chưa chấm, dựa trên lịch sử chấm công + OFF của bộ phận.
// Trả về map [label => recommended(bool)]. Chỉ là gợi ý mềm (mờ chứ không khoá).
function getRecommendedShifts(string $username, string $date): array {
    $allShifts = array_keys(getShiftDefinitions($username, 'in'));
    $rec = array_fill_keys($allShifts, true);

    $groupMap = getEmployeeGroupMap();
    $g = $groupMap[$username] ?? null;
    if (!$g) {
        return $rec; // không thuộc bộ phận (vd admin) → không mờ
    }

    $members = getReportStructure()[$g['branch']][$g['group']] ?? [];
    $taken = [];
    $offExists = false;
    foreach ($members as $m) {
        if ($m === $username) {
            continue;
        }
        if (isEmployeeOff($m, $date)) {
            $offExists = true;
        }
        $s = getEffectiveCheckinShift($m, $date, 'in');
        if ($s !== null && $s !== '') {
            $taken[$s] = true;
        }
    }

    $is3 = count($members) >= 3;
    $fullTaken = isset($taken['Gãy']) || isset($taken['Full']);

    if ($fullTaken) {
        // Đã có người làm full ngày → các ca còn lại đều mờ (gợi ý OFF)
        foreach ($rec as $k => $v) {
            $rec[$k] = false;
        }
    } elseif ($offExists && !$is3) {
        // Bộ phận 2 người, 1 người OFF → người còn lại nên làm full
        foreach ($rec as $k => $v) {
            $rec[$k] = ($k === 'Full' || $k === 'Gãy');
        }
    } else {
        // Mờ ca đã bị đồng nghiệp chiếm
        foreach (array_keys($taken) as $s) {
            if (isset($rec[$s])) {
                $rec[$s] = false;
            }
        }
        // Nhóm 3 người: Ca 1 và Gãy cùng vào 08:00 → nếu sáng đã có người, mờ cả hai
        if ($is3 && (isset($taken['Ca 1']) || isset($taken['Gãy']))) {
            if (isset($rec['Ca 1'])) {
                $rec['Ca 1'] = false;
            }
            if (isset($rec['Gãy'])) {
                $rec['Gãy'] = false;
            }
        }
    }

    return $rec;
}

function addSwapRecord(string $initiator, string $partner, string $initiatorShift, string $partnerShift, string $date): array {
    global $employees;

    if (!isset($employees[$initiator]) || !isset($employees[$partner])) {
        throw new Exception('Nhân viên không hợp lệ');
    }
    if ($initiator === $partner) {
        throw new Exception('Không thể đổi ca với chính mình');
    }

    // Cùng bộ phận
    $groupMap = getEmployeeGroupMap();
    $ga = $groupMap[$initiator] ?? null;
    $gb = $groupMap[$partner] ?? null;
    if (!$ga || !$gb || $ga['branch'] !== $gb['branch'] || $ga['group'] !== $gb['group']) {
        throw new Exception('Chỉ được đổi ca với người cùng bộ phận');
    }

    // Ca hợp lệ theo cấu hình của từng người
    $initiatorShifts = array_keys(getShiftDefinitions($initiator, 'in'));
    $partnerShifts = array_keys(getShiftDefinitions($partner, 'in'));
    if (!in_array($initiatorShift, $initiatorShifts, true)) {
        throw new Exception('Ca tôi không hợp lệ');
    }
    if (!in_array($partnerShift, $partnerShifts, true)) {
        throw new Exception('Ca đổi không hợp lệ');
    }
    if ($initiatorShift === $partnerShift) {
        throw new Exception('Hai ca phải khác nhau khi đổi ca');
    }

    // Nguyên tắc: người kia đã chấm thì KHÓA ca thực tế của họ
    $partnerActual = getEffectiveCheckinShift($partner, $date, 'in');
    if ($partnerActual !== null) {
        if ($partnerShift !== $partnerActual) {
            throw new Exception($employees[$partner]['name'] . ' đã chấm ca "' . $partnerActual . '" — không thể đổi ngược ca của người đã chấm.');
        }
        if ($initiatorShift === $partnerActual) {
            throw new Exception($employees[$partner]['name'] . ' đã chấm ca này, vui lòng chọn ca khác.');
        }
    }

    $filePath = getSwapFilePath();
    $handle = fopen($filePath, file_exists($filePath) ? 'c+' : 'w+');
    if ($handle === false) {
        throw new RuntimeException('Không thể mở file đổi ca để ghi dữ liệu.');
    }

    try {
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Không thể khóa file đổi ca.');
        }

        $rawContent = stream_get_contents($handle);
        $records = $rawContent ? json_decode($rawContent, true) : [];
        if (!is_array($records)) {
            $records = [];
        }

        $list = isset($records[$date]) && is_array($records[$date]) ? $records[$date] : [];
        // Mỗi người mỗi ngày chỉ tham gia 1 đổi ca → bỏ các bản ghi cũ có dính 2 người này
        $list = array_values(array_filter($list, static function ($swap) use ($initiator, $partner) {
            $involved = [$swap['a'] ?? '', $swap['b'] ?? ''];
            return !in_array($initiator, $involved, true) && !in_array($partner, $involved, true);
        }));

        $list[] = [
            'a' => $initiator,
            'a_shift' => $initiatorShift,
            'b' => $partner,
            'b_shift' => $partnerShift,
            'created_at' => getNow()->format('Y-m-d H:i:s'),
        ];

        $records[$date] = $list;

        $payload = json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            throw new RuntimeException('Không thể mã hóa dữ liệu đổi ca.');
        }

        rewind($handle);
        ftruncate($handle, 0);
        fwrite($handle, $payload);
        fflush($handle);
        flock($handle, LOCK_UN);

        return [
            'date' => $date,
            'a' => $initiator,
            'a_shift' => $initiatorShift,
            'b' => $partner,
            'b_shift' => $partnerShift,
        ];
    } finally {
        fclose($handle);
    }
}

// Đăng ký đổi ca cá nhân theo ngày, không cần ghép với đồng nghiệp.
// Bản ghi dùng cùng nguồn swaps.json để báo cáo và màn hình admin tiếp tục có một nguồn sự thật.
function addPersonalShiftChangeRecord(string $username, string $fromShift, string $toShift, string $date): array {
    global $employees;

    if (!isset($employees[$username])) {
        throw new Exception('Nhân viên không hợp lệ');
    }

    $validShifts = array_keys(getShiftDefinitions($username, 'in'));
    if (!in_array($fromShift, $validShifts, true)) {
        throw new Exception('Ca hiện tại không hợp lệ');
    }
    if (!in_array($toShift, $validShifts, true)) {
        throw new Exception('Ca muốn chuyển không hợp lệ');
    }
    if ($fromShift === $toShift) {
        throw new Exception('Ca hiện tại và ca muốn chuyển phải khác nhau');
    }

    // Nếu đã vào ca, ca đăng ký phải khớp log thực tế để không làm lệch báo cáo.
    $actualShift = getEffectiveCheckinShift($username, $date, 'in');
    if ($actualShift !== null && $actualShift !== $toShift) {
        throw new Exception('Bạn đã chấm vào ca "' . $actualShift . '". Ca muốn chuyển phải khớp ca đã chấm.');
    }

    $filePath = getSwapFilePath();
    $handle = fopen($filePath, file_exists($filePath) ? 'c+' : 'w+');
    if ($handle === false) {
        throw new RuntimeException('Không thể mở file đổi ca để ghi dữ liệu.');
    }

    try {
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Không thể khóa file đổi ca.');
        }

        $rawContent = stream_get_contents($handle);
        $records = $rawContent ? json_decode($rawContent, true) : [];
        if (!is_array($records)) {
            $records = [];
        }

        $list = isset($records[$date]) && is_array($records[$date]) ? $records[$date] : [];
        // Mỗi người chỉ có một cấu hình ca chính thức mỗi ngày.
        $list = array_values(array_filter($list, static function ($swap) use ($username) {
            return ($swap['a'] ?? '') !== $username && ($swap['b'] ?? '') !== $username;
        }));

        $list[] = [
            'kind' => 'self',
            'a' => $username,
            'a_shift' => $toShift,
            'b' => '',
            'b_shift' => '',
            'from_shift' => $fromShift,
            'created_at' => getNow()->format('Y-m-d H:i:s'),
        ];

        $records[$date] = $list;
        $payload = json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            throw new RuntimeException('Không thể mã hóa dữ liệu đổi ca.');
        }

        rewind($handle);
        ftruncate($handle, 0);
        fwrite($handle, $payload);
        fflush($handle);
        flock($handle, LOCK_UN);

        return [
            'date' => $date,
            'username' => $username,
            'from_shift' => $fromShift,
            'to_shift' => $toShift,
        ];
    } finally {
        fclose($handle);
    }
}

function cancelSwapForUser(string $username, string $date): bool {
    $filePath = getSwapFilePath();
    if (!file_exists($filePath)) {
        return false;
    }
    $handle = fopen($filePath, 'c+');
    if ($handle === false) {
        throw new RuntimeException('Không thể mở file đổi ca.');
    }
    try {
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Không thể khóa file đổi ca.');
        }
        $rawContent = stream_get_contents($handle);
        $records = $rawContent ? json_decode($rawContent, true) : [];
        if (!is_array($records)) {
            $records = [];
        }
        $list = isset($records[$date]) && is_array($records[$date]) ? $records[$date] : [];
        $before = count($list);
        $list = array_values(array_filter($list, static function ($swap) use ($username) {
            return ($swap['a'] ?? '') !== $username && ($swap['b'] ?? '') !== $username;
        }));
        if (empty($list)) {
            unset($records[$date]);
        } else {
            $records[$date] = $list;
        }

        $payload = json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        rewind($handle);
        ftruncate($handle, 0);
        fwrite($handle, $payload !== false ? $payload : '[]');
        fflush($handle);
        flock($handle, LOCK_UN);
        return $before !== count($list);
    } finally {
        fclose($handle);
    }
}

// ============================================
// HỒ SƠ TEST CHO ADMIN (chấm công thử theo từng bộ phận)
// ============================================
function getTestableProfiles(): array {
    global $employees;
    $profiles = [];
    foreach (getReportStructure() as $branch => $groups) {
        foreach ($groups as $groupName => $members) {
            foreach ($members as $username) {
                if (!isset($employees[$username])) {
                    continue;
                }
                $profiles[] = [
                    'username' => $username,
                    'branch' => $branch,
                    'group' => $groupName,
                    'label' => $groupName . ' – ' . str_replace('Chi nhánh ', '', $branch),
                    'uses_full_shift_label' => usesFullShiftLabel($employees[$username]),
                ];
                break; // mỗi bộ phận chỉ cần 1 đại diện (cùng cấu hình ca)
            }
        }
    }
    return $profiles;
}

function resolveTestProfileUsername(string $profile): ?string {
    if ($profile === '') {
        return null;
    }
    $reportEmployees = getReportEmployees();
    return isset($reportEmployees[$profile]) ? $profile : null;
}

function resolveEmployeeForShift($employeeOrKey): array {
    global $employees;

    if (is_array($employeeOrKey)) {
        return $employeeOrKey;
    }

    if (is_string($employeeOrKey) && isset($employees[$employeeOrKey])) {
        return $employees[$employeeOrKey];
    }

    return ['key' => is_string($employeeOrKey) ? $employeeOrKey : ''];
}

function usesFullShiftLabel($employeeOrKey): bool {
    $employee = resolveEmployeeForShift($employeeOrKey);
    return ($employee['key'] ?? '') === 'thu-ngan' || (($employee['shift_label_mode'] ?? '') === 'full');
}

function getShiftDefinitions($employeeOrKey, $type): array {
    $employee = resolveEmployeeForShift($employeeOrKey);
    $employeeKey = $employee['key'] ?? '';
    $normalizedType = ($type === 'out') ? 'out' : 'in';

    if (isset($employee['custom_shift_times'][$normalizedType]) && is_array($employee['custom_shift_times'][$normalizedType])) {
        return $employee['custom_shift_times'][$normalizedType];
    }

    if ($employeeKey === 'thu-ngan') {
        if ($normalizedType === 'in') {
            return [
                'Ca 1' => '08:00:00',
                'Ca 2' => '12:00:00',
                'Full' => '08:00:00',
            ];
        }

        return [
            'Ca 1' => '16:00:00',
            'Ca 2' => '20:00:00',
            'Full' => '20:00:00',
        ];
    }

    $thirdShiftLabel = usesFullShiftLabel($employee) ? 'Full' : 'Gãy';
    if ($normalizedType === 'in') {
        return [
            'Ca 1' => '08:00:00',
            'Ca 2' => '10:00:00',
            $thirdShiftLabel => '08:00:00',
        ];
    }

    return [
        'Ca 1' => '18:00:00',
        'Ca 2' => '20:00:00',
        $thirdShiftLabel => '20:00:00',
    ];
}

function getShiftGuideData($employeeOrKey): array {
    $employee = resolveEmployeeForShift($employeeOrKey);
    $inDefinitions = getShiftDefinitions($employee, 'in');
    $outDefinitions = getShiftDefinitions($employee, 'out');
    $labels = array_values(array_unique(array_merge(array_keys($inDefinitions), array_keys($outDefinitions))));

    $items = [];
    foreach ($labels as $label) {
        $inTime = $inDefinitions[$label] ?? '--:--:--';
        $outTime = $outDefinitions[$label] ?? '--:--:--';
        $items[] = [
            'label' => $label,
            'start' => $inTime,
            'end' => $outTime,
            'display' => $label . ': ' . substr($inTime, 0, 5) . ' - ' . substr($outTime, 0, 5),
        ];
    }

    $notes = [
        'Đi trễ từ phút thứ 6 (VD 8:06) được tính là đi trễ',
    ];

    if (!empty($employee['shift_notes']) && is_array($employee['shift_notes'])) {
        foreach ($employee['shift_notes'] as $note) {
            $note = sanitizeText($note);
            if ($note !== '') {
                $notes[] = $note;
            }
        }
    }

    return [
        'items' => $items,
        'notes' => array_values(array_unique($notes)),
    ];
}

function formatDurationMinutes(int $totalMinutes): string {
    $totalMinutes = (int) floor(abs($totalMinutes));

    if ($totalMinutes >= 60) {
        $hours = (int) floor($totalMinutes / 60);
        $minutes = $totalMinutes % 60;
        return $minutes > 0
            ? "{$hours} tiếng {$minutes} phút"
            : "{$hours} tiếng";
    }

    return "{$totalMinutes} phút";
}

function formatMinutesText(int $totalMinutes, string $prefix): string {
    return $prefix . ' ' . formatDurationMinutes($totalMinutes);
}

function getShiftTimingInfo($employeeOrKey, $shift, $type, $datetimeString): ?array {
    $standardTimes = getShiftDefinitions($employeeOrKey, $type);
    if (!isset($standardTimes[$shift])) {
        return null;
    }

    $logTime = DateTime::createFromFormat('Y-m-d H:i:s', $datetimeString, getAppTimezone());
    if (!$logTime) {
        return null;
    }

    $standardTime = DateTime::createFromFormat(
        'Y-m-d H:i:s',
        $logTime->format('Y-m-d') . ' ' . $standardTimes[$shift],
        getAppTimezone()
    );

    if (!$standardTime) {
        return null;
    }

    $diffSeconds = $logTime->getTimestamp() - $standardTime->getTimestamp();
    $diffMinutes = (int) floor(abs($diffSeconds) / 60);

    // Lệch dưới 1 phút → coi như đúng giờ (tránh hiển thị "Sớm/Trễ 0 phút")
    if (abs($diffSeconds) < 60) {
        return [
            'status' => 'on_time',
            'minutes' => 0,
            'report_minutes' => 0,
            'diff_seconds' => $diffSeconds,
            'reportable' => false,
            'text' => '',
        ];
    }

    if ($type === 'in') {
        // Đi trễ: tính từ phút thứ 6 trở đi (vd 8:06), áp dụng chung mọi chi nhánh/ca
        if ($diffSeconds >= LATE_REPORT_THRESHOLD_SECONDS) {
            $lateMinutes = (int) floor($diffSeconds / 60);
            return [
                'status' => 'late',
                'minutes' => $lateMinutes,
                'report_minutes' => max(1, $lateMinutes),
                'diff_seconds' => $diffSeconds,
                'reportable' => true,
                'text' => formatMinutesText($lateMinutes, 'Trễ'),
            ];
        }

        if ($diffSeconds < 0) {
            return [
                'status' => 'early',
                'minutes' => $diffMinutes,
                'report_minutes' => 0,
                'diff_seconds' => $diffSeconds,
                'reportable' => false,
                'text' => formatMinutesText($diffMinutes, 'Sớm'),
            ];
        }
    } else {
        if ($diffSeconds > 0) {
            return [
                'status' => 'late_out',
                'minutes' => $diffMinutes,
                'report_minutes' => 0,
                'diff_seconds' => $diffSeconds,
                'reportable' => false,
                'text' => formatMinutesText($diffMinutes, 'Muộn'),
            ];
        }

        if ($diffSeconds < 0) {
            // Về sớm: ghi vào báo cáo khi sớm từ ngưỡng trở lên
            $reportable = abs($diffSeconds) >= EARLY_LEAVE_REPORT_THRESHOLD_SECONDS;
            return [
                'status' => 'early_out',
                'minutes' => $diffMinutes,
                'report_minutes' => $reportable ? max(1, $diffMinutes) : 0,
                'diff_seconds' => $diffSeconds,
                'reportable' => $reportable,
                'text' => formatMinutesText($diffMinutes, 'Sớm'),
            ];
        }
    }

    return [
        'status' => 'on_time',
        'minutes' => 0,
        'report_minutes' => 0,
        'diff_seconds' => $diffSeconds,
        'reportable' => false,
        'text' => '',
    ];
}

function getDailyLogsByDate(string $date): array {
    static $cache = [];
    if (isset($cache[$date])) {
        return $cache[$date];
    }

    $dailyLogs = safeReadJsonFile(getLogFilePath($date), []);
    if (!is_array($dailyLogs)) {
        $dailyLogs = [];
    }

    normalizeLogs($dailyLogs);
    $cache[$date] = $dailyLogs;
    return $cache[$date];
}

function getLatestLogsByUser(array $dailyLogs, array $reportEmployees): array {
    $latestInLogs = [];
    $latestOutLogs = [];
    $latestLogs = [];

    foreach ($dailyLogs as $log) {
        $username = $log['username'] ?? '';
        if (!isset($reportEmployees[$username])) {
            continue;
        }

        if (array_key_exists('effective', $log) && empty($log['effective'])) {
            continue;
        }

        $latestLogs[$username] = $log;
        if (($log['type'] ?? '') === 'in') {
            $latestInLogs[$username] = $log;
        } elseif (($log['type'] ?? '') === 'out') {
            $latestOutLogs[$username] = $log;
        }
    }

    return [
        'latest_in' => $latestInLogs,
        'latest_out' => $latestOutLogs,
        'latest_any' => $latestLogs,
    ];
}

function applyReplacementRules(array &$employeesSnapshot): void {
    foreach (getReportStructure() as $branch => $groups) {
        foreach ($groups as $groupName => $members) {
            $activeMembers = [];
            foreach ($members as $username) {
                if (isset($employeesSnapshot[$username])) {
                    $activeMembers[] = $username;
                }
            }

            if (empty($activeMembers)) {
                continue;
            }

            $presentMembers = [];
            $absentMembers = [];
            foreach ($activeMembers as $username) {
                if (($employeesSnapshot[$username]['status'] ?? '') === 'worked') {
                    $presentMembers[] = $username;
                } else {
                    $absentMembers[] = $username;
                }
            }

            if (count($activeMembers) === 2 && count($presentMembers) === 1 && count($absentMembers) === 1) {
                $presentUser = $presentMembers[0];
                $absentUser = $absentMembers[0];
                $shift = $employeesSnapshot[$presentUser]['shift'] ?? '';

                // Chỉ suy luận khi người vắng chưa được đánh dấu OFF/khác (tránh ghi đè OFF thật)
                if ($shift === 'Full' && ($employeesSnapshot[$absentUser]['status'] ?? '') === 'no_checkin') {
                    $employeesSnapshot[$presentUser]['replacement_note'] = 'Full - thay ' . $employeesSnapshot[$absentUser]['name'];
                    $employeesSnapshot[$absentUser]['status'] = 'off_inferred';
                    $employeesSnapshot[$absentUser]['status_label'] = 'OFF suy luận';
                    $employeesSnapshot[$absentUser]['replacement_note'] = 'Được suy luận từ ca Full của ' . $employeesSnapshot[$presentUser]['name'];
                }
            }

            if (
                in_array($groupName, ['Kỹ thuật', 'Bán hàng'], true)
                && count($activeMembers) === 3
                && count($presentMembers) === 2
                && count($absentMembers) === 1
            ) {
                // Hai người có mặt phủ đủ ngày nếu: có người trực Gãy/Full,
                // hoặc chia đôi Ca 1 + Ca 2 (vẫn kín cả ngày)
                $presentShifts = [];
                foreach ($presentMembers as $presentUser) {
                    $presentShifts[] = $employeesSnapshot[$presentUser]['shift'] ?? '';
                }
                $coversFullDay = in_array('Gãy', $presentShifts, true)
                    || in_array('Full', $presentShifts, true)
                    || (in_array('Ca 1', $presentShifts, true) && in_array('Ca 2', $presentShifts, true));

                $absentUser = $absentMembers[0];
                if ($coversFullDay && ($employeesSnapshot[$absentUser]['status'] ?? '') === 'no_checkin') {
                    $employeesSnapshot[$absentUser]['status'] = 'off_inferred';
                    $employeesSnapshot[$absentUser]['status_label'] = 'OFF suy luận';
                    $employeesSnapshot[$absentUser]['replacement_note'] = 'Được suy luận: 2 người còn lại đã phủ đủ ca trong ngày';
                    foreach ($presentMembers as $presentUser) {
                        $employeesSnapshot[$presentUser]['replacement_note'] = 'Thay ' . $employeesSnapshot[$absentUser]['name'];
                    }
                }
            }
        }
    }
}

function getDailyAttendanceSnapshot(string $date, ?array $dailyLogs = null): array {
    static $cache = [];
    if ($dailyLogs === null && isset($cache[$date])) {
        return $cache[$date];
    }

    $reportEmployees = getReportEmployees();
    $groupMap = getEmployeeGroupMap();
    $dailyLogs = is_array($dailyLogs) ? $dailyLogs : getDailyLogsByDate($date);
    $latestLogs = getLatestLogsByUser($dailyLogs, $reportEmployees);
    $latestInLogs = $latestLogs['latest_in'];
    $latestOutLogs = $latestLogs['latest_out'];
    $latestAnyLogs = $latestLogs['latest_any'];

    $employeesSnapshot = [];
    foreach ($reportEmployees as $username => $employee) {
        $latestIn = $latestInLogs[$username] ?? null;
        $latestOut = $latestOutLogs[$username] ?? null;
        $latestAny = $latestAnyLogs[$username] ?? null;
        $workingLog = $latestIn ?: $latestAny;
        $status = $workingLog ? 'worked' : 'no_checkin';

        // OFF có chủ đích chỉ áp dụng khi nhân viên không thực sự chấm công hôm đó
        if ($status !== 'worked' && isEmployeeOff($username, $date)) {
            $status = 'off';
        }

        $checkinShift = $workingLog['shift'] ?? '';

        // Đổi ca: đặt lại "ca chính thức" của ngày, ưu tiên hơn ca đã chấm
        $swapInfo = getSwapForUser($username, $date);
        $swapShift = $swapInfo['shift'] ?? '';
        $swapPartner = $swapInfo['partner'] ?? '';
        $swapKind = $swapInfo['kind'] ?? '';
        $swapFromShift = $swapInfo['from_shift'] ?? '';
        $shift = $swapShift !== '' ? $swapShift : $checkinShift;

        $timingInfo = null;
        $timingOut = null;

        if ($latestIn && !empty($latestIn['datetime']) && $shift !== '') {
            $timingInfo = getShiftTimingInfo($username, $shift, 'in', $latestIn['datetime']);
            // Trễ có phép: nếu đã xin vào muộn (có lý do) thì không tính trễ/không phạt
            if (is_array($timingInfo) && ($timingInfo['status'] ?? '') === 'late' && isLateExcused($username, $date)) {
                $timingInfo['status'] = 'late_excused';
                $timingInfo['reportable'] = false;
                $timingInfo['excused_reason'] = getLateExcuseReason($username, $date);
                $timingInfo['text'] = 'Trễ có phép';
            }
        }

        $outShift = $swapShift !== '' ? $swapShift : ($latestOut['shift'] ?? '');
        if ($latestOut && empty($latestOut['cross_day']) && !empty($latestOut['datetime']) && $outShift !== '') {
            $timingOut = getShiftTimingInfo($username, $outShift, 'out', $latestOut['datetime']);
        }

        $statusLabel = 'Không chấm công';
        if ($status === 'worked') {
            $statusLabel = 'Đã chấm công';
        } elseif ($status === 'off') {
            $statusLabel = 'OFF';
        }

        $employeesSnapshot[$username] = [
            'username' => $username,
            'name' => $employee['name'],
            'role' => $employee['report_role'] ?? ($employee['role'] ?? ''),
            'branch' => $groupMap[$username]['branch'] ?? ($employee['branch'] ?? ''),
            'group' => $groupMap[$username]['group'] ?? '',
            'status' => $status,
            'status_label' => $statusLabel,
            'shift' => $shift,
            'replacement_note' => '',
            'latest_in' => $latestIn,
            'latest_out' => $latestOut,
            'latest_log' => $latestAny,
            'timing_info' => $timingInfo,
            'timing_out' => $timingOut,
            'swap_partner' => $swapPartner,
            'swap_partner_name' => ($swapPartner !== '' && isset($reportEmployees[$swapPartner]))
                ? $reportEmployees[$swapPartner]['name']
                : $swapPartner,
            'swap_kind' => $swapKind,
            'swap_from_shift' => $swapFromShift,
        ];
    }

    applyReplacementRules($employeesSnapshot);

    $earlyEntries = [];
    foreach ($employeesSnapshot as $username => $item) {
        $timingOut = $item['timing_out'] ?? null;
        if (
            ($item['status'] ?? '') === 'worked'
            && is_array($timingOut)
            && ($timingOut['status'] ?? '') === 'early_out'
            && !empty($timingOut['reportable'])
        ) {
            $earlyEntries[] = [
                'username' => $username,
                'name' => $item['name'],
                'branch' => $item['branch'],
                'group' => $item['group'],
                'shift' => $item['latest_out']['shift'] ?? ($item['shift'] ?? ''),
                'time' => $item['latest_out']['time'] ?? '',
                'datetime' => $item['latest_out']['datetime'] ?? '',
                'minutes' => (int) ($timingOut['report_minutes'] ?? $timingOut['minutes'] ?? 0),
            ];
        }
    }

    usort($earlyEntries, static function ($a, $b) {
        return strcmp((string) ($a['datetime'] ?? ''), (string) ($b['datetime'] ?? ''));
    });

    $lateEntries = [];
    foreach ($employeesSnapshot as $username => $item) {
        $timingInfo = $item['timing_info'] ?? null;
        if (
            ($item['status'] ?? '') === 'worked'
            && is_array($timingInfo)
            && ($timingInfo['status'] ?? '') === 'late'
            && !empty($timingInfo['reportable'])
        ) {
            $lateEntries[] = [
                'username' => $username,
                'name' => $item['name'],
                'branch' => $item['branch'],
                'group' => $item['group'],
                'shift' => $item['shift'],
                'time' => $item['latest_in']['time'] ?? '',
                'datetime' => $item['latest_in']['datetime'] ?? '',
                'minutes' => (int) ($timingInfo['report_minutes'] ?? $timingInfo['minutes'] ?? 0),
            ];
        }
    }

    usort($lateEntries, static function ($a, $b) {
        return strcmp((string) ($a['datetime'] ?? ''), (string) ($b['datetime'] ?? ''));
    });

    $snapshot = [
        'date' => $date,
        'employees' => $employeesSnapshot,
        'late_entries' => $lateEntries,
        'early_entries' => $earlyEntries,
        'daily_logs' => $dailyLogs,
    ];

    if ($dailyLogs !== null) {
        $cache[$date] = $snapshot;
    }

    return $snapshot;
}

function getAttendanceSummaryForRange(string $startDate, string $endDate): array {
    $start = DateTime::createFromFormat('Y-m-d', $startDate, getAppTimezone());
    $end = DateTime::createFromFormat('Y-m-d', $endDate, getAppTimezone());
    $startLimit = DateTime::createFromFormat('Y-m-d', START_DATE, getAppTimezone());

    if (!$start || !$end || !$startLimit) {
        return [];
    }

    if ($start < $startLimit) {
        $start = clone $startLimit;
    }

    // Không tính các ngày trong tương lai là "không chấm công" — chốt mốc cuối ở hôm nay
    $todayLimit = DateTime::createFromFormat('Y-m-d', getNow()->format('Y-m-d'), getAppTimezone());
    if ($todayLimit && $end > $todayLimit) {
        $end = clone $todayLimit;
    }

    if ($start > $end) {
        return [];
    }

    $reportEmployees = getReportEmployees();
    $summary = [];
    foreach ($reportEmployees as $username => $employee) {
        $summary[$username] = [
            'name' => $employee['name'],
            'role' => $employee['report_role'] ?? ($employee['role'] ?? ''),
            'branch' => $employee['branch'] ?? '',
            'work_days' => 0,
            'off_days' => 0,
            'inferred_off_days' => 0,
            'no_checkin_days' => 0,
            'off_dates' => [],
            'off_details' => [],
            'inferred_off_dates' => [],
            'no_checkin_dates' => [],
            'late_details' => [],
            'late_minutes_total' => 0,
            'excused_late_details' => [],
            'early_leave_details' => [],
            'early_leave_minutes_total' => 0,
            'total_penalty' => 0,
        ];
    }

    $periodEnd = clone $end;
    $periodEnd->modify('+1 day');
    $period = new DatePeriod($start, new DateInterval('P1D'), $periodEnd);

    foreach ($period as $dateObj) {
        $date = $dateObj->format('Y-m-d');
        $snapshot = getDailyAttendanceSnapshot($date);
        foreach ($summary as $username => &$item) {
            $employeeSnapshot = $snapshot['employees'][$username] ?? null;
            if (!$employeeSnapshot) {
                continue;
            }

            // Bỏ qua các ngày trước khi nhân viên bắt đầu làm việc (không tính "không chấm công")
            if ($date < getEmployeeStartDate($username)) {
                continue;
            }

            $status = $employeeSnapshot['status'] ?? 'no_checkin';
            if ($status === 'worked') {
                $item['work_days']++;
            } elseif ($status === 'off') {
                $item['off_days']++;
                $item['off_dates'][] = $date;
                $item['off_details'][] = [
                    'date' => $date,
                    'display_date' => date('d/m', strtotime($date)),
                    'reason' => getOffReason($username, $date),
                ];
            } elseif ($status === 'off_inferred') {
                $item['inferred_off_days']++;
                $item['inferred_off_dates'][] = $date;
            } else {
                $item['no_checkin_days']++;
                $item['no_checkin_dates'][] = $date;
            }

            $timingInfo = $employeeSnapshot['timing_info'] ?? null;
            if (
                $status === 'worked'
                && is_array($timingInfo)
                && ($timingInfo['status'] ?? '') === 'late'
                && !empty($timingInfo['reportable'])
            ) {
                $lateMinutes = (int) ($timingInfo['report_minutes'] ?? $timingInfo['minutes'] ?? 0);
                $item['late_details'][] = [
                    'date' => $date,
                    'display_date' => date('d/m', strtotime($date)),
                    'minutes' => $lateMinutes,
                    'shift' => $employeeSnapshot['shift'] ?? '',
                    'time' => $employeeSnapshot['latest_in']['time'] ?? '',
                ];
                $item['late_minutes_total'] += $lateMinutes;
            }

            if (
                $status === 'worked'
                && is_array($timingInfo)
                && ($timingInfo['status'] ?? '') === 'late_excused'
            ) {
                $item['excused_late_details'][] = [
                    'date' => $date,
                    'display_date' => date('d/m', strtotime($date)),
                    'reason' => $timingInfo['excused_reason'] ?? '',
                ];
            }

            $timingOut = $employeeSnapshot['timing_out'] ?? null;
            if (
                $status === 'worked'
                && is_array($timingOut)
                && ($timingOut['status'] ?? '') === 'early_out'
                && !empty($timingOut['reportable'])
            ) {
                $earlyMinutes = (int) ($timingOut['report_minutes'] ?? $timingOut['minutes'] ?? 0);
                $item['early_leave_details'][] = [
                    'date' => $date,
                    'display_date' => date('d/m', strtotime($date)),
                    'minutes' => $earlyMinutes,
                    'shift' => $employeeSnapshot['latest_out']['shift'] ?? ($employeeSnapshot['shift'] ?? ''),
                    'time' => $employeeSnapshot['latest_out']['time'] ?? '',
                ];
                $item['early_leave_minutes_total'] += $earlyMinutes;
            }
        }
        unset($item);
    }

    foreach ($summary as &$item) {
        $item['total_penalty'] = count($item['late_details']) * 50000;
    }
    unset($item);

    return $summary;
}

function formatDateList(array $dates): string {
    if (empty($dates)) {
        return 'Không có';
    }

    $formatted = array_map(static function ($date) {
        return date('d/m', strtotime($date));
    }, $dates);

    return implode(', ', $formatted);
}

function formatLateDetails(array $lateDetails): string {
    if (empty($lateDetails)) {
        return '0 lần';
    }

    $parts = [];
    foreach ($lateDetails as $late) {
        $displayDate = $late['display_date'] ?? date('d/m', strtotime($late['date'] ?? 'now'));
        $minutes = (int) ($late['minutes'] ?? 0);
        $parts[] = $displayDate . ' (' . formatDurationMinutes($minutes) . ')';
    }

    return implode(', ', $parts);
}

function formatEmployeeStatusLine(array $item): string {
    $employeeName = $item['name'] ?? ($item['username'] ?? 'Nhân viên');
    $status = $item['status'] ?? 'no_checkin';
    $shift = sanitizeText($item['shift'] ?? '');
    $replacementNote = sanitizeText($item['replacement_note'] ?? '');
    $swapPartnerName = sanitizeText($item['swap_partner_name'] ?? '');
    $timingInfo = $item['timing_info'] ?? null;
    $suffix = '';

    if ($replacementNote !== '') {
        $suffix = ' (' . $replacementNote . ')';
    } elseif ($shift !== '') {
        $suffix = ' (' . $shift . ')';
    }

    if ($swapPartnerName !== '') {
        $suffix .= ' 🔄 đổi ca với ' . $swapPartnerName;
    }

    if ($status === 'worked') {
        if (is_array($timingInfo) && ($timingInfo['status'] ?? '') === 'late' && !empty($timingInfo['reportable'])) {
            $suffix .= ' - trễ ' . (int) ($timingInfo['report_minutes'] ?? $timingInfo['minutes'] ?? 0) . ' phút';
        } elseif (is_array($timingInfo) && ($timingInfo['status'] ?? '') === 'late_excused') {
            $suffix .= ' - trễ có phép';
        }
        return '  ✅ ' . $employeeName . $suffix;
    }

    $swapNote = $swapPartnerName !== '' ? ' 🔄 đổi ca với ' . $swapPartnerName : '';

    if ($status === 'off') {
        return '  🟡 ' . $employeeName . ' (OFF)' . $swapNote;
    }

    if ($status === 'off_inferred') {
        $note = $replacementNote !== '' ? ' - ' . $replacementNote : '';
        return '  🟠 ' . $employeeName . ' (OFF suy luận' . $note . ')' . $swapNote;
    }

    return '  ❌ ' . $employeeName . ' (Không chấm công)' . $swapNote;
}

function buildDailyReportMessage(string $reportDate): string {
    $snapshot = getDailyAttendanceSnapshot($reportDate);
    $reportEmployees = getReportEmployees();

    $lines = [];
    $lines[] = '📊 BÁO CÁO CHẤM CÔNG NGÀY ' . date('d/m/Y', strtotime($reportDate));
    $lines[] = '━━━━━━━━━━━━━━━━━━━━';

    foreach (getReportStructure() as $branch => $groups) {
        $lines[] = '';
        $lines[] = '🏢 ' . $branch;

        foreach ($groups as $groupName => $members) {
            $activeMembers = [];
            foreach ($members as $username) {
                if (isset($reportEmployees[$username])) {
                    $activeMembers[] = $username;
                }
            }

            if (empty($activeMembers)) {
                continue;
            }

            $lines[] = '🔹 ' . $groupName . ':';
            foreach ($activeMembers as $username) {
                $item = $snapshot['employees'][$username] ?? null;
                if ($item) {
                    $lines[] = formatEmployeeStatusLine($item);
                }
            }
            $lines[] = '';
        }
    }

    $lines[] = '⏰ DANH SÁCH ĐI TRỄ GHI VÀO BÁO CÁO NGÀY';
    $lines[] = '(Áp dụng từ phút thứ 6 trở đi, VD 8:06)';
    if (empty($snapshot['late_entries'])) {
        $lines[] = '  Không có';
    } else {
        foreach ($snapshot['late_entries'] as $late) {
            $lines[] = '  • ' . $late['name'] . ' - ' . $late['shift'] . ' - ' . $late['time'] . ' (' . formatDurationMinutes((int) $late['minutes']) . ')';
        }
    }

    $lines[] = '';
    $lines[] = '🕓 DANH SÁCH VỀ SỚM GHI VÀO BÁO CÁO NGÀY';
    $lines[] = '(Áp dụng từ 5 phút 30 giây trở lên)';
    if (empty($snapshot['early_entries'])) {
        $lines[] = '  Không có';
    } else {
        foreach ($snapshot['early_entries'] as $early) {
            $lines[] = '  • ' . $early['name'] . ' - ' . $early['shift'] . ' - ' . $early['time'] . ' (' . formatDurationMinutes((int) $early['minutes']) . ')';
        }
    }

    $lines[] = '';
    $lines[] = '━━━━━━━━━━━━━━━━━━━━';
    $lines[] = 'Báo cáo tự động từ hệ thống chấm công DŨNG MOBILE';

    return implode("\n", $lines);
}

function buildPersonSummaryLines(array $item, bool $includeWorkDays = false, bool $includePenalty = false): array {
    $branchLabel = str_replace('Chi nhánh ', '', $item['branch'] ?? '');
    $lateDetails = $item['late_details'] ?? [];
    $lateMinutesTotal = (int) ($item['late_minutes_total'] ?? 0);
    $earlyDetails = $item['early_leave_details'] ?? [];
    $earlyMinutesTotal = (int) ($item['early_leave_minutes_total'] ?? 0);

    $lines = [];
    $lines[] = '👤 Nhân viên: ' . ($item['name'] ?? 'Nhân viên') . ' (' . ($item['role'] ?? '') . ' - ' . $branchLabel . ')';
    if ($includeWorkDays) {
        $lines[] = '   📅 Tổng ngày công: ' . (int) ($item['work_days'] ?? 0) . ' ngày';
    }
    $lines[] = '   🟡 Tổng số ngày OFF: ' . (int) ($item['off_days'] ?? 0) . ' ngày';
    $lines[] = '   🟡 Ngày OFF: ' . formatDateList($item['off_dates'] ?? []);
    $lines[] = '   🟠 Tổng số ngày OFF suy luận: ' . (int) ($item['inferred_off_days'] ?? 0) . ' ngày';
    $lines[] = '   🟠 Ngày OFF suy luận: ' . formatDateList($item['inferred_off_dates'] ?? []);
    $lines[] = '   ⏰ Tổng số ngày đi trễ: ' . count($lateDetails) . ' ngày';
    $lines[] = '   ⏰ Tổng thời gian đi trễ: ' . formatDurationMinutes($lateMinutesTotal);
    $lines[] = '   ⏰ Ngày đi trễ: ' . formatLateDetails($lateDetails);
    $excusedDetails = $item['excused_late_details'] ?? [];
    if (!empty($excusedDetails)) {
        $excusedParts = [];
        foreach ($excusedDetails as $ex) {
            $reason = sanitizeText($ex['reason'] ?? '');
            $excusedParts[] = ($ex['display_date'] ?? '') . ($reason !== '' ? ' (' . $reason . ')' : '');
        }
        $lines[] = '   🅿️ Trễ có phép: ' . count($excusedDetails) . ' ngày - ' . implode(', ', $excusedParts);
    }
    $lines[] = '   🕓 Tổng số ngày về sớm: ' . count($earlyDetails) . ' ngày';
    $lines[] = '   🕓 Tổng thời gian về sớm: ' . formatDurationMinutes($earlyMinutesTotal);
    $lines[] = '   🕓 Ngày về sớm: ' . formatLateDetails($earlyDetails);
    $lines[] = '   ❌ Tổng số ngày không chấm công: ' . (int) ($item['no_checkin_days'] ?? 0) . ' ngày';
    $lines[] = '   ❌ Ngày không chấm công: ' . formatDateList($item['no_checkin_dates'] ?? []);
    if ($includePenalty) {
        $lines[] = '   💰 Tổng số tiền phạt: ' . number_format((int) ($item['total_penalty'] ?? 0), 0, ',', '.') . 'đ';
    }
    return $lines;
}

function buildWeeklyReportMessage(string $startDate, string $endDate): string {
    $summary = getAttendanceSummaryForRange($startDate, $endDate);
    $lines = [];
    $lines[] = '📊 BÁO CÁO TUẦN';
    $lines[] = '🗓️ Từ ' . date('d/m/Y', strtotime($startDate)) . ' đến ' . date('d/m/Y', strtotime($endDate));
    $lines[] = '━━━━━━━━━━━━━━━━━━━━';

    foreach (getReportStructure() as $groups) {
        foreach ($groups as $members) {
            foreach ($members as $username) {
                if (!isset($summary[$username])) {
                    continue;
                }
                $lines[] = '';
                foreach (buildPersonSummaryLines($summary[$username], true, true) as $line) {
                    $lines[] = $line;
                }
            }
        }
    }

    // Mục riêng: danh sách nghỉ (OFF) trong tuần kèm lý do
    $lines[] = '';
    $lines[] = '━━━━━━━━━━━━━━━━━━━━';
    $lines[] = '🟡 DANH SÁCH NGHỈ (OFF) TRONG TUẦN';
    $hasOff = false;
    foreach (getReportStructure() as $groups) {
        foreach ($groups as $members) {
            foreach ($members as $username) {
                $offDetails = $summary[$username]['off_details'] ?? [];
                if (empty($offDetails)) {
                    continue;
                }
                $hasOff = true;
                $parts = [];
                foreach ($offDetails as $off) {
                    $reason = sanitizeText($off['reason'] ?? '');
                    $parts[] = ($off['display_date'] ?? '') . ($reason !== '' ? ' (' . $reason . ')' : '');
                }
                $lines[] = '  • ' . ($summary[$username]['name'] ?? $username) . ': ' . implode(', ', $parts);
            }
        }
    }
    if (!$hasOff) {
        $lines[] = '  Không có';
    }

    $lines[] = '';
    $lines[] = '━━━━━━━━━━━━━━━━━━━━';
    $lines[] = 'Báo cáo tự động từ hệ thống chấm công DŨNG MOBILE';
    return implode("\n", $lines);
}

function buildMonthlyReportMessage(string $targetMonth): string {
    [$year, $month] = explode('-', $targetMonth);
    $monthStart = DateTime::createFromFormat('Y-m-d', $targetMonth . '-01', getAppTimezone());
    $monthEnd = clone $monthStart;
    $monthEnd->modify('last day of this month');
    $summary = getAttendanceSummaryForRange($monthStart->format('Y-m-d'), $monthEnd->format('Y-m-d'));

    $lines = [];
    $lines[] = '📊 BÁO CÁO CÔNG THÁNG ' . $month . '/' . $year;
    $lines[] = '━━━━━━━━━━━━━━━━━━━━';

    foreach (getReportStructure() as $groups) {
        foreach ($groups as $members) {
            foreach ($members as $username) {
                if (!isset($summary[$username])) {
                    continue;
                }
                $lines[] = '';
                foreach (buildPersonSummaryLines($summary[$username], true, true) as $line) {
                    $lines[] = $line;
                }
            }
        }
    }

    $lines[] = '';
    $lines[] = '━━━━━━━━━━━━━━━━━━━━';
    $lines[] = 'Báo cáo tự động từ hệ thống chấm công DŨNG MOBILE';
    return implode("\n", $lines);
}
?>
