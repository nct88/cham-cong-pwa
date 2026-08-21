# dung.pro — ngữ cảnh Codex

> Mã nguồn production của hệ thống chấm công Dũng Mobile. `dung.info` là môi trường thử nghiệm giao diện; `dung.pro` là miền production.

## Khởi động nhiệm vụ

1. Đọc hồ sơ trung tâm `.codex-shared/project-profiles/dung-pro.md` nếu đã được tạo.
2. Kiểm tra trạng thái Git và thay đổi sẵn có trước khi sửa.
3. Dùng `project-continuity` để đọc hoặc khởi tạo `.project-memory` khi bắt đầu việc thật.
4. Xác minh lệnh kiểm tra từ mã nguồn; không suy đoán công cụ build. Trước khi push: `scripts/Scan-RepoClean.ps1`.

## Ranh giới production

- Không đưa token, mật khẩu, cookie, khóa riêng, IP máy chủ hoặc dữ liệu nhân viên vào chat, tài liệu, log hay Git.
- Không chép `logs/`, `devices.json`, backup hoặc archive từ VPS vào mã nguồn.
- Roster thật chỉ nằm trong `employees.local.php` / `EMPLOYEES_FILE`; tọa độ cửa hàng thật chỉ nằm trong `config.local.php` hoặc biến `STORE_*`.
- Mọi thao tác lên VPS phải kiểm tra đích ở chế độ chỉ đọc trước và không triển khai nếu người dùng chưa yêu cầu rõ.
- `config.php` trong workspace phải giữ trạng thái đã làm sạch; cấu hình thật lấy từ biến môi trường hoặc overlay local (đã gitignore).
- Không nạp `employees.example.php` trên production (`DUNG_ALLOW_EXAMPLE_ROSTER` phải tắt).
- Build/cú pháp thành công chưa đủ; phải kiểm tra hành vi người dùng liên quan trước khi kết luận.
