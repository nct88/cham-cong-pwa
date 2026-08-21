# Changelog

## 2026-08-21

- Loại tài liệu nội bộ, báo cáo rà soát và file rác khỏi cây mã nguồn công khai.
- Roster mẫu không còn được nạp ở production trừ khi `DUNG_ALLOW_EXAMPLE_ROSTER=1`.
- Thêm overlay mẫu, ví dụ dữ liệu runtime, script băm mật khẩu và quét repo sạch.
- Google Apps Script bắt buộc Script Properties, không còn URL/token mặc định trong mã.

## 2026-08-01

- Tách mật khẩu khỏi `config.php`: đăng nhập dùng `password_verify` và kho hash ngoài web root.
- Cookie phiên `httponly` / `samesite`; `session_regenerate_id` khi đăng nhập.
- Quy trình deploy có candidate, dry-run, preflight, duyệt SHA-256 và rollback.
- Giao diện mobile: dock, đổi ca cá nhân, thẻ kết quả thống nhất.
