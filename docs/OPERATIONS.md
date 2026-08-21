# Vận hành: cron, push, Google Sheet, web server

## Cron (múi giờ `Asia/Ho_Chi_Minh`)

Các file báo cáo và nhắc việc được viết để chạy bằng PHP CLI. Token HTTP (`REPORT_WEB_TOKEN`) chỉ dùng khi gọi qua web; cron nên dùng CLI.

```
# Nhắc vào/ra ca: cửa sổ khoảng 6 phút trước giờ ca
* * * * * php /var/www/dung.pro/push_reminders.php >> /var/lib/dung.pro/logs/push_reminders.log 2>&1

# Báo cáo ngày — ví dụ 21:10
10 21 * * * php /var/www/dung.pro/report.php >> /var/lib/dung.pro/logs/report_daily.log 2>&1

# Báo cáo tuần — ví dụ 21:15 chủ nhật (khoảng thứ Hai đầu tuần → ngày chạy)
15 21 * * 0 php /var/www/dung.pro/weekly_report.php >> /var/lib/dung.pro/logs/report_weekly.log 2>&1

# Báo cáo tháng — tự thoát nếu chưa phải ngày cuối tháng
20 21 28-31 * * php /var/www/dung.pro/monthly_report.php >> /var/lib/dung.pro/logs/report_monthly.log 2>&1
```

Đổi `/var/www/dung.pro` nếu document root khác. PHP CLI phải thấy cùng biến môi trường với php-fpm (token Telegram, đường dẫn log, roster).

## Web Push (VAPID)

1. Tạo cặp khóa VAPID ngoài web root (file JSON `publicKey` / `privateKey`).
2. Đặt `VAPID_FILE` và `VAPID_SUBJECT` trong môi trường.
3. Mặc định trong `config.php` nếu không set env: `/var/www/.vapid_dung.json` (ngoài document root `/var/www/dung.pro`).
4. Cài mới nên đặt `VAPID_FILE=/var/lib/dung.pro/vapid.json`, mode `0600`. Không commit khóa.

`push_reminders.php` đọc subscription trong `logs/push_subs.json` (theo `DUNG_LOGS_DIR`).

## Google Sheets

Mã Apps Script: `google-sheet/dong-bo-cham-cong.js`.

Trong Project Settings → Script Properties, bắt buộc:

- `DUNG_API_URL` — ví dụ `https://dung.pro/export_json.php`
- `DUNG_PDF2PNG_URL` — ví dụ `https://dung.pro/pdf_to_telegram.php`
- `DUNG_SYNC_TOKEN` — cùng giá trị `SHEETS_SYNC_TOKEN` trên máy chủ

Không nhúng token vào mã. Trigger tự động do `setupDailyTrigger()` tạo chỉ chạy `syncAttendance`. Gửi ảnh bảng lên Telegram là thao tác thủ công trên menu.

Tab sheet phải tên `THÁNG <số>` (ví dụ `THÁNG 8`). Cột B là họ tên, khớp `name` trong roster (sau khi bỏ dấu khi so khớp).

## Nginx

Xem mẫu `docs/nginx.example.conf`. Không để `logs/`, overlay local, `.env` hay `scripts/` tải được qua HTTP.

Apache: repo có `.htaccess` chặn các đường dẫn đó nếu document root trùng mã nguồn. Vẫn nên deploy bằng candidate, không rsync cả Git history.
