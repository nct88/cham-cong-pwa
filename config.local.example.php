<?php
// Sao chép thành config.local.php (đã gitignore) nếu muốn ghi đè tọa độ / ngày bắt đầu
// ngay trong PHP thay vì biến môi trường. Không commit file đã điền số liệu thật.

if (!defined('STORE_NAME')) {
    define('STORE_NAME', 'Chi nhánh chính');
}
if (!defined('STORE_LATITUDE')) {
    define('STORE_LATITUDE', 10.762622);
}
if (!defined('STORE_LONGITUDE')) {
    define('STORE_LONGITUDE', 106.660172);
}
if (!defined('STORE_RADIUS_METERS')) {
    define('STORE_RADIUS_METERS', 100);
}
if (!defined('START_DATE')) {
    define('START_DATE', '2025-12-16');
}
