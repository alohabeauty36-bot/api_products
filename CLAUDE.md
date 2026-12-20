# Máy chủ App Shoppe - ghi chú cho người sửa code

API tài khoản, kho sản phẩm và trang quản trị cho app Windows ở repo `app-shoppe`. Cách cài và danh sách API quản trị: README.md.

- Laravel 13, PHP 8.3, MySQL hoặc MariaDB, chạy trên hosting chia sẻ: không dùng queue, Redis, cookie, phiên Laravel.
- API cho app phải đúng `docs/API.md`. Đổi hợp đồng thì sửa cả `docs/API.md` và `tools/mock_api.py` bên repo `app-shoppe`.
- Cài đặt app khách: danh sách ở `config/app_settings.php`, phải khớp `app_shoppe/remote_config.py` bên `app-shoppe`. Ba tầng đè nhau: mọi khách, gói, tài khoản (`AppSetting`).
- Đổi bảng: thêm migration mới, không sửa migration cũ.
- Giao diện, chú thích, commit, tài liệu: tiếng Việt. Câu báo lỗi phải nói được cách xử lý.
- Không ghi mật khẩu, token, khóa Google vào log.
- Test: `vendor/bin/phpunit` (cần database `shoppe_test`).
