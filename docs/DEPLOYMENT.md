# Quy trình deploy production có bước duyệt

Không chép nguyên workspace lên webroot. Candidate chỉ chứa file ứng dụng đã thêm/sửa; secret và dữ liệu runtime không được đóng gói.

## Mục tiêu

- Không thay production khi mới chuẩn bị và review.
- Chỉ triển khai đúng candidate đã duyệt bằng SHA-256.
- Không đăng xuất hàng loạt: giữ PHP session và `devices.json`.
- Không đăng secret vào candidate hoặc Git.
- Không xóa file đang có trên production.
- Dừng trước khi chép file nếu production đã đổi kể từ lúc lập candidate.
- Tự rollback các file đã thay nếu health check thất bại.

## Biến môi trường máy dev

Trước khi tạo candidate hoặc SSH tới production:

- `DUNG_SSH_TARGET`
- `DUNG_VPS_HOST`
- `DUNG_DOCUMENT_ROOT` (mặc định `/var/www/dung.pro`)

Không commit IP, user SSH hay mật khẩu.

## Các pha

### 1. Lấy manifest production — chỉ đọc

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File scripts/Get-ProductionManifest.ps1
```

Manifest chỉ chứa đường dẫn và SHA-256, không chứa nội dung file.

### 2. Tạo candidate review

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File scripts/New-DeployCandidate.ps1 `
  -Version 2026.08.21-rc.1 `
  -ProductionManifestPath report/production-manifest-review.json
```

Candidate chỉ đóng gói file `added` và `modified`. Script từ chối token, private key, mật khẩu rõ, file runtime, backup và endpoint debug.

### 3. Local dry-run

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File scripts/Deploy-Production.ps1 `
  -CandidateDirectory releases/2026.08.21-rc.1
```

Mặc định chỉ hiện kế hoạch. Không truyền `-Apply` nghĩa là không kết nối production.

### 4. Remote preflight — không thay webroot

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File scripts/Deploy-Production.ps1 `
  -CandidateDirectory releases/2026.08.21-rc.1 `
  -RemotePreflight
```

### 5. Người dùng duyệt

Approval chỉ hợp lệ khi SHA-256 của `deploy-manifest.json` vẫn giống `APPROVAL_SHA256.txt`.

### 6. Apply sau khi đã duyệt

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File scripts/Deploy-Production.ps1 `
  -CandidateDirectory releases/2026.08.21-rc.1 `
  -Apply `
  -ApprovalSha256 <SHA-256 đã duyệt>
```

Apply sẽ:

1. Xác nhận SSH host, document root, candidate hash và artifact hash.
2. So sánh lại checksum các file production sắp sửa; drift làm deploy dừng.
3. Lint toàn bộ PHP trong candidate trên VPS.
4. Nếu chưa có kho credential, đọc cấu hình production cũ bằng PHP CLI và ghi password hash ra ngoài web root, mode `0600`. Không in hoặc tải mật khẩu ra ngoài VPS.
5. Roster và tọa độ cửa hàng không nằm trong candidate. Máy chủ phải có `employees.local.php` hoặc `EMPLOYEES_FILE` cùng `config.local.php` / biến `STORE_*` trước khi thay `config.php`.
6. Backup đúng các file sắp thay.
7. Cài file thêm/sửa; không xóa file khác.
8. Health check trang chủ.
9. Nếu copy hoặc health check lỗi, khôi phục file cũ.

## Dữ liệu luôn được giữ nguyên

- `devices.json` trên webroot (nếu chưa chuyển ra ngoài)
- `logs/**`
- `android/**` (logo công ty trên server; repo chỉ có icon mẫu)
- `.well-known/**`
- `_backup_*/**`
- file VAPID
- kho `employee_credentials.json`
- roster ngoài Git
- PHP session storage

## Điều kiện trước khi Apply

- Đã duyệt đúng candidate và approval SHA.
- Remote preflight mới nhất phải pass.
- SSH key đã cấu hình.
- Không có production drift.
- Candidate không có blocker và removal count bằng 0.
