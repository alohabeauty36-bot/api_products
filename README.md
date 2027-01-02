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

1. **Chọn PHP 8.3 trở lên** cho tên miền (cPanel: *Select PHP Version* hoặc *MultiPHP Manager*). Bật các phần mở rộng `pdo_mysql`, `mbstring`, `curl`, `fileinfo`, `openssl`, `xml`, `ctype`, và `zip` nếu muốn tải bản sao lưu từ trang quản trị.
2. **Tạo database** trong mục MySQL: một database, một user, thêm user vào database với toàn bộ quyền. Ghi lại 3 thông tin: tên database, tên user, mật khẩu.
3. **Tải file zip lên** thư mục `api` nằm **cạnh** `public_html` (không nằm trong), rồi giải nén tại đó.
4. **Tạo tên miền con** `api.tenmien.vn`, phần *Document Root* trỏ vào `api/public`.
   Hosting không cho chọn thư mục thì giải nén thẳng vào thư mục của tên miền con. File `.htaccess` có sẵn lo phần còn lại.
5. **Bật SSL** cho `api.tenmien.vn` (Let's Encrypt hoặc AutoSSL). App từ chối địa chỉ http.
6. **Chép `.env.example` thành `.env`** rồi sửa: thông tin MySQL ở bước 2, và `SETUP_KEY` là một chuỗi bất kỳ từ 16 ký tự. File có dấu chấm ở đầu nên phải bật *Show Hidden Files* mới thấy.
7. **Mở `https://api.tenmien.vn/cai-dat`**, gõ mã cài đặt vừa đặt, tên và mật khẩu quản trị, bấm **Cài đặt**.
8. **Xóa trống dòng `SETUP_KEY=`** trong `.env`.

Xong thì vào `/quan-tri`, mở **Quản lý API → Xác minh 2 bước** bật lên trước, xem tab **Kiểm tra bảo mật** còn mục nào đỏ, rồi tạo tài khoản và sản phẩm.

### Sao lưu và khôi phục

Vào **Hệ thống → Sao lưu**, đặt mật khẩu cho file (từ 12 ký tự), gõ mật khẩu đăng nhập rồi bấm **Tải bản sao lưu**. Quá 7 ngày chưa sao lưu thì Tổng quan nhắc. Chỉ chủ tải được, và mất mật khẩu của file thì không ai mở lại được.

File zip gồm toàn bộ database và khóa mã hóa `khoa-ma-hoa.php`, nên cất như mật khẩu: một bản ở máy tính, một bản ở nơi khác. Không có trong file: ảnh, video (nằm trên Google Drive), file `.env`, nhật ký gọi API, nhật ký lỗi và phiên đăng nhập.

Khôi phục, sẽ thay hết dữ liệu đang có:

1. Mở file zip bằng 7-Zip hoặc WinRAR. Trình mở zip có sẵn của Windows không đọc được kiểu khóa này.
2. Trong phpMyAdmin chọn đúng database, bấm **Nhập**, chọn `database.sql`.
3. Chép `khoa-ma-hoa.php` vào `storage/app` trên hosting, đè file cũ. Thiếu file này thì tên khách, số điện thoại, ghi chú không đọc lại được.
4. Điền `SETUP_KEY`, mở `/cai-dat`, bỏ trống ô tên và mật khẩu, bấm **Cài đặt**, rồi xóa trống `SETUP_KEY`.
5. Đăng nhập lại. Có nhắn Zalo cho khách thì lấy refresh token mới dán lại, vì token trong bản cũ đã dùng rồi.

### Xóa dữ liệu test

Vào **Hệ thống → Xóa dữ liệu test**, tích những người đã đặt thử trên Mini App rồi bấm **Xóa ... đơn test**. Chỉ chủ thấy tab này. Mọi đơn của người đó mất hẳn, kèm lịch sử đơn, điểm, mã giảm giá đã tặng, lượt quay, đánh giá, mã giới thiệu, lịch sử nhắn tin, lựa chọn nhận tin ưu đãi và khoản chuyển khoản của các đơn đó; doanh thu, hàng bán chạy tính lại. Hàng của đơn chưa hủy cộng về tồn kho, bỏ tích nếu đã tự sửa tồn kho. Sản phẩm, danh mục, bài viết, banner, mã giảm giá của cửa hàng, cài đặt và tài khoản khách của app Windows giữ nguyên.

Để không mất đơn thật: không ai được chọn sẵn, đơn có tiền thật về ngân hàng có nhãn riêng, phải có bản sao lưu trong 24 giờ qua, phải gõ lại mật khẩu, và có đơn mới xen vào thì máy chủ dừng để bạn xem lại. Mã các đơn đã xóa ghi trong `storage/logs`. Khách thật yêu cầu xóa thông tin thì dùng **Xóa dữ liệu khách** ở tab Khách hàng, vì đơn đã bán phải giữ cho kế toán.

### Khi gặp lỗi

| Thấy | Cách xử lý |
|---|---|
| Trang trắng hoặc lỗi 500 | Kiểm tra phiên bản PHP, quyền ghi của `storage` và `bootstrap/cache` (755). Chi tiết nằm trong `storage/logs` |
| Mở `/` được nhưng `/v1/me` báo 404 của hosting | Hosting chưa bật `mod_rewrite` hoặc không đọc `.htaccess`. Nhờ hosting bật |
| App luôn báo phiên hết hiệu lực ngay sau khi đăng nhập | Hosting bỏ header `Authorization`. Kiểm tra file `public/.htaccess` còn đủ |
| Mất điện thoại và hết mã dự phòng, hoặc tự khóa vì danh sách IP | Làm như quên mật khẩu ở dòng dưới. Việc này tắt xác minh 2 bước và xóa danh sách IP được vào |
| Tên khách hiện `[không đọc được]` | File `storage/app/khoa-ma-hoa.php` bị mất hoặc bị thay. Chép lại từ bản sao lưu |
| Quên mật khẩu quản trị | Điền lại `SETUP_KEY`, mở `/cai-dat`, gõ đúng tên cũ với mật khẩu mới, rồi xóa trống `SETUP_KEY`. Có dòng lệnh thì chạy `php artisan quan-tri:tao` |

### Lên bản mới

**Cách 1, một nút trên Windows.** Bấm đúp `day-len-hosting.bat` trong thư mục code. Lần đầu điền máy chủ, tài khoản, mật khẩu FTP (hPanel → **FTP Accounts**) và thư mục đặt API, bấm **Kiểm tra kết nối**. Từ đó chỉ cần bấm **Đăng lên hosting**.

- Thư mục là bản git thì tự lấy bản mới từ GitHub trước. Thiếu thư viện thì tự chạy Composer; máy không có Composer thì giải nén zip mới đè vào thư mục.
- Chỉ gửi file đã đổi (lần đầu gửi hết, mất vài phút). Không gửi, không sửa `.env` và dữ liệu trong `storage`. File đã xóa khỏi code thì vẫn còn trên hosting.
- Thư mục trên hosting chưa có App Shoppe thì cửa sổ hỏi lại trước khi đẩy. Đẩy xong làm tiếp các bước cài ở trên, từ bước 4.
- Có bảng mới thì cửa sổ nhắc mở `/cai-dat`. Sao lưu (**Hệ thống → Sao lưu**) trước khi bấm đăng bản có bảng mới.
- Vừa giải nén zip tay hoặc sửa file trên hosting: xóa `%LOCALAPPDATA%\AppShoppe\da-day.xml` để lần sau gửi lại hết.

**Cách 2, giải nén tay.** Sao lưu database, giải nén zip mới đè lên (file zip không có `.env` nên cấu hình được giữ). Sau đó điền `SETUP_KEY`, mở `/cai-dat`, bỏ trống ô tên và mật khẩu, bấm **Cài đặt** để cập nhật bảng, rồi xóa trống `SETUP_KEY`.

Không xóa thư mục `storage` khi giải nén đè. Lên bản có lớp bảo mật mới thì mọi người đăng nhập lại một lần, và app của khách phải từ bản 0.20.0.

## Quản lý API và bảo mật

Mục **Quản lý API** trong `/quan-tri`:

| Tab | Làm gì |
|---|---|
| Danh sách API | Từng API đang được gọi bao nhiêu, lỗi bao nhiêu. Bấm vào để tắt, đặt giới hạn lượt mỗi phút, viết câu khách thấy khi tắt |
| Chống tấn công | Bắt app ký từng lượt gọi, chỉ đưa ảnh kho cho shop được đăng, tự chặn IP gọi sai liên tục, thời hạn phiên, chỉ cho vào trang quản trị từ một số IP |
| IP bị chặn | Chặn, bỏ chặn. Cũng chặn được ngay từ một dòng trong Nhật ký |
| Phiên đăng nhập | Ai đang vào trang quản trị, cho thoát từ xa, đăng xuất mọi app |
| Xác minh 2 bước | Mật khẩu kèm mã trên điện thoại, 8 mã dự phòng |
| Kiểm tra bảo mật | Tự kiểm HTTPS, `APP_DEBUG`, `/cai-dat` còn mở, file mật lộ ra ngoài... kèm cách sửa |

Các lớp bảo vệ có sẵn:

- **Chữ ký từng lượt gọi**: mỗi máy khách một khóa riêng (ECDSA P-256). Token bị lộ không dùng được ở máy khác, gói tin chép lại bị từ chối. Cách ký ở [docs/API.md](docs/API.md).
- **Mật khẩu** lưu bằng bcrypt, token lưu dạng băm SHA-256. Không xem lại được, kể cả bạn.
- **Tên khách, ghi chú, tên máy, khóa xác minh 2 bước** mã hóa AES-256-GCM trong database. Lộ bản sao database thì không đọc được các cột này. Tên đăng nhập, gói, ngày hết hạn không mã hóa vì máy chủ cần tìm theo chúng.
- **IP trong nhật ký** xóa sau 7 ngày (`ip_days` trong `config/shoppe.php`).
- **Nhật ký quản trị**: mọi thay đổi trên trang này được ghi lại, xem ở Nhật ký, lọc **Trang quản trị**.

Không có hệ thống nào chống được mọi kiểu tấn công. Những điều máy chủ không tự lo được:

- Người vào được tài khoản hosting của bạn đọc được cả database lẫn file khóa. Đặt mật khẩu mạnh và bật xác minh 2 bước cho hosting, tên miền, email, GitHub.
- Khách có gói còn hạn lấy được ảnh, video của kho, vì app của họ cần tải về để đăng.
- Dội lượt gọi số lượng lớn từ nhiều nơi phải chặn ở tầng mạng. Cần thì đặt tên miền sau Cloudflare, máy chủ đã nhận đúng IP khách khi đi qua đó.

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
- **Hệ thống**: câu liên hệ hiện trong app, thông báo cho khách, bản mới của app, bắt buộc lên bản.
- **Hệ thống → Thông báo cho khách** (app từ 0.21.0): tối đa 10 thông báo, gửi mọi khách hoặc theo gói, có ngày tự ẩn. App hiện thành dải trên cùng cửa sổ, khách bấm **Đã đọc** thì ẩn trên máy đó. Sửa nội dung thì khách thấy lại.

### Lượt đăng và số shop

Từ app 0.21.0, trước mỗi lượt đăng app khai shop Shopee sắp đăng cho máy chủ, sau đó báo lại kết quả.

- **Số shop của gói do máy chủ giữ**, tính chung mọi máy của khách. Shop vượt gói không đăng được. Khách đổi shop thì mở khách đó trong **Tài khoản**, tab **Shop**, xóa shop cũ.
- App gửi kèm mã shop khi lấy ảnh kho; máy chủ chỉ đưa link cho shop đã khai và còn trong gói. Khi mọi máy ở mục **Máy khách** đã lên app 0.21.0, bật **Quản lý API → Chống tấn công → Chỉ đưa ảnh kho cho shop được đăng**: lúc đó app bị sửa để bỏ bước khai shop cũng không lấy được ảnh kho.
- Thêm, sửa, ẩn sản phẩm hay đổi đợt thì app khách (từ 0.22.0) hiện dải "Kho có sản phẩm mới" kèm nút **Đồng bộ ngay** trong vòng 30 phút; khách tự bấm, app không tự đồng bộ.
- Danh sách **Sản phẩm** có cột **Đã đăng 30 ngày**; cửa sổ sản phẩm có tab **Lượt đăng** (khách nào đăng lên shop nào).
- Mục **Lượt đăng**: sản phẩm kho được đăng nhiều nhất, khách đăng nhiều nhất, và tab **Khách không đăng** liệt kê khách còn hạn mà không đăng gì, để hỏi thăm trước khi họ hết hạn.
- Gói Thường: mỗi khách nhận 1 bộ tên và 9 ảnh khác nhau trong kho, cố định theo tài khoản, để các shop gói Thường không đăng trùng hệt nhau.

### Doanh thu và tự gia hạn bằng chuyển khoản

Mục **Doanh thu**: mỗi lần gia hạn được ghi lại kèm số tiền, cộng theo tháng, tách phần khách tự chuyển khoản và phần bạn gia hạn tay. Gia hạn tay ở cửa sổ khách, tab **Gia hạn**: chọn số tháng, số tiền tự điền theo bảng giá, sửa được.

Cho khách tự gia hạn (cần tài khoản [SePay](https://my.sepay.vn), gói miễn phí đủ dùng cho ít giao dịch):

1. **Doanh thu → Cài đặt thanh toán**: chọn ngân hàng, số tài khoản, tên chủ tài khoản, tiền tố mã khách (mặc định `GH`), điền bảng giá từng gói. Bấm **Lưu**, máy chủ tạo khóa webhook.
2. Trên SePay: thêm tài khoản ngân hàng; đặt **Cấu trúc mã thanh toán** tiền tố giống ở bước 1; thêm **Webhook** sự kiện *Có tiền vào*, địa chỉ `https://api.tenmien.vn/v1/pay/sepay`, xác thực **API Key** dán khóa ở bước 1, kiểu nội dung `application/json`.
3. Tích **Cho khách tự gia hạn** rồi lưu. App của khách (từ 0.21.0) hiện số tài khoản, nội dung kiểu `GH15` và bảng giá trong hộp thoại Tài khoản. Tab Gia hạn của từng khách có mã VietQR theo từng mức giá để gửi qua Zalo.
4. **Chuyển thử** một khoản nhỏ đúng giá với nội dung có mã của một tài khoản thử, rồi xem tab **Chuyển khoản**. Quét thử mã VietQR bằng app ngân hàng của bạn trước khi gửi khách.

- Tiền về đúng mã khách và đúng một mức trong bảng giá thì tự cộng tháng ngay, app khách thấy trong vòng 30 phút hoặc khi bấm **Kiểm tra lại**.
- Sai số tiền, thiếu mã, mã không có khách: nằm ở tab **Chuyển khoản**, lọc **Cần xử lý**. Bấm **Gia hạn**, gõ tên đăng nhập của khách và số tháng; hoặc **Bỏ qua** nếu không phải tiền gia hạn.
- SePay gửi lại cùng một giao dịch thì không cộng hai lần. Khóa webhook sai thì bị từ chối, gọi sai nhiều lần thì IP bị tự chặn. Nghi lộ khóa thì bấm **Đổi khóa** và dán khóa mới vào SePay.
- Bấm nhầm **Bỏ qua** thì **Khôi phục** ở tab Đã bỏ qua. Gia hạn nhầm thì bấm **Hủy lần này** ở lịch sử gia hạn của khách, chỉ hủy được lần gần nhất.
- Xóa khách thì doanh thu cũ vẫn giữ.

### Bán lẻ trên Zalo Mini App

Phần riêng cho người mua lẻ, tách khỏi App Shoppe: API ở `/v1/store`, tiền không tính vào mục Doanh thu mà có tab Doanh thu riêng. Mã Mini App và cách tải lên Zalo nằm ở repo riêng [zalo-app-mini](https://github.com/alohabeauty36-bot/zalo-app-mini); hợp đồng API ở [docs/ZALO_MINI_APP.md](docs/ZALO_MINI_APP.md).

1. **Bán lẻ → Sản phẩm**: bấm vào sản phẩm, điền giá và tồn kho. Để trống giá là không bán lẻ. Sản phẩm phải có tên, mô tả và đang tích **Đang bán**; thiếu thì danh sách ghi **Khách chưa thấy** kèm lý do. Tab **Bán lẻ** trong cửa sổ sản phẩm của Kho hàng sửa cùng một giá.
   Sản phẩm thêm từ đây được tích sẵn **Chỉ bán trên Mini App** nên không gửi cho khách dùng App Shoppe. Bỏ tích thì hàng nằm ở cả hai nơi.
   **Giá khuyến mãi** có thể kèm ngày kết thúc; hết ngày thì tự về giá gốc. Đang sửa giá mà có đơn mới, tồn kho vẫn trừ đúng.
   **Bán theo phân loại, combo**: tích ô này để bán 1 hộp, 2 hộp, 3 hộp... trong cùng một sản phẩm, tối đa 20 loại. Mỗi loại có giá, giá khuyến mãi và tồn kho riêng, không trừ qua lại: còn 10 hộp mà bán cả combo 1 và 2 hộp thì tự chia số cho từng loại. Đơn, phiếu giao, tin Telegram và doanh thu ghi rõ loại. Xóa một loại rồi mới hủy đơn cũ của loại đó thì kho không tự cộng, lịch sử đơn có nhắc.
2. **Bán lẻ → Cài đặt cửa hàng** (chia thành các phần Chung, Giao hàng, Ưu đãi, Vòng quay, Điểm và hạng, Nhận tiền, Báo tin; một nút Lưu cho tất cả): điền tên, số điện thoại, phí giao hàng, tài khoản nhận tiền, rồi sang menu **Zalo Mini App → Kết nối** làm theo mục **Nối Zalo**. Tích **Mở cửa hàng** khi đã đủ. **Link logo** không bắt buộc: dán link ảnh trên Drive đã chia sẻ cho Bất kỳ ai có đường liên kết, logo hiện cạnh tên cửa hàng ở đầu trang chủ Mini App.
3. Đơn mới nằm ở **Bán lẻ → Đơn hàng → Chờ xác nhận**. Nhân viên gọi khách, bấm **Xác nhận đơn**, **Gửi hàng** (kèm mã vận đơn), **Đã giao xong**. Đơn không lùi trạng thái được.
4. Chưa nối SePay thì tiền không tự xác nhận. Chuyển khoản: thấy khoản tiền có nội dung `DH...` trong app ngân hàng rồi bấm **Đã nhận tiền**. Trả khi nhận hàng: bấm khi đã thu được tiền.
5. **Bán lẻ → Banner**: ảnh chạy ở trang chủ Mini App, bật tối đa 10. Dùng ảnh ngang 1080 x 480; ảnh trên Google Drive phải chia sẻ cho **Bất kỳ ai có đường liên kết**. Bấm vào banner mở được một sản phẩm, một danh mục hoặc màn hình Điểm.
6. **Bán lẻ → Danh mục**: thêm, sửa, xóa, xếp thứ tự thanh chọn loại hàng ở trang chủ Mini App. Xếp sản phẩm vào danh mục ở ô **Danh mục trên Mini App**, cạnh giá bán lẻ, có cả trong form **Thêm sản phẩm**; chọn **+ Thêm danh mục mới** để tạo ngay tại đó. Danh mục chưa có sản phẩm nào khách thấy thì Mini App chưa hiện; sản phẩm chưa xếp nằm ở mục Khác. Danh mục này tách khỏi **Dòng sản phẩm** của App Shoppe, đổi ở đây không ảnh hưởng việc đăng Shopee.

**Thử trên máy khi chưa có Zalo.** Mở trang quản trị bằng địa chỉ trên máy (`http://127.0.0.1:8000/quan-tri`, `localhost` hoặc tên miền `.test`), vào **Zalo Mini App → Đăng nhập thử trên máy**, bấm **Tạo access token thử** rồi dán vào `chay-local.bat` của Mini App. Token đi qua cùng API đăng nhập như token thật; chỉ bước hỏi Zalo được bỏ. Mỗi token là một khách mới. Trên hosting không có nút này và token thử bị từ chối.

**Đơn từ Zalo hay từ Web.** Mỗi đơn có nhãn **Zalo** hoặc **Web** ở danh sách, trong cửa sổ đơn, tin Telegram và file Excel; ô chọn cạnh ô tìm lọc theo nguồn. Tab Khách hàng cũng có nhãn và ô lọc này, kèm loại khách: tài khoản Zalo, tài khoản web, đã nối cả hai, hoặc mua trên web không tài khoản. Đơn có trước khi mở website đều ghi Zalo. Cách nối website: menu **Website → Kết nối**; API ở [docs/WEBSITE.md](docs/WEBSITE.md).

**Giao diện website.** Menu **Website** đổi được tên thương hiệu, logo, biểu tượng, màu, dòng thông báo, liên hệ, mạng xã hội, thông tin người bán, tiêu đề và mô tả trên Google; ẩn hiện, đổi chỗ từng phần ở trang chủ. Chỉ áp dụng cho website, không đổi Mini App. Lưu xong, khách mở lại web là thấy; tiêu đề, mô tả trên Google, ảnh chia sẻ và biểu tượng đổi ở lần xuất web kế tiếp.

**Xử lý đơn.** Mở một đơn để in phiếu giao, sửa người nhận (trước khi gửi hàng), ghi mã vận đơn, ghi chú nội bộ, xem ai đã đổi gì lúc nào. Hủy đơn phải chọn lý do, khách thấy lý do này. Đơn đã giao mà khách trả thì bấm **Khách trả hàng**, chọn có cho hàng về kho hay không.

**Xử lý nhiều đơn một lúc.** Ở danh sách đơn, tích các đơn cần làm (ô ở đầu bảng chọn cả trang), rồi bấm **In phiếu giao** hoặc **Xác nhận**. Mỗi phiếu in ra một trang. Trước khi xác nhận, cửa sổ hỏi lại báo có bao nhiêu đơn chưa nhận được tiền. Đơn khách vừa hủy thì được bỏ qua và báo lý do.

**Nhắn Zalo cho khách.** Khách nhận tin khi đơn được xác nhận và khi hàng gửi đi, theo số điện thoại trong đơn. Mặc định tắt, chưa điền thì không gửi gì. Tin có phí: Zalo OA phải ở gói Tăng trưởng hoặc Toàn diện, và mỗi tin trừ tiền trong tài khoản ZBS; xem giá ở [zalo.solutions/oa/pricing](https://zalo.solutions/oa/pricing). Làm theo **Cách nối** ở **Zalo Mini App → Nhắn tin**, bấm **Kiểm tra mẫu tin**, rồi đặt thử một đơn bằng số của bạn. Lịch sử đơn ghi tin đã gửi hay lý do không gửi được. Gửi hỏng thì đơn vẫn đổi trạng thái bình thường, máy chủ không tự gửi lại.

**Phí giao.** Ở **Cài đặt cửa hàng**: mức chung, mức miễn phí theo tiền hàng, và phí theo tỉnh thành: gom các tỉnh thành cùng phí vào một khu vực, khách chọn tỉnh thành là Mini App tự tính. Khu vực đặt từ bản trước chưa có tỉnh thành thì khách vẫn tự chọn khu vực, tới khi bạn chọn tỉnh thành cho mọi khu vực rồi lưu. Mini App bản cũ vẫn để khách tự chọn khu vực, bản cũ hơn nữa tính theo mức chung.

**Ưu đãi đơn đầu tiên.** Ở **Cài đặt cửa hàng → Ưu đãi đơn đầu tiên**: điền số tiền giảm và đơn tối thiểu, bỏ trống số tiền giảm là tắt. Máy chủ tự trừ vào đơn đầu tiên của mỗi tài khoản Zalo, trong đơn ghi là "Ưu đãi đơn đầu tiên". Đơn hủy trước khi giao thì khách vẫn còn ưu đãi; khách trả hàng thì không. Một người dùng nhiều tài khoản Zalo thì mỗi tài khoản được một lần, nên nhân viên để ý khi gọi xác nhận.

**Mã giảm giá.** Tab **Mã giảm giá** của Bán lẻ: đặt mã, số tiền giảm, đơn tối thiểu, ngày hết hạn, tổng số lượt và số lượt mỗi khách. Tích **Hiện cho mọi khách** thì khách thấy mã ở trang chủ và khi đặt hàng; bỏ tích thì khách phải gõ mã, dùng cho livestream hoặc gửi riêng. Mỗi đơn dùng một thứ: mã giảm giá, quà đổi điểm hoặc ưu đãi đơn đầu tiên. Hủy đơn thì trả lại lượt.

**Quà cảm ơn mua lại.** Ở **Cài đặt cửa hàng**: đơn giao xong thì khách tự có một mã giảm giá riêng cho đơn sau, mặc định dùng trong 30 ngày. Bỏ trống số tiền giảm là không tặng. Khách trả hàng hoặc được hoàn tiền thì mã chưa dùng bị thu lại.

**Vòng quay trúng mã giảm giá.** Ở **Cài đặt cửa hàng**, mặc định tắt. Mỗi đơn đã giao được quay một lượt trong 14 ngày, lượt nào cũng trúng. Cửa hàng đặt từ 2 đến 6 giải: số tiền giảm, đơn tối thiểu, tỉ lệ trúng, tổng tỉ lệ phải là 100%. Mini App ghi rõ tỉ lệ cho khách. Tổng tiền các mã trúng trong tháng gần chạm **Mức chi mỗi tháng** thì vòng quay tự ẩn tới tháng sau. Lúc vòng quay mở thì mã trúng thay cho quà cảm ơn. Quay trúng thưởng có thể là khuyến mại may rủi phải đăng ký trước, nên hỏi Sở Công Thương rồi mới bật.

**Giới thiệu bạn bè.** Ở **Cài đặt cửa hàng**: khách đã nhận ít nhất một đơn thì gửi được link giới thiệu, link chia sẻ sản phẩm của khách đó cũng được tính. Bạn mới đặt đơn đầu tiên, đơn đã giao và đã thu tiền thì cả hai được cộng điểm; trả hàng thì điểm tự trừ lại. Trùng tài khoản Zalo hoặc số điện thoại thì không tính. Người dùng nhiều số điện thoại vẫn lách được, nên để ý địa chỉ khi gọi xác nhận; lịch sử đơn có ghi đơn nào do bạn bè giới thiệu.

**Hạng thành viên.** Ở **Cài đặt cửa hàng**: hạng Bạc và Vàng theo tiền hàng đã mua, mỗi hạng được cộng thêm phần trăm điểm cho các đơn sau.

**Số đã bán, số còn lại.** Mini App ghi "Đã bán" khi món đã bán từ 10 trở lên, tính từ đơn đã xác nhận, cập nhật 10 phút một lần. "Chỉ còn" hiện khi tồn kho không quá mức **Báo sắp hết khi còn** và không quá 10. Cả hai là số thật, không chỉnh tay được.

**Kệ ở trang chủ Mini App.** **Đang giảm giá** gồm các món có giá khuyến mãi, món có ngày kết thúc thì ghi còn mấy ngày. **Bán chạy** tự tính từ đơn đã xác nhận trong 90 ngày gần đây, cập nhật 10 phút một lần, có từ 3 món trở lên mới hiện. Món hết hàng không nằm ở hai kệ này.

**Đơn chuyển khoản không có tiền.** Đặt **Tự hủy đơn chờ chuyển khoản sau (giờ)** để đơn mới quá giờ tự hủy và trả hàng về kho. Mặc định tắt. Có nối SePay mà khách chuyển sai số tiền thì đơn không tự hủy, tới khi bạn xử lý khoản đó ở **Doanh thu → Chuyển khoản → Cần xử lý**; bấm **Bỏ qua** thì đơn lại tính giờ như thường. Không cần Cron Job: máy chủ kiểm tra khi có người mở cửa hàng hay trang quản trị.

**Mã đơn.** Dạng `DH2612284731`: `DH`, ngày đặt 28/12/26, rồi 4 số ngẫu nhiên, nên nhìn mã không đoán được cửa hàng có bao nhiêu đơn. Ô tìm đơn nhận cả mã đầy đủ, 4 số cuối hoặc số điện thoại người nhận. Đơn đặt trước khi có dạng này giữ mã cũ như `DH12`.

**Tự xác nhận chuyển khoản qua SePay.** Tích **Tự xác nhận khi tiền về** ở **Cài đặt cửa hàng** rồi làm theo phần **Cách nối SePay** ngay bên dưới. Dùng chung webhook với phần gia hạn; trên SePay thêm tiền tố `DH`, hậu tố là số dài từ 1 đến 15 ký tự vào Cấu trúc mã thanh toán. Đúng mã đơn và đúng số tiền thì đơn chuyển thành Đã thu tiền. Không khớp thì khoản nằm ở **Doanh thu → Chuyển khoản → Cần xử lý**, bấm **Đơn bán lẻ** để ghi vào đúng đơn. Tổng quan hiện số khoản chờ xử lý, và có Telegram thì nhận tin ngay khi khoản đó về.

**Báo đơn mới.** Số đơn chờ hiện ở menu, ở Tổng quan và trên tên thẻ trình duyệt. Muốn nhận trên điện thoại thì điền Bot token Telegram ở **Cài đặt cửa hàng**, bấm **Kiểm tra Telegram**. Tin không có tên, số điện thoại khách. Máy chủ không gọi được `api.telegram.org` thì không nhận được tin, đơn hàng vẫn chạy bình thường.

**Doanh thu bán lẻ.** Tab **Doanh thu** của Bán lẻ: theo ngày hoặc tháng, hàng bán chạy, tiền chưa thu của đơn đã giao, tải file Excel. Tính theo ngày nhận tiền; đơn thu tiền trước khi có phần này lấy ngày sửa đơn lần cuối.

**Nhân viên.** Tạo tài khoản gói **Quản trị**, chọn **Nhân viên, chỉ các việc được tích**: Đơn hàng, Hàng bán lẻ, Kho hàng, Doanh thu bán lẻ. Nhân viên không thấy khách App Shoppe, cài đặt, tài khoản nhận tiền, không xóa được sản phẩm và không đăng nhập được vào app Windows.

**Khách tự hủy đơn.** Khách hủy được trong Mini App khi đơn còn **Chờ xác nhận**, phải chọn lý do. Hàng, quà, điểm và ưu đãi đơn đầu tiên tự trả lại; có Telegram thì cửa hàng nhận tin. Bấm **Xác nhận đơn** rồi thì khách phải nhắn hoặc gọi cửa hàng. Đơn đã thu tiền mà khách hủy: Tổng quan báo **đơn đã hủy, chưa hoàn tiền khách**, tự chuyển trả rồi mở đơn bấm **Đã hoàn tiền**. Khách chuyển khoản sau khi hủy thì khoản đó nằm ở **Doanh thu → Chuyển khoản → Cần xử lý** nếu có nối SePay. Muốn tắt thì vào **Quản lý API**, tắt **Khách tự hủy đơn**.

Hủy đơn thì hàng tự trả về tồn kho, trừ khi bỏ tích. Hoàn tiền phải tự chuyển, trang quản trị chỉ ghi lại. Zalo không nhận được kết quả thì trang này báo để cập nhật tay ở trang quản lý Mini App.

**Tích điểm.** Bật ở **Cài đặt cửa hàng → Số tiền được 1 điểm**; đổi mức chỉ áp dụng cho đơn mới. Khách được cộng điểm khi đơn đã giao và đã thu tiền, tính trên tiền hàng, không tính phí giao. Quà và voucher khách đổi được đặt ở tab **Quà đổi điểm**, mỗi đơn đổi một món. Đơn có quà thì trong đơn ghi tên quà để đóng gói kèm. Hủy đơn hoặc hoàn tiền thì điểm tự tính lại; quà chỉ tự trả về kho khi hủy đơn.

**Đánh giá.** Khách có đơn **Đã giao** chấm được 1 đến 5 sao và viết bình luận trên Mini App, không gửi được ảnh. Mỗi khách một đánh giá cho mỗi sản phẩm, sửa lại được. Đánh giá hiện ngay, kèm tên đã che như `L***n`. Tab **Đánh giá** của Bán lẻ có lọc từ 3 sao trở xuống, bấm vào để xem đơn. Chỉ ẩn đánh giá vi phạm pháp luật hoặc trái đạo đức xã hội và phải chọn lý do, khách thấy lý do này: khoản 3 Điều 10 Luật Bảo vệ quyền lợi người tiêu dùng 2023 cấm ngăn hiển thị đánh giá trong trường hợp khác. Nhân viên có quyền **Đơn hàng** xem và ẩn được. Khách trả hàng thì đánh giá vẫn giữ.

**Nội dung riêng cho website.** Mở sản phẩm, tab **Bán lẻ**, phần **Nội dung website** có đường dẫn và mô tả riêng, phần **Câu hỏi thường gặp** có các câu hỏi, trả lời. Mô tả riêng bỏ trống thì web dùng mô tả của bộ 1. Lưu xong thì xuất lại web.

**Đường dẫn trên website.** Mỗi sản phẩm, danh mục, bài viết có ô **Đường dẫn trên website**, ví dụ `tra-dinh-lang` là trang `tenmien.vn/tra-dinh-lang.html`. Gõ có dấu cũng được, bỏ trống thì tự đặt. Trùng mục khác hoặc trang có sẵn thì báo ngay. Đổi xong thì xuất lại web; link cũ tự chuyển sang link mới.

**Tin tức.** Tab **Tin tức** của Bán lẻ là chỗ viết bài cho trang Tin tức trên Mini App, chia ba mục: Cỏ cây, Bài thuốc dân gian, Sức khỏe. Chỉ chủ thấy tab này. Bấm **Viết bài**, gõ như bình thường, để một dòng trống là sang đoạn mới; nút **Thêm tiêu đề mục**, **Thêm ý**, **Thêm ảnh** chèn dòng mẫu, **Xem thử** để xem trước. Chưa tích **Đăng lên Mini App** thì là bản nháp. Bài mới nhất hiện thành dải ở trang chủ Mini App, bài không có ảnh bìa thì app tự vẽ hình của mục; chưa có bài nào thì ẩn cả trang. Cuối mỗi bài Mini App tự ghi bài để tham khảo, không thay lời khuyên của bác sĩ. Không nhắc sản phẩm của cửa hàng trong bài nói về chữa bệnh: trà, bánh là thực phẩm, viết như thuốc là vi phạm quy định quảng cáo.

**Thảo mộc trong sản phẩm.** Viết bài ở mục Cỏ cây, điền **Tên cây** (tên ngắn trên thẻ), rồi vào **Bán lẻ → Sản phẩm**, bấm sản phẩm và tích các bài ở phần **Thảo mộc trong sản phẩm**, tối đa 12. Khách thấy theo thứ tự bạn tích, đọc bài ngay trên trang sản phẩm. Muốn đổi thứ tự thì bỏ tích rồi tích lại. Chỉ chọn được bài mục Cỏ cây, và chỉ nên gắn bài nói về hình dáng, nơi mọc, mùi vị, cách pha: công dụng chữa bệnh đặt cạnh nút mua là quảng cáo thực phẩm như thuốc. Chưa tích bài nào thì Mini App ẩn mục này.

**Khách hàng.** Tab **Khách hàng** có số đơn, tiền đã mua, điểm còn lại; bấm vào khách để xem lịch sử mua. Tìm bằng mã đơn hoặc số điện thoại, phải gõ đủ số vì số lưu mã hóa. Tên cũng lưu mã hóa nên không tìm được.

**Khách thân thiết.** Trong tab **Khách hàng**, mục **Khách thân thiết** là khách có từ 2 đơn đã giao và đã thu tiền, xếp theo tiền hàng đã mua; mục **Lâu chưa quay lại** là khách từng mua mà 60 ngày chưa đặt đơn mới. Bấm vào khách rồi chọn **Nhắn cảm ơn** hoặc **Tặng voucher** (chỉ chủ thấy hai nút này). Nút **Tặng voucher** chỉ có khi khách đã đồng ý nhận tin ưu đãi, xem mục dưới. Tặng voucher thì máy chủ tạo mã `TRIAN...` chỉ khách đó dùng được, một lần, và mã hiện ngay trong Mini App của khách. Phần mềm soạn sẵn tin, bấm **Chép tin và mở Zalo** rồi dán vào khung chat; tin gửi từ Zalo của bạn nên không mất phí, và phần mềm không tự gửi. Cột **Nhắn gần nhất** ghi ngày soạn tin và voucher đã dùng chưa. Khách nhắn Dừng hoặc nói không muốn nhận tin thì bấm **Khách không muốn nhận tin** ngay, sau đó không soạn tin cho khách này được nữa. Đánh dấu nhầm thì bấm **Bỏ đánh dấu nhầm**.

**Khách đồng ý nhận tin ưu đãi.** Mini App có ô **Nhận tin ưu đãi qua Zalo** ở màn hình Đặt hàng, không tích sẵn, không tích vẫn mua bình thường. Khách đã có đơn thì bật, tắt được ở mục **Tài khoản**. Khách đã đồng ý nằm ở mục **Đồng ý nhận ưu đãi** của tab Khách hàng. Khách cũ chưa được hỏi thì coi là chưa đồng ý, chưa tặng voucher được. Mỗi khách nhận tối đa 2 voucher một tháng, đúng số đã ghi trong chính sách bảo mật; đổi số này thì sửa cả `StoreCare::OFFERS_PER_MONTH` và `tinUuDai` trong `src/features/store/policies.ts` bên `zalo-app-mini`. Khách tự tắt thì chỉ khách bật lại được. Cần Mini App bản mới: khách dùng bản cũ chưa thấy ô này.

**Khách yêu cầu xóa dữ liệu.** Chính sách bảo mật hẹn trả lời trong 2 ngày làm việc và xóa xong trong 20 ngày. Hỏi khách một mã đơn hoặc số điện thoại đã đặt, tìm ở tab **Khách hàng**, mở khách rồi bấm **Xóa dữ liệu khách** (chỉ chủ thấy nút này). Khách còn đơn chưa giao, chưa thu tiền hoặc chưa hoàn tiền thì phải xử lý xong trước. Xóa rồi không lấy lại được.

| Dữ liệu | Khi bấm xóa |
|---|---|
| Liên kết với tài khoản Zalo, điểm, đánh giá sản phẩm, ghi chú của khách, ghi chú nội bộ | Xóa ngay, điểm sao của sản phẩm tính lại. Khách mua lại thì là khách mới, có lại ưu đãi đơn đầu tiên |
| Tên, số điện thoại, địa chỉ ở đơn hủy khi chưa giao, chưa thu tiền | Xóa ngay |
| Tên, số điện thoại, địa chỉ ở đơn đã bán | Ẩn khỏi mọi danh sách và file Excel, giữ đủ 3 năm từ ngày đặt theo luật rồi tự xóa. Trong thời gian đó chủ xem lại được trong đơn, mỗi lần xem ghi vào lịch sử đơn |
| Mã đơn, sản phẩm, số tiền, ngày | Giữ lại cho kế toán, thuế và báo cáo doanh thu |

Máy chủ không xóa được bản đã ra ngoài: file Excel đã tải, phiếu giao đã in, tin nhắn Zalo OA, hóa đơn, và bản sao lưu database. Khôi phục database từ bản sao lưu cũ thì xóa lại các khách đã yêu cầu sau ngày sao lưu.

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
- Không ghi mật khẩu, token, nội dung gửi lên. Lượt gọi của chính trang quản trị chỉ ghi khi lỗi hoặc khi thay đổi dữ liệu, chỉ gồm tên ô đã sửa.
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

### Kho VIP: ảnh, video chỉ khách VIP lấy được

Thư mục kho thường mở bằng link nên người rành kỹ thuật có thể dò ra hết ảnh trong đó. Ảnh, video dành riêng cho VIP thì để ở **thư mục VIP gốc riêng tư**: chỉ máy chủ đọc được, khách VIP tải qua máy chủ, không ai có link Drive.

1. Trên Drive, tạo thư mục VIP gốc **nằm ngoài** thư mục kho thường (nằm trong thì bị mở theo link của thư mục cha). Trong đó mỗi sản phẩm một thư mục **cùng tên** với thư mục ở kho thường, ví dụ `tra-dinh-lang`, bên trong chia `anh-dai-dien`, `anh-san-pham`, `video` như kho thường. Thư mục nào không cần thì bỏ.
2. Trên Google Cloud, cùng dự án có khóa Google: **IAM & Admin → Service Accounts → Create service account**, không cần cấp vai trò. Vào tài khoản vừa tạo → **Keys → Add key → Create new key → JSON**, tải file về.
3. `/quan-tri` → **Hệ thống → Google Drive** → **Tải file JSON lên**. File được mã hóa trong database bằng `storage/app/khoa-ma-hoa.php`. Xóa file JSON trên máy bạn hoặc cất kỹ.
4. Trên Drive, chia sẻ thư mục VIP gốc cho email của tài khoản dịch vụ (hiện ngay trên trang), quyền **Người xem**. **Quyền truy cập chung** để **Bị hạn chế**.
5. Dán link thư mục VIP gốc, **Lưu thư mục**, bấm **Kiểm tra kho VIP**: trang báo đọc được bao nhiêu thư mục sản phẩm, và cảnh báo nếu thư mục lỡ để mở bằng link.
6. Mở từng sản phẩm bấm **Đọc lại thư mục**. Cột **Thêm cho VIP** ở tab **Ảnh và video** cho biết số file VIP.

Gói nào nhận kho VIP: mục **Gói**, dòng **Ảnh, video kho VIP**. Khách cần app từ bản 0.23.0, app cũ hơn chỉ nhận ảnh thường.

Mọi file VIP khách tải đều đi qua hosting nên tốn băng thông, video càng nặng càng tốn. Xem dung lượng đã dùng trong trang quản lý hosting; hết băng thông thì nâng gói hosting hoặc bớt video VIP.

## API quản trị

Trang `/quan-tri` dùng các API này. Đăng nhập lấy token, gửi kèm `Authorization: Bearer <token>`. Phiên tự thoát khi để không 120 phút, dài nhất 12 giờ. Token của app không dùng được ở đây và ngược lại. Lỗi trả về cùng dạng với docs/API.md, dữ liệu gửi sai thì mã 422 `INVALID_INPUT`.

| API (dưới `/v1/admin`) | Việc |
|---|---|
| `POST /login`, `POST /logout` | Đăng nhập, đăng xuất. Bật xác minh 2 bước thì trả 401 `OTP_REQUIRED`, gửi lại kèm `otp` |
| `PUT /settings/google` | Kho VIP: `{"service_account": "<nội dung file JSON>", "vip_folder": "<link thư mục>"}`, gửi `service_account` rỗng để gỡ |
| `POST /settings/google/check` | Thử đọc thư mục VIP gốc: email, các thư mục sản phẩm, `link_open` |
| `GET`, `PUT /apis` | Danh sách API; sửa một API: `{"key": "GET v1/products", "enabled": true, "limit": 60, "message": ""}` |
| `GET`, `PUT /security` | Cài đặt chống tấn công, kèm IP bị chặn, phiên đăng nhập, kết quả kiểm tra |
| `POST /security/blocks`, `DELETE /security/blocks/{id}` | Chặn: `{"ip", "reason", "minutes"}`, `minutes` là `null` thì chặn tới khi bỏ |
| `DELETE /security/sessions/{id}`, `DELETE /security/app-sessions` | Cho một phiên quản trị thoát, đăng xuất mọi app |
| `POST`, `PUT`, `DELETE /security/two-step` | Lấy khóa, bật, tắt xác minh 2 bước. Bật và tắt cần `otp` |
| `GET /accounts?q=&status=&page=` | Danh sách, kèm `counts`; `status`: `soon`, `expired`, `locked` |
| `POST /accounts` | Tạo: `username`, `password`, `plan`, `full_name`, `max_shops`, `max_devices`, `expires_at`, `note`, `permissions` (quyền nhân viên, `null` là toàn quyền). Gói `admin` cần `confirm_password` là mật khẩu của người đang gọi, kèm `otp` nếu bật xác minh 2 bước |
| `GET`, `PATCH`, `DELETE /accounts/{id}` | Xem (kèm máy, shop, lịch sử gia hạn, mã chuyển khoản), sửa, xóa. Khóa: `{"locked": true}`. Đặt mật khẩu cho tài khoản quản trị, nâng lên gói `admin` hoặc đổi `permissions` cũng cần `confirm_password` và `otp` |
| `POST /accounts/{id}/renew` | Gia hạn: `{"months": 3, "amount": 400000, "note": ""}`; thiếu `amount` thì lấy theo bảng giá |
| `DELETE /accounts/{id}/renewals/{lần}` | Hủy lần gia hạn gần nhất |
| `GET /revenue` | Doanh thu 12 tháng, các lần gia hạn gần đây, số khoản chuyển khoản cần xử lý |
| `GET /payments?q=&status=&page=` | Khoản SePay báo về; `status`: `applied`, `store`, `unmatched`, `ignored` |
| `POST /payments/{id}/apply`, `DELETE /payments/{id}` | Gia hạn từ khoản không khớp: `{"account_id", "months"}`; bỏ qua khoản đó |
| `POST /payments/{id}/restore`, `POST /payments/{id}/order` | Khôi phục khoản đã bỏ qua; ghi vào đơn bán lẻ: `{"order": "DH2612284731"}` |
| `GET /store/orders?q=&status=&source=&page=`, `GET`, `PATCH /store/orders/{id}` | Đơn bán lẻ; `source`: `zalo`, `web`; `status` có thêm `debt` là đã giao, chưa thu tiền |
| `GET /store/reviews?q=&status=&page=`, `PATCH /store/reviews/{id}` | Đánh giá của khách; `status`: `low` từ 3 sao trở xuống, `hidden`; ẩn: `{"hidden": true, "reason": "..."}` |
| `GET /store/articles?q=&status=&page=`, `POST`, `PUT`, `DELETE /store/articles/{id}` | Bài ở trang Tin tức; `status`: `on`, `draft`, hoặc mục `herb`, `remedy`, `health`. Lưu: `topic`, `title`, `plant` (tên cây), `summary`, `image`, `body`, `source`, `active` |
| `GET /store/articles/plants` | Bài mục Cỏ cây để gắn vào sản phẩm, gửi bằng `article_ids` ở `PUT /products/{id}/retail` |
| `POST /store/articles/preview` | Đổi `body` thành các khối như Mini App nhận, không lưu |
| `GET /store/customers?q=&status=&source=&page=` | Khách bán lẻ; `source`: khách từng đặt ở `zalo` hay `web`; `status`: `loyal` khách thân thiết, `away` lâu chưa quay lại, `agreed` đồng ý nhận tin ưu đãi |
| `POST /store/customers/contact` | Ghi một lần nhắn khách: `{"buyer", "kind": "thanks"}`, hoặc `"voucher"` kèm `discount`, `min_goods`, `days` để tạo mã tặng riêng, chỉ với khách đã đồng ý, tối đa 2 mã mỗi tháng; trả `coupon`. Không gửi tin |
| `POST /store/customers/stop` | Đánh dấu khách không muốn nhận tin: `{"buyer", "stopped": true}`; `false` là bỏ dấu đã đánh nhầm, không bỏ được lựa chọn khách tự tắt |
| `POST /store/customers/erase` | Xóa dữ liệu một khách theo yêu cầu: `{"buyer"}`; trả `orders`, `held` (số đơn còn giữ người nhận theo luật), `held_until` |
| `POST /store/orders/confirm` | Xác nhận nhiều đơn: `{"ids": [1, 2]}`; trả số đơn đã xác nhận và các đơn bỏ qua kèm lý do |
| `POST /store/zalo-messages` | Kiểm tra kết nối và mẫu tin Zalo, không gửi tin |
| `POST /backup` | Tải bản sao lưu: `{"backup_password", "password", "otp"}`; trả file zip |
| `GET /test-data?q=&status=&page=` | Người đã đặt hàng để chọn xóa dữ liệu test; `status`: `bank` có tiền về ngân hàng |
| `POST /test-data/delete` | Xóa hẳn đơn của những người đã chọn: `{"buyers": [], "orders", "restock", "password", "otp"}`; `orders` là tổng số đơn đang thấy, khác thì báo `ORDERS_CHANGED` |
| `POST /store/orders/{id}/receiver` | Người nhận của đơn đang giữ theo luật; ghi vào lịch sử đơn |
| `GET /store/waiting` | Số đơn chờ, hàng sắp hết |
| `GET /store/report?from=&to=`, `GET /store/report/orders?from=&to=` | Doanh thu bán lẻ, danh sách đơn để xuất Excel |
| `POST /store/telegram` | Tìm Chat ID, gửi tin thử |
| `GET`, `PUT /pay-settings`, `POST /pay-settings/key` | Cài đặt thanh toán, bảng giá; đổi khóa webhook |
| `DELETE /accounts/{id}/devices/{máy}` | Xóa máy cũ |
| `DELETE /accounts/{id}/shops/{shop}` | Xóa shop khách không dùng nữa, để đăng được shop khác |
| `GET /posts?q=&status=&days=&account=&product=&page=` | Lượt đăng app báo lại; `status`: `posted`, `exists`, `failed`; `days`: 1, 7, 30, 90 |
| `GET /posts/summary?days=` | Sản phẩm đăng nhiều, khách đăng nhiều, khách còn hạn không đăng gì |
| `GET`, `POST /batches`, `PATCH`, `DELETE /batches/{id}` | Đợt nội dung |
| `POST /batches/{id}/activate` | Chuyển mọi sản phẩm đã viết nội dung sang đợt này |
| `GET`, `POST /products`, `GET`, `PATCH`, `DELETE /products/{id}` | Sản phẩm; lọc danh sách bằng `status`: `ready`, `retail`, `missing`, `hidden` |
| `PUT /products/{id}/contents/{đợt}` | Thay các bộ tên, mô tả: `{"contents": [{"name", "description"}]}` |
| `PUT /products/{id}/media` | Thay link dán tay: `{"covers": [], "images": [], "videos": []}` |
| `POST /products/{id}/drive` | Đọc lại thư mục Google Drive |
| `GET`, `PUT /settings` | Liên hệ, bản mới của app, phiên bản tối thiểu, `app_form` (cấu hình form Shopee) |
| `PUT /plans` | Sửa gói: `{"offline_hours": 24, "plans": {"standard": {...}, "vip": {...}}}` |
| `GET /app-settings?scope=` | Cài đặt app của một tầng: `all`, `plan:vip`, `account:15` |
| `PUT /app-settings` | Thay cả tầng: `{"scope": "all", "items": {"post_brand": {"mode": "locked", "value": "..."}}}`; `mode`: `free`, `preset`, `locked`. Mục không gửi là theo tầng trên |
| `GET /logs?q=&status=&days=&account=&code=&page=` | Lượt gọi API; `status`: `error`, `client`, `slow`, `admin`; `days`: 1, 7, 30 |
| `GET /logs/summary?days=` | Tổng hợp theo khách, API, loại lỗi |
| `GET /server-errors`, `DELETE /server-errors/{id}` | Lỗi bên trong máy chủ, đánh dấu đã xử lý |
| `GET /log-files?name=` | Đọc file log trên hosting |
| `GET /devices?q=&status=&page=` | Mọi máy; `status`: `synced`, `waiting`, `unsupported`, `old_app`, `blocked` |

Hosting chặn `PUT`, `PATCH`, `DELETE` thì gửi `POST` kèm header `X-HTTP-Method-Override`.

Mức gốc của từng gói nằm trong `config/shoppe.php`, phần sửa ở trang quản trị đè lên. Danh sách cài đặt app nằm trong `config/app_settings.php`, danh sách API trong `config/api_catalog.php`, quyền nhân viên trong `config/admin_access.php`.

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
