# Máy chủ App Shoppe

API tài khoản và kho sản phẩm theo [docs/API.md](docs/API.md), kèm trang quản trị để tạo tài khoản khách, gia hạn, đưa sản phẩm lên kho và chỉnh cài đặt trên mọi app.

- Laravel 13, PHP 8.3 trở lên (8.3, 8.4, 8.5).
- MySQL 5.7 trở lên hoặc MariaDB 10.3 trở lên.
- Không cần dòng lệnh, Redis hay Node trên hosting.

| Địa chỉ | Dùng để |
|---|---|
| `https://api.tenmien.vn/v1` | API cho app, điền vào `API_URL` trong `app_shoppe/config.py` của repo `app-shoppe` |
| `https://api.tenmien.vn/quan-tri` | Trang quản trị |
| `https://api.tenmien.vn/cai-dat` | Cài lần đầu, chỉ mở khi `SETUP_KEY` trong `.env` có giá trị |

## Cài lên hosting (cPanel, DirectAdmin...)

Cần file `may-chu-app-shoppe.zip`: trên GitHub vào **Actions → Máy chủ API**, chọn lượt chạy mới nhất, tải ở mục **Artifacts**.

1. **Chọn PHP 8.3 trở lên** cho tên miền (cPanel: *Select PHP Version* hoặc *MultiPHP Manager*). Bật các phần mở rộng `pdo_mysql`, `mbstring`, `curl`, `fileinfo`, `openssl`, `xml`, `ctype`.
2. **Tạo database** trong mục MySQL: một database, một user, thêm user vào database với toàn bộ quyền. Ghi lại 3 thông tin: tên database, tên user, mật khẩu.
3. **Tải file zip lên** thư mục `api` nằm **cạnh** `public_html` (không nằm trong), rồi giải nén tại đó.
4. **Tạo tên miền con** `api.tenmien.vn`, phần *Document Root* trỏ vào `api/public`.
   Hosting không cho chọn thư mục thì giải nén thẳng vào thư mục của tên miền con. File `.htaccess` có sẵn lo phần còn lại.
5. **Bật SSL** cho `api.tenmien.vn` (Let's Encrypt hoặc AutoSSL). App từ chối địa chỉ http.
6. **Chép `.env.example` thành `.env`** rồi sửa: thông tin MySQL ở bước 2, và `SETUP_KEY` là một chuỗi bất kỳ từ 16 ký tự. File có dấu chấm ở đầu nên phải bật *Show Hidden Files* mới thấy.
7. **Mở `https://api.tenmien.vn/cai-dat`**, gõ mã cài đặt vừa đặt, tên và mật khẩu quản trị, bấm **Cài đặt**.
8. **Xóa trống dòng `SETUP_KEY=`** trong `.env`.

Xong thì vào `/quan-tri` để tạo tài khoản và sản phẩm.

### Khi gặp lỗi

| Thấy | Cách xử lý |
|---|---|
| Trang trắng hoặc lỗi 500 | Kiểm tra phiên bản PHP, quyền ghi của `storage` và `bootstrap/cache` (755). Chi tiết nằm trong `storage/logs` |
| Mở `/` được nhưng `/v1/me` báo 404 của hosting | Hosting chưa bật `mod_rewrite` hoặc không đọc `.htaccess`. Nhờ hosting bật |
| App luôn báo phiên hết hiệu lực ngay sau khi đăng nhập | Hosting bỏ header `Authorization`. Kiểm tra file `public/.htaccess` còn đủ |
| Quên mật khẩu quản trị | Điền lại `SETUP_KEY`, mở `/cai-dat`, gõ đúng tên cũ với mật khẩu mới, rồi xóa trống `SETUP_KEY`. Có dòng lệnh thì chạy `php artisan quan-tri:tao` |

### Lên bản mới

Sao lưu database, giải nén zip mới đè lên (file zip không có `.env` nên cấu hình được giữ). Sau đó điền `SETUP_KEY`, mở `/cai-dat`, bỏ trống ô tên và mật khẩu, bấm **Cài đặt** để cập nhật bảng, rồi xóa trống `SETUP_KEY`.

## Chỉnh cài đặt trên mọi app

Vào `/quan-tri`, mục **Cài đặt app**. Cần app từ bản 0.19.0. Thay đổi tới máy khách trong vòng 30 phút, hoặc ngay khi khách mở lại app hay bấm **Tài khoản → Kiểm tra lại**.

| Chọn | Nghĩa là |
|---|---|
| Khách tự chọn | Bạn không can thiệp |
| Đặt sẵn, khách đổi được | App đổi theo mỗi khi bạn đổi giá trị, sau đó khách vẫn chỉnh lại được |
| Bắt buộc | App luôn dùng giá trị này, ô trong app bị khóa. Lượt đăng đã xếp lịch cũng theo |

Ô **Áp dụng cho** có ba tầng, tầng sau đè tầng trước: **Mọi khách**, từng **gói**, từng **tài khoản** (mở khách đó trong Tài khoản, tab **Quản lý**). Chuyển một mục từ Bắt buộc về Khách tự chọn thì máy khách giữ giá trị đang có và đổi được từ đó.

- Tab **Form Shopee**: khi Shopee đổi giao diện, sửa tên nút, vị trí ô trong form đăng cho mọi app mà không phải ra bản mới.
- **Máy khách**: mọi máy đang dùng app, bản app, đã nhận cài đặt mới chưa.
- **Gói**: tên gói, số ảnh, video, nhiều tên, số giờ dùng tạm khi mất mạng. Số shop, số máy ở đây là mức điền sẵn cho tài khoản mới.
- **Hệ thống**: câu liên hệ hiện trong app, bản mới của app, bắt buộc lên bản.

### Nhật ký

Mục **Nhật ký** cho biết khách nào đang gọi API nào, gặp lỗi gì, và lỗi bên trong máy chủ.

| Tab | Xem gì |
|---|---|
| Lượt gọi API | Từng lượt gọi: lúc nào, khách, mã máy, API, kết quả, mất bao lâu. Tự cập nhật 10 giây một lần. Bấm một dòng để xem mã lỗi, IP, bản app và cách xử lý |
| Theo khách, Theo lỗi, Theo API | Tổng hợp trong 24 giờ, 7 ngày hoặc 30 ngày |
| Lỗi máy chủ | Lỗi 500 trong mã hoặc cấu hình, cùng lỗi gộp một dòng kèm số lần |
| File log | Đọc file trong `storage/logs` và `error_log` của PHP ngay trên trang, gồm cả lỗi có từ trước |

- "Không tới được máy chủ" là lượt app gọi khi mất mạng hoặc hosting trả trang lỗi. Máy chủ không tự biết, app từ bản 0.19.0 báo lại khi có mạng.
- Lượt gọi giữ 30 ngày, lỗi máy chủ giữ 90 ngày, tự dọn. Đổi ở `log_days`, `error_days` trong `config/shoppe.php`.
- Không ghi mật khẩu, token, nội dung gửi lên. Lượt gọi của chính trang quản trị chỉ ghi khi lỗi.
- Lỗi xảy ra trước khi phần mềm kịp chạy (sai phiên bản PHP, thiếu file) không vào đây được, trừ khi hosting ghi vào `error_log`. Khi trang quản trị không mở được thì xem mục lỗi trong trang quản lý hosting.

Bot token, Chat ID, proxy và shop của khách nằm trên máy khách, trang quản trị không xem và không đổi được.

## Đưa sản phẩm lên kho

1. **Đợt nội dung → Thêm đợt**, ví dụ mã `2026-12`.
2. **Sản phẩm → Thêm sản phẩm**. Mã sản phẩm không đổi được về sau.
3. Tab **Tên và mô tả**: viết các bộ tên và mô tả cho đợt. Gói Thường nhận bộ 1, gói VIP nhận tất cả.
4. Tab **Ảnh và video**: lấy từ thư mục Google Drive hoặc dán link từng file.

Cột **Trạng thái** ghi **Đăng được** là đủ; tab lọc **Cần bổ sung** gom các sản phẩm còn thiếu. Sản phẩm chưa có tên trong đợt đang dùng thì không gửi cho khách.

Mọi khách thấy cùng một kho.

### Lấy ảnh từ Google Drive

Mỗi sản phẩm một thư mục, bên trong có `anh-dai-dien`, `anh-san-pham`, `video`, chia sẻ **Bất kỳ ai có đường liên kết: Người xem**.

Tạo khóa một lần: vào [Google Cloud Console](https://console.cloud.google.com), tạo dự án, bật **Google Drive API**, vào **Credentials → Create credentials → API key**, giới hạn khóa chỉ dùng cho Google Drive API. Chép khóa vào `GOOGLE_API_KEY` trong `.env`.

Bấm **Đọc lại thư mục** ở tab **Ảnh và video** khi thêm, bớt ảnh. Muốn tự cập nhật mỗi giờ thì đặt Cron Job:

```
0 * * * * cd ~/api && php artisan kho:dong-bo >/dev/null 2>&1
```

Nếu lệnh `php` của hosting là bản cũ, hỏi hosting đường dẫn của PHP 8.3.

## API quản trị

Trang `/quan-tri` dùng các API này. Đăng nhập lấy token, gửi kèm `Authorization: Bearer <token>`, phiên dài 12 giờ. Token của app không dùng được ở đây và ngược lại. Lỗi trả về cùng dạng với docs/API.md, dữ liệu gửi sai thì mã 422 `INVALID_INPUT`.

| API (dưới `/v1/admin`) | Việc |
|---|---|
| `POST /login`, `POST /logout` | Đăng nhập, đăng xuất |
| `GET /accounts?q=&status=&page=` | Danh sách, kèm `counts`; `status`: `soon`, `expired`, `locked` |
| `POST /accounts` | Tạo: `username`, `password`, `plan`, `full_name`, `max_shops`, `max_devices`, `expires_at`, `note` |
| `GET`, `PATCH`, `DELETE /accounts/{id}` | Xem (kèm danh sách máy), sửa, xóa. Khóa: `{"locked": true}` |
| `POST /accounts/{id}/renew` | Gia hạn: `{"months": 3}` |
| `DELETE /accounts/{id}/devices/{máy}` | Xóa máy cũ |
| `GET`, `POST /batches`, `PATCH`, `DELETE /batches/{id}` | Đợt nội dung |
| `POST /batches/{id}/activate` | Chuyển mọi sản phẩm đã viết nội dung sang đợt này |
| `GET`, `POST /products`, `GET`, `PATCH`, `DELETE /products/{id}` | Sản phẩm; lọc danh sách bằng `status`: `ready`, `missing`, `hidden` |
| `PUT /products/{id}/contents/{đợt}` | Thay các bộ tên, mô tả: `{"contents": [{"name", "description"}]}` |
| `PUT /products/{id}/media` | Thay link dán tay: `{"covers": [], "images": [], "videos": []}` |
| `POST /products/{id}/drive` | Đọc lại thư mục Google Drive |
| `GET`, `PUT /settings` | Liên hệ, bản mới của app, phiên bản tối thiểu, `app_form` (cấu hình form Shopee) |
| `PUT /plans` | Sửa gói: `{"offline_hours": 24, "plans": {"standard": {...}, "vip": {...}}}` |
| `GET /app-settings?scope=` | Cài đặt app của một tầng: `all`, `plan:vip`, `account:15` |
| `PUT /app-settings` | Thay cả tầng: `{"scope": "all", "items": {"post_brand": {"mode": "locked", "value": "..."}}}`; `mode`: `free`, `preset`, `locked`. Mục không gửi là theo tầng trên |
| `GET /logs?q=&status=&days=&account=&code=&page=` | Lượt gọi API; `status`: `error`, `client`, `slow`; `days`: 1, 7, 30 |
| `GET /logs/summary?days=` | Tổng hợp theo khách, API, loại lỗi |
| `GET /server-errors`, `DELETE /server-errors/{id}` | Lỗi bên trong máy chủ, đánh dấu đã xử lý |
| `GET /log-files?name=` | Đọc file log trên hosting |
| `GET /devices?q=&status=&page=` | Mọi máy; `status`: `synced`, `waiting`, `unsupported`, `old_app`, `blocked` |

Hosting chặn `PUT`, `PATCH`, `DELETE` thì gửi `POST` kèm header `X-HTTP-Method-Override`.

Mức gốc của từng gói nằm trong `config/shoppe.php`, phần sửa ở trang quản trị đè lên. Danh sách cài đặt app nằm trong `config/app_settings.php`.

## Dành cho người sửa code

```
composer install
cp .env.example .env            # điền MySQL
php artisan migrate
php artisan quan-tri:tao        # tạo tài khoản quản trị, hoặc đặt lại mật khẩu
php artisan serve               # http://127.0.0.1:8000/v1
vendor/bin/phpunit              # cần database trống tên shoppe_test
```

Cho app nối vào máy chủ chạy trên máy: đặt `APP_SHOPPE_API=http://127.0.0.1:8000/v1` rồi chạy `run.py` trong repo `app-shoppe`.

- Thêm bảng hoặc cột: tạo file mới trong `database/migrations`, không sửa file cũ.
- `APP_KEY` không cần vì máy chủ không dùng cookie hay phiên của Laravel.
- Ngày giờ lưu theo giờ Việt Nam.
