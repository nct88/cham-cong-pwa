# Chấm công PWA

Ứng dụng web/PWA chấm công GPS, ca làm, nghỉ phép, báo cáo Telegram và Google Sheets.

`dung.pro` là môi trường production. Repository này được chuẩn bị để đưa lên GitHub: không chứa mật khẩu, token, roster thật, tọa độ cửa hàng thật, log chấm công hay địa chỉ máy chủ.

## Việc cần làm trước khi dùng chính thức

Dữ liệu vận hành **không nằm trong Git**. Dev phải tạo overlay và kho dữ liệu trên máy chủ, rồi trỏ ứng dụng tới chúng bằng biến môi trường.

| Thành phần | File / biến | Commit? |
|---|---|---|
| Roster nhân viên | `employees.local.php` hoặc `EMPLOYEES_FILE` | Không |
| Hash mật khẩu | `EMPLOYEE_CREDENTIALS_FILE` | Không |
| Tọa độ cửa hàng | `config.local.php` hoặc `STORE_*` | Không |
| Token Telegram / Sheet / báo cáo web | `.env` hoặc env của php-fpm | Không |
| Khóa Web Push | `VAPID_FILE` | Không |
| Log chấm công, OFF, đổi ca, push | `DUNG_LOGS_DIR` | Không |
| Ghép thiết bị tự đăng nhập | `DUNG_DEVICES_FILE` | Không |

`config.php` và `employees.example.php` trong Git chỉ là mã sạch + roster mẫu.

## Cấu trúc thư mục

```
.
├── index.html, script.js, sw.js, manifest.json   # PWA
├── android/                                      # icon PWA mẫu (không phải logo công ty)
├── config.php                                    # thư viện chung (nạp overlay)
├── *.php                                         # endpoint nghiệp vụ
├── employees.example.php                         # roster mẫu (không dùng ở production)
├── config.local.example.php                      # mẫu overlay tọa độ
├── .env.example                                  # danh sách biến môi trường
├── .htaccess                                     # chặn file nhạy cảm nếu document root = repo
├── google-sheet/                                 # Apps Script đồng bộ bảng công
├── examples/data/                                # ví dụ định dạng JSON runtime
├── scripts/                                      # deploy, băm mật khẩu, quét repo sạch
├── tests/fixtures/                               # fixture migration credential
├── docs/DEPLOYMENT.md                            # deploy có bước duyệt
└── docs/OPERATIONS.md                            # cron, VAPID, Sheet, nginx
```

Không đưa lên Git: `logs/`, `devices.json`, `.env`, `config.local.php`, `employees.local.php`, `employee_credentials.json`, khóa VAPID/SSH, backup, `releases/`. Logo công ty không đặt vào `android/` trong Git — thư mục này chỉ chứa icon PWA mẫu.

### Icon PWA mẫu

`android/` có 6 PNG đúng cỡ manifest: 48, 72, 96, 144, 192, 512. Đây là icon đồng hồ nền `#2563eb`, không phải logo công ty.

Trên máy chủ production, copy logo công ty đè 6 file cùng tên (giữ nguyên tên `android-launchericon-<size>-<size>.png`). File 512 phải để nội dung trong vùng giữa (~80%) vì `purpose` là `any maskable`. Candidate deploy **không** đóng gói `android/`, nên logo trên server không bị bộ mẫu ghi đè.

Tạo lại bộ mẫu:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File scripts/New-SamplePwaIcons.ps1
```

## 1. Biến môi trường

Sao chép `.env.example` sang cơ chế env của máy chủ (php-fpm, systemd, nginx `fastcgi_param`). Không commit file `.env`.

Bắt buộc khi chạy thật:

- `TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID` — để gửi thông báo/báo cáo. Để trống thì không gửi.
- `SHEETS_SYNC_TOKEN` — `export_json.php` và `pdf_to_telegram.php` từ chối mọi request nếu token trống hoặc sai.
- `REPORT_WEB_TOKEN` — chỉ cần nếu gọi `report.php` / `weekly_report.php` / `monthly_report.php` qua HTTP. Cron CLI không cần.
- `EMPLOYEE_CREDENTIALS_FILE` — JSON `username => password_hash`, ngoài web root, mode `0600`.
- `EMPLOYEES_FILE` **hoặc** file `employees.local.php` cạnh `config.php`.
- `VAPID_FILE`, `VAPID_SUBJECT` — Web Push.
- `DUNG_LOGS_DIR`, `DUNG_DEVICES_FILE` — nên đặt `/var/lib/dung.pro/...`, không để trong document root.
- `STORE_NAME`, `STORE_LATITUDE`, `STORE_LONGITUDE`, `STORE_RADIUS_METERS` — geofence mặc định.
- `START_DATE` — ngày bắt đầu tính công (`Y-m-d`).
- `DUNG_ALLOW_EXAMPLE_ROSTER=0` trên production. Chỉ bật `=1` khi demo local với `employees.example.php`.
- `DISABLE_TELEGRAM_SEND=1` khi dev local, để không gọi Telegram.

PHP-FPM không đọc file `.env` sẵn. Cần `Environment=` trong systemd, `env[...]` trong pool, hoặc `fastcgi_param`.

## 2. Roster nhân viên

1. Sao chép `employees.example.php` thành `employees.local.php` (cạnh `config.php`) **hoặc** đặt file PHP/JSON ngoài web root rồi gán `EMPLOYEES_FILE`.
2. Điền username, họ tên, bộ phận, chi nhánh. Trường `password` **để trống** — không dùng để đăng nhập.
3. Không commit file đã điền.

Thứ tự nạp: `employees.local.php` → `EMPLOYEES_FILE` → (chỉ khi `DUNG_ALLOW_EXAMPLE_ROSTER=1`) `employees.example.php`. Thiếu roster thì danh sách nhân viên rỗng, không ai đăng nhập được.

### Trường bắt buộc mỗi người

| Trường | Ý nghĩa |
|---|---|
| `name` | Tên hiển thị; Google Sheet khớp cột B theo tên đã bỏ dấu |
| `role` | Chức danh trên giao diện |
| `key` | Bộ ca mặc định: `thu-ngan`, `ban-hang`, `ky-thuat` |
| `include_in_reports` | `true` thì vào báo cáo/Sheet |
| `branch`, `report_role` | Nhóm trên báo cáo (nếu không khai `report_structure`) |
| `is_admin` | Chỉ tài khoản quản trị |

### Trường tùy chọn

- `start_date` — không tính công trước ngày này.
- `shift_label_mode` = `full` — nhãn ca thứ ba là `Full` thay vì `Gãy`.
- `shift_notes` — chú thích trên giao diện.
- `location` — geofence riêng (`name`, `latitude`, `longitude`, `radius`).
- `custom_shift_times.in` / `.out` — giờ ca riêng (xem nhân viên chi nhánh B trong file mẫu).

Khối `report_structure` xếp username vào chi nhánh → nhóm. Nếu bỏ trống, hệ thống tự gom theo `branch` + `report_role`.

Ca mặc định (khi không có `custom_shift_times`):

- Bán hàng / kỹ thuật: Ca 1 08:00–18:00, Ca 2 10:00–20:00, Gãy 08:00–20:00.
- Thu ngân (`key=thu-ngan`) hoặc `shift_label_mode=full`: Ca 1 08:00–16:00, Ca 2 12:00–20:00, Full 08:00–20:00.

Đi trễ tính từ phút thứ 6. Về sớm ghi báo cáo từ khoảng 5 phút 30 giây.

## 3. Mật khẩu

Đăng nhập gọi `password_verify` trên hash trong `EMPLOYEE_CREDENTIALS_FILE`. Thiếu hash đúng username thì không vào được.

Tạo hash từng người (nhập mật khẩu từ stdin, tránh để trong lịch sử shell):

```bash
php scripts/hash_employee_password.php --username=admin --output=/var/lib/dung.pro/employee_credentials.json
```

Nhiều người một lần: tạo file JSON gitignore `passwords.plain.json` dạng `{ "admin": "...", "cashier1": "..." }`, chạy:

```bash
php scripts/hash_employee_password.php --from-plain=passwords.plain.json --output=/var/lib/dung.pro/employee_credentials.json
```

Xóa file mật khẩu rõ ngay. `chmod 600` file hash (script đã đặt `0600`).

Chỉ in hash, không ghi file: thêm `--print-only`.

Máy chủ đang có `config.php` cũ chứa mật khẩu rõ: chạy **trên VPS**, không tải file đó về máy dev:

```bash
php scripts/migrate_employee_credentials.php \
  --source-config=/path/to/old-config.php \
  --output=/var/lib/dung.pro/employee_credentials.json
```

## 4. Tọa độ cửa hàng

Cách 1 — biến `STORE_*`.

Cách 2 — sao chép `config.local.example.php` thành `config.local.php` rồi điền số liệu thật (gitignore). Nhân viên có `location` riêng thì geofence theo người đó.

GPS tối đa 200 m sai số (`GPS_MAX_ACCURACY_METERS`). Admin được miễn kiểm tra vị trí.

## 5. Thư mục dữ liệu runtime

Nên tạo ngoài web root:

```bash
sudo mkdir -p /var/lib/dung.pro/logs
sudo install -m 600 /dev/null /var/lib/dung.pro/devices.json
sudo chown -R www-data:www-data /var/lib/dung.pro
sudo chmod 700 /var/lib/dung.pro
```

Gán `DUNG_LOGS_DIR` và `DUNG_DEVICES_FILE`. Nếu không gán, mặc định là `logs/` và `devices.json` cạnh mã nguồn — chỉ chấp nhận khi đã chặn HTTP (xem `.htaccess` / `docs/nginx.example.conf`).

| File trong thư mục log | Nội dung |
|---|---|
| `YYYY-MM-DD.json` | Lượt chấm vào/ra trong ngày |
| `off.json` | Nghỉ có đăng ký |
| `late_excuse.json` | Xin vào muộn |
| `swaps.json` | Đổi ca đồng nghiệp hoặc đổi ca cá nhân |
| `push_subs.json` | Web Push subscription |
| `push_sent.json` | Đã nhắc trong ngày (tránh gửi trùng) |
| `audit-YYYY-MM.log` | Audit JSONL |

Ví dụ định dạng: `examples/data/`. Không copy ví dụ mang tên mẫu lên production như dữ liệu thật.

### Chuyển log cũ

Giữ nguyên schema JSON (mảng bản ghi, có `username`, `type` `in`/`out`, `shift`, `datetime`). Đặt file vào `DUNG_LOGS_DIR` với tên `YYYY-MM-DD.json`. `off.json` / `late_excuse.json` / `swaps.json` nếu có thì copy cùng thư mục. Ứng dụng tương thích `off.json` kiểu mảng username cũ và kiểu map username → lý do mới.

`devices.json` map `username => deviceId` do trình duyệt tạo lúc đăng nhập lần đầu. Không bịa UUID; để nhân viên đăng nhập lại nếu đổi máy chủ/thiết bị.

## 6. Telegram, push, Google Sheet, cron

Xem `docs/OPERATIONS.md`.

Tóm tắt Sheet: dán `google-sheet/dong-bo-cham-cong.js` vào Apps Script, khai **Script Properties** `DUNG_API_URL`, `DUNG_PDF2PNG_URL`, `DUNG_SYNC_TOKEN`. Không dán token vào mã.

`pdf_to_telegram.php` cần `pdftoppm` (poppler) trên máy chủ; `convert` (ImageMagick) là tùy chọn để cắt viền.

## 7. Kiểm tra trước khi mở cho nhân viên

1. `DUNG_ALLOW_EXAMPLE_ROSTER` không bật trên production.
2. Roster thật đã nạp; `report_structure` khớp người cần có trên bảng công.
3. Mỗi username có hash trong `EMPLOYEE_CREDENTIALS_FILE`.
4. Tọa độ cửa hàng thật (env hoặc `config.local.php`), không còn số mẫu.
5. `SHEETS_SYNC_TOKEN` và token Telegram đã đặt; thử một lần chấm công test bằng tài khoản admin.
6. Cron CLI dùng cùng env với php-fpm.
7. `logs/` và file credential/VAPID không tải được qua HTTP.
8. Quét repo trước khi push GitHub:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File scripts/Scan-RepoClean.ps1
```

## Chạy thử local

1. PHP 8.1+ với session, JSON, OpenSSL (push).
2. Copy `employees.example.php` → `employees.local.php` **hoặc** `DUNG_ALLOW_EXAMPLE_ROSTER=1`.
3. Tạo hash cho `admin` / user mẫu, trỏ `EMPLOYEE_CREDENTIALS_FILE`.
4. `DISABLE_TELEGRAM_SEND=1`.
5. Document root trỏ vào thư mục này (hoặc PHP built-in server tại thư mục gốc).

Không có PHP trên máy Windows dev thì dùng VPS/WSL để băm mật khẩu và lint (`php -l`).

## Deploy production

Không rsync cả repo (sẽ mang theo `docs/`, `.git`, ví dụ, script). Dùng quy trình candidate + duyệt SHA-256: `docs/DEPLOYMENT.md`.

Mặc định `scripts/Deploy-Production.ps1` chỉ dry-run. Apply bắt buộc `-ApprovalSha256` khớp candidate.

## File không được commit

- `.env`, `config.local.php`, `employees.local.php`
- `employee_credentials.json`, `*.plain.json`, khóa VAPID/PEM/SSH
- `logs/`, `devices.json`, backup, `releases/`, `*.tar.gz`
- `report/production-manifest-*.json` (có danh tính máy chủ)

Danh sách đầy đủ: `.gitignore`.
