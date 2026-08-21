# Đồng bộ Google Sheets

File `dong-bo-cham-cong.js` lấy dữ liệu từ `export_json.php` và ghi ký hiệu theo ngày vào bảng chấm công.

Trước khi chạy, khai báo trong **Project Settings → Script Properties** (không ghi vào mã):

- `DUNG_API_URL` — URL đầy đủ tới `export_json.php`
- `DUNG_PDF2PNG_URL` — URL đầy đủ tới `pdf_to_telegram.php`
- `DUNG_SYNC_TOKEN` — trùng `SHEETS_SYNC_TOKEN` trên máy chủ

Thiếu property thì script báo lỗi, không fallback sang domain cứng.

Trigger tự động do `setupDailyTrigger()` tạo chỉ chạy `syncAttendance`. `sendSheetImageToTelegram()` chỉ chạy khi chọn thủ công từ menu.

Tab sheet: `THÁNG <số tháng>`. Cột B = họ tên nhân viên, khớp trường `name` trong roster.
