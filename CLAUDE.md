# Máy chủ App Shoppe - ghi chú cho người sửa code

API tài khoản, kho sản phẩm và trang quản trị cho app Windows ở repo `app-shoppe`. Cách cài và danh sách API quản trị: README.md.

- Laravel 13, PHP 8.3, MySQL hoặc MariaDB, chạy trên hosting chia sẻ: không dùng queue, Redis, cookie, phiên Laravel.
- API cho app phải đúng `docs/API.md`. Đổi hợp đồng thì sửa cả `docs/API.md` và `tools/mock_api.py` bên repo `app-shoppe`.
- Cài đặt app khách: danh sách ở `config/app_settings.php`, phải khớp `app_shoppe/remote_config.py` bên `app-shoppe`. Ba tầng đè nhau: mọi khách, gói, tài khoản (`AppSetting`).
- Đổi bảng: thêm migration mới, không sửa migration cũ.
- Trang quản trị: JavaScript thuần, không build. `ui.js` (form, tab, bảng, cửa sổ, hỏi lại), `admin.js` (khung, tổng quan, tài khoản, hệ thống), `kho.js`, `app-settings.js`, `bao-mat.js` (Quản lý API), `luot-dang.js` (Lượt đăng, tab Shop của khách), `doanh-thu.js` (Doanh thu, thanh toán, tab Gia hạn của khách), `don-hang.js` (cửa sổ đơn hàng, phiếu giao, doanh thu bán lẻ, báo đơn mới), `xlsx.js` (ghi file Excel), `ban-le.js` (Bán lẻ, sản phẩm trên Mini App, danh mục, khách hàng, đánh giá, quà đổi điểm, banner, tab Bán lẻ của sản phẩm), `nhat-ky.js`; `qrcode.js` là thư viện ngoài (MIT), không sửa. Màn hình dài thì chia tab bằng `tabs()`; hỏi lại bằng `ask()`, không dùng `confirm()`. CSP chặn mã và style viết thẳng trong HTML.
- Giao diện, chú thích, commit, tài liệu: tiếng Việt. Câu báo lỗi phải nói được cách xử lý.
- API mới: khai ở `config/api_catalog.php` và gắn middleware `api.rule`; API cần token thì qua `TokenAuth` để được kiểm tra chữ ký (`RequestSignature`). Đổi cách ký thì sửa `docs/API.md`, `device_key.py` và `tools/mock_api.py` bên `app-shoppe`.
- API quản trị mới mặc định chỉ chủ gọi được; muốn mở cho nhân viên thì thêm vào `config/admin_access.php`, và ẩn hiện phần giao diện bằng `can()`.
- Bán lẻ trên Zalo Mini App: `/v1/store`, tách khỏi app và phần gia hạn. Người mua đăng nhập bằng Zalo, phiên do `Store` ký, không qua `TokenAuth`. Đổi trạng thái đơn qua `StoreOrder::moveTo`, `cancel` để tồn kho và lịch sử đúng; lịch sử đơn và tin Telegram không ghi thông tin cá nhân khách. Điểm tính từ đơn hàng (`StoreOrder::BALANCE`), không có bảng điểm riêng. Bán theo phân loại (`store_variants`): `store_products.stock` là tổng các loại, trừ và cộng kho qua `StoreVariant::take`, `restock`. Danh mục (`store_categories`) gửi cho Mini App qua trường `product_line`, khác `products.product_line` là dòng sản phẩm của app Shopee. Đổi API thì sửa `docs/ZALO_MINI_APP.md` và bản chép của nó cùng `src/services/api.ts` bên repo `zalo-app-mini`.
- Đánh giá (`store_reviews`): chỉ khách có đơn `done` chứa món đó (`StoreReview::received`), một dòng cho mỗi cặp sản phẩm và khách. API công khai chỉ trả `StoreReview::toApi`, không trả mã Zalo, mã đơn hay tên đầy đủ. Ẩn phải có lý do.
- Kho VIP: thư mục Drive riêng tư đọc bằng tài khoản dịch vụ (`GoogleAccount`, JSON mã hóa trong `settings.google_sa`); file VIP chỉ đi qua `GET /products/{id}/media/{key}/file`, không bao giờ trả link Drive của file VIP cho app.
- Thông tin cá nhân của khách lưu qua cast `Sealed` (mã hóa bằng `Vault`), nên không `where`/`like` trên cột đó được. Không đưa file khóa `storage/app/khoa-ma-hoa.php` vào git.
- Không ghi mật khẩu, token, khóa Google vào log. Lượt gọi API ghi ở `ApiLog` (sau khi đã trả lời), lỗi 500 ghi ở `ErrorLog`; ghi hỏng thì bỏ qua, không làm hỏng API.
- Test: `vendor/bin/phpunit` (cần database `shoppe_test`).
