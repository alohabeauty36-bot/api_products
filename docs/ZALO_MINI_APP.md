# Hướng dẫn API cho Zalo Mini App bán hàng

Đưa nguyên file này cho Claude ở dự án Mini App. File tự đủ, không cần mở repo máy chủ (`api_products`).

Các API ở đây **đã có** trên máy chủ và đã qua test. `src/services/api.ts` ở mục 4 đã chạy với máy chủ này trong Chromium. Bước đăng nhập và thanh toán chưa thử với Zalo thật. Tài liệu Zalo đọc ngày 24/12/2026.

## 1. Giao việc cho Claude

Mini App để **người mua lẻ** xem sản phẩm, đặt hàng, theo dõi đơn, tích điểm và đổi quà. Có hai cách thanh toán: trả tiền khi nhận hàng, hoặc chuyển khoản. Nhân viên cửa hàng xác nhận trong trang quản trị của máy chủ; cửa hàng có nối SePay thì tiền chuyển khoản được máy chủ tự xác nhận.

Quy tắc:

1. Không code thừa: không thêm thư viện, lớp hay màn hình ngoài mục 5. Không làm nút chưa có chức năng.
2. Chỉ gọi API ở mục 3. Không tự nghĩ ra API, trường dữ liệu hay mã lỗi. Thiếu thì dừng lại và hỏi.
3. Chép nguyên `src/services/api.ts` ở mục 4, mọi màn hình gọi máy chủ qua file đó.
4. Giao diện tiếng Việt, dùng `zmp-ui`. Mỗi màn hình có đủ trạng thái đang tải, trống và lỗi.
5. Tiền luôn do máy chủ tính. Điểm cũng vậy: hiện số máy chủ trả về, không tự tính. Tổng tiền trong giỏ chỉ để xem trước, sau khi đặt thì hiện `total` của đơn.
6. Không để khóa bí mật của Zalo App hay Checkout SDK trong Mini App. Không ghi token, địa chỉ, số điện thoại ra `console`.
7. Không gọi các API khác của máy chủ (`/auth/login`, `/me`, `/products`...). Chúng dành cho phần mềm App Shoppe, khác tài khoản và khác quyền.

## 2. Luồng mua hàng

1. Khách mở app, xem sản phẩm ngay, không phải đăng nhập.
2. Khách thêm vào giỏ. Giỏ chỉ nằm trên máy khách.
3. Khách bấm Đặt hàng, điền tên, số điện thoại, địa chỉ (chọn tỉnh thành, chọn xã phường, gõ số nhà) và chọn cách thanh toán.
4. `createOrder` gửi đơn. Khách chưa đăng nhập thì `api.ts` tự lấy mã truy cập Zalo và đăng nhập, khách không thấy gì.
5. Máy chủ tính tiền, trừ tồn kho, trả đơn có `checkout`.
6. `pay(order.checkout)` mở màn hình xác nhận của Zalo, đúng cách khách đã chọn.
7. Khách xong thì có sự kiện `PaymentDone`. Mini App mở chi tiết đơn và gọi `getOrder`.
8. Chọn chuyển khoản: trang chi tiết đơn hiện `bank` để khách chuyển tiền.
9. Nhân viên gọi xác nhận, thấy tiền về thì bấm Đã nhận tiền, hoặc máy chủ tự ghi nhận khi cửa hàng có nối SePay. Khách mở lại đơn sẽ thấy trạng thái mới.

Tiền chưa chắc đã về ngay sau bước 7. Đừng ghi "Thanh toán thành công" sau bước 7, hãy ghi "Đã đặt hàng, cửa hàng sẽ gọi xác nhận".

### Quan tâm Zalo OA và đăng nhập

- Mở app, xem hàng, thêm vào giỏ: không gọi API cần đăng nhập.
- Tab Tài khoản, màn hình Đơn mua, màn hình Điểm và phần đổi điểm ở màn hình đặt hàng hiện nút **Quan tâm Zalo OA**. Khách bấm thì gọi `followOA`, rồi `getUserInfo({ autoRequestPermission: true })` để lấy tên điền sẵn, sau đó mới gọi `getPoints`, `getOrders`. Khách không cho đọc tên vẫn đăng nhập.
- Khách từ chối quan tâm (mã lỗi `-201`) vẫn đặt hàng được, và xem được đơn sau khi đặt.
- Cần quyền Yêu cầu theo dõi Official Account và OA đã liên kết với ứng dụng Zalo.

### Thẻ khách hàng và điểm

Khách quét mã QR trên thẻ thì mở Mini App ở Trang chủ. Mọi thẻ dùng chung một mã, khách được nhận ra bằng tài khoản Zalo, nên Mini App không đọc mã thẻ. Mã QR in trên thẻ chứa link `https://zalo.me/s/<Mini App ID>/`.

- Đơn được cộng `points` điểm khi đã giao **và** đã thu tiền. Trước lúc đó ghi "Được N điểm khi hoàn tất đơn".
- Đổi điểm ngay trong màn hình đặt hàng: khách chọn tối đa một món trong `rewards`, gửi `reward_id`. Điểm trừ khi đặt đơn thành công. Không có bước đổi riêng hay ví voucher.
- `discount` lớn hơn 0 là voucher giảm tiền hàng, không giảm phí giao. `discount` bằng 0 là quà gửi kèm đơn.
- Đơn hủy hoặc hoàn tiền thì máy chủ trả lại điểm đã đổi. Điểm còn lại có thể âm nếu khách đã tiêu điểm của một đơn mà sau đó được hoàn tiền: hiện đúng số máy chủ trả.

## 3. API

Địa chỉ gốc: `https://api.tenmien.vn/v1` (thay bằng tên miền thật). JSON UTF-8, chỉ https. Tiền là số nguyên, đồng Việt Nam. Ngày giờ ISO 8601 có múi giờ.

| API | Hàm trong `api.ts` | Cần đăng nhập |
|---|---|---|
| `GET /store` | `getStore` | Không |
| `GET /store/products?page=` | `getProducts` | Không |
| `GET /store/products/{id}` | `getProduct` | Không |
| `GET /store/products/{id}/reviews?page=&stars=` | `getReviews`, mới nhất trước | Không |
| `GET /store/banners` | `getBanners` | Không |
| `GET /store/categories` | `getCategories` | Không |
| `GET /store/best-sellers` | `getBestSellers` | Không |
| `GET /store/articles?page=&topic=` | `getArticles`, mới đăng trước | Không |
| `GET /store/articles/{id}` | `getArticle` | Không |
| `GET /store/coupons` | `getCoupons` | Tùy: có phiên thì thêm mã tặng riêng |
| `GET /store/coupons/{code}` | `getCoupon`, khách gõ mã | Tùy |
| `POST /store/login` | `api.ts` tự gọi | Không |
| `GET /store/points` | `getPoints` | Có |
| `GET /store/referral` | `getReferral` | Có |
| `GET /store/wheel` | `getSpins` | Có |
| `GET /store/offers` | `getOffers` | Có |
| `POST /store/offers` | `setOffers` | Có |
| `POST /store/orders/{code}/spin` | `spin` | Có |
| `GET /store/reviews` | `getMyReviews` | Có |
| `POST /store/reviews` | `sendReview` | Có |
| `POST /store/orders` | `createOrder` | Có |
| `GET /store/orders?page=&status=` | `getOrders`, mới nhất trước | Có |
| `GET /store/orders/{code}` | `getOrder` | Có |
| `POST /store/orders/{code}/cancel` | `cancelOrder` | Có |
| `POST /store/link-code` | Chưa có màn hình. Mã nối tài khoản web với Zalo, xem [WEBSITE.md](WEBSITE.md) | Có |

Kiểu dữ liệu nằm cuối `api.ts`. Những điều cần biết thêm:

- Danh sách trả 20 mục mỗi trang. Trang chủ tải lần lượt mọi trang sản phẩm để xếp kệ và tìm kiếm.
- Banner: ảnh tỉ lệ 9:4, `link.type` là `product` (mã sản phẩm), `line` (tên danh mục), `points` hoặc `none`. Lỗi hay trống thì ẩn cả dải.
- Tin tức: cửa hàng tự viết ở trang quản trị. `topics` là các mục đang có bài, dùng vẽ thanh chọn. `blocks` là nội dung đã chia khối: `heading`, `text` (có thể có xuống dòng), `list`, `image`; gặp `type` lạ thì bỏ qua, không dùng `dangerouslySetInnerHTML`. Chưa có bài nào hoặc lỗi thì ẩn mọi lối vào. Cuối mỗi bài luôn có câu bài để tham khảo, không thay lời khuyên của bác sĩ. **Không gắn sản phẩm hay nút mua vào bài viết**: bài thuốc kèm món đang bán là quảng cáo thực phẩm như thuốc.
- Thảo mộc trong sản phẩm: `plants` của `getProduct` là các bài mục Cỏ cây cửa hàng chọn cho món đó, máy chủ không trả bài mục khác. Bấm vào thì đọc bài trong bảng phủ trên trang sản phẩm, đóng lại thì loại và số lượng đang chọn còn nguyên. Trống thì ẩn mục này.
- `status` của `GET /store/orders` là các trạng thái cách nhau dấu phẩy. `counts` là số đơn theo từng trạng thái, không phụ thuộc `status`.
- `image`, `images` đặt thẳng vào `<img>`. Ảnh lấy từ Google Drive có lúc không tải được, nên `image` trống hoặc lỗi thì hiện ảnh thay thế.
- `description` là chữ thường có xuống dòng: hiện bằng `white-space: pre-line`, không dùng `dangerouslySetInnerHTML`.
- Danh mục do cửa hàng tự đặt ở trang quản trị. `GET /store/categories` trả danh mục đang có sản phẩm, đúng thứ tự hiện trên menu. Tên không trùng nhau nên lọc sản phẩm bằng tên. Lỗi thì xếp menu theo sản phẩm đã tải.
- `product_line` là tên danh mục của sản phẩm, `""` là chưa xếp: để vào mục Khác, đứng cuối.
- Trường chữ không có dữ liệu là `""`, khi đó ẩn dòng đó.
- `logo` là link ảnh đặt thẳng vào `<img>`, đổi ở trang quản trị. Trống hoặc không tải được thì dùng logo đi kèm trong app (`src/logo.png`).
- `price` là giá khách trả. `old_price` khác `null` là món đang giảm: hiện thêm giá gốc gạch ngang.
- `variants` khác trống là món bán theo phân loại (combo 1 hộp, 2 hộp...): khách phải chọn một loại, mỗi loại có `price`, `old_price`, `sale_until`, `in_stock` riêng. `variant_name` là tên nhóm, ghi phía trên các lựa chọn, trống thì ghi "Phân loại". Loại hết hàng vẫn hiện nhưng không bấm được.
- Món có `variants` thì `price`, `old_price`, `sale_until` bên ngoài là của loại rẻ nhất còn hàng: ở danh sách ghi "Từ", nút thêm nhanh thì mở trang sản phẩm để chọn loại.
- `items[].variant_id` khi đặt hàng là `id` của loại khách chọn. Không gửi thì máy chủ bán loại rẻ nhất còn hàng. Loại đã bị xóa hoặc không đủ hàng thì lỗi `OUT_OF_STOCK`. Trong đơn, `name` đã có sẵn tên loại, ví dụ `Trà hoa cúc (2 Hộp)`.
- `rating` của sản phẩm là điểm trung bình và số đánh giá. `total` bằng 0 thì không hiện sao ở danh sách.
- Đánh giá chỉ có sao (1 đến 5) và bình luận tối đa 500 ký tự, không có ảnh. Chỉ tài khoản có đơn `done` chứa sản phẩm mới gửi được, mỗi tài khoản một đánh giá cho mỗi sản phẩm, gửi lại là sửa. Hiện ngay, không chờ duyệt.
- `name` của đánh giá là tên người nhận đã che (`L***n`), trống khi khách chọn ẩn tên. `comment` là chữ thường có xuống dòng, không dùng `dangerouslySetInnerHTML`.
- `GET /store/reviews` trả món khách đã nhận và còn bán. `review` là `null` khi chưa đánh giá. `hidden` là cửa hàng đã ẩn vì vi phạm: vẫn hiện cho chính khách đó, kèm `hidden_reason`.
- `sale_until` là lúc hết giảm giá, `null` là không giảm hoặc chưa định ngày.
- `GET /store/best-sellers` trả tối đa 10 món còn hàng, bán nhiều nhất trước, tính từ đơn cửa hàng đã xác nhận trong 90 ngày. Dưới 3 món hoặc lỗi thì ẩn kệ Bán chạy.
- Phí giao: tiền hàng sau khi trừ voucher đạt `free_ship_from` (lớn hơn 0) thì miễn phí. Không thì theo khu vực trong `shipping_zones` có tỉnh thành khách chọn, tỉnh thành không thuộc khu vực nào tính `shipping_fee`.
- `provinces` là mã các tỉnh thành của khu vực, cùng mã với `src/features/address/dia-gioi.json`. Khi đặt hàng gửi `province` là mã tỉnh thành khách chọn, máy chủ tự ra khu vực và ghi vào `zone` của đơn. Mọi khu vực đã có `provinces` thì bắt buộc gửi `province`, và `receiver.address` phải kết thúc bằng tên tỉnh thành đó; thiếu hoặc không khớp thì lỗi `INVALID_INPUT`, để không ai tự chọn khu vực rẻ hơn.
- Có khu vực thiếu `provinces` (cửa hàng chưa xếp lại, hoặc máy chủ bản cũ) thì app cho khách tự chọn khu vực và gửi `zone` là đúng một `name` trong `shipping_zones`; chọn Nơi khác thì không gửi. Khu vực vừa bị đổi thì lỗi `INVALID_INPUT` ở ô `zone`.
- `carrier`, `tracking_code` của đơn là đơn vị giao và mã vận đơn, `cancel_reason` là lý do hủy. Trống thì ẩn.
- Đơn chuyển khoản quá lâu chưa có tiền có thể bị máy chủ tự hủy, tùy cửa hàng cài đặt.
- `quantity` từ 1 đến 99, mỗi đơn tối đa 50 sản phẩm khác nhau.
- `receiver.name` tối đa 100 ký tự, `address` 300, `note` 300. `address` là một dòng do app ghép từ ba ô địa chỉ, ví dụ `12 Yersin, Phường Thủ Dầu Một, Thành phố Hồ Chí Minh`. `phone` là số Việt Nam 10 chữ số, bắt đầu bằng 0.
- `point_spend` là số tiền hàng được 1 điểm, tính sau khi trừ voucher, không tính phí giao, bỏ phần lẻ. Bằng 0 là cửa hàng không tích điểm: ẩn dòng nói về điểm được cộng.
- Món đổi được khi `in_stock`, `points` của món không quá điểm đang có, và `discount` nhỏ hơn tiền hàng. Món chưa đổi được vẫn hiện, nhưng mờ và không bấm được.
- `first_order` của `GET /store` là ưu đãi đơn đầu tiên, `null` là không có. Máy chủ tự trừ `discount` vào đơn đầu tiên của mỗi tài khoản Zalo khi tiền hàng đạt `min_goods` và đơn không đổi điểm; phí giao tính trên tiền hàng sau khi giảm. `first_order` của `GET /store/points` cho biết tài khoản này còn được ưu đãi không. Khách chưa quan tâm OA và chưa đặt đơn nào trên máy thì coi là còn.
- `first_discount` khi đặt hàng là số tiền giảm đang hiện cho khách. Máy chủ giảm được ít hơn số đó thì không tạo đơn mà báo `FIRST_ORDER_CHANGED`, để khách không phải trả nhiều hơn số đã thấy.
- `sold` là số đã bán từ đơn cửa hàng đã xác nhận, cập nhật 10 phút một lần. Dưới 10 thì không hiện. `left` là số còn lại khi sắp hết (tối đa 10), `null` thì không hiện; món có `variants` thì xem `left` của từng loại.
- Mã giảm giá: `GET /store/coupons` trả mã khách này còn dùng được, mã tặng riêng (`mine`) đứng trước. Gửi phiên khi khách đã đăng nhập; chưa đăng nhập thì gọi không kèm phiên, chỉ có mã công khai. Mã không công khai thì khách gõ, hỏi bằng `GET /store/coupons/{code}`, không phân biệt chữ hoa.
- Mã dùng được khi tiền hàng đạt `min_goods` và lớn hơn `discount`. Mỗi đơn dùng **một trong ba**: `coupon`, `reward_id`, hoặc ưu đãi đơn đầu tiên (tự trừ khi không có hai thứ kia). Gửi cả `coupon` và `reward_id` thì lỗi `INVALID_INPUT`. App chọn sẵn mã giảm nhiều nhất nếu mã đó giảm hơn ưu đãi đơn đầu tiên, khách bỏ chọn được.
- `coupon_discount` là số tiền giảm đang hiện cho khách. Mã không còn dùng được hoặc giảm ít hơn số đó thì không tạo đơn mà báo `COUPON_UNAVAILABLE`.
- Trong đơn, mã nằm ở `coupon`, và `reward` có `id` bằng 0, `name` là `Mã TET25`. Đơn hủy thì trả lại lượt dùng mã.
- `thanks` của `GET /store/orders/{code}` là mã tặng cho đơn sau khi đơn này đã giao, `null` là không có hoặc đã dùng.
- Giới thiệu bạn bè: `referral` của `GET /store` khác `null` là đang có chương trình. `GET /store/referral` trả `code`, trống khi khách chưa nhận đơn nào. Link chia sẻ gắn `?gt=<code>`. Người mở link: app nhớ mã trên điện thoại, gửi vào `referral` khi đặt đơn, đặt xong thì xóa. Mã sai, không phải đơn đầu tiên, trùng tài khoản hoặc số điện thoại thì máy chủ bỏ qua, đơn vẫn đặt được. Điểm của người được giới thiệu nằm trong `points` của đơn, phần đó ghi ở `referral_points`.
- Vòng quay: `wheel` của `GET /store` khác `null` là đang mở. Mỗi đơn `done` quay được một lượt trong 14 ngày, `GET /store/wheel` trả mã các đơn còn lượt. `POST /store/orders/{code}/spin` do máy chủ rút giải và trả mã giảm giá đã trúng, gửi lại vẫn nhận đúng mã đó. App chỉ cho vòng quay dừng ở ô có cùng `discount`; không có ô đó thì báo thẳng mã, không quay. Phải hiện đủ tỉ lệ `rate` của từng giải. Khi vòng quay mở, mã trúng thay cho quà cảm ơn; `spin` của `GET /store/orders/{code}` là đơn đó còn lượt.
- Tin ưu đãi qua Zalo: `offers` của `GET /store` là `true` thì máy chủ ghi được lựa chọn của khách, máy chủ bản cũ không có trường này thì ẩn cả ô đồng ý lẫn chỗ bật, tắt. Ô đồng ý ở màn hình Đặt hàng **không được tích sẵn**, không tích vẫn đặt hàng được, và đứng riêng chứ không gộp vào câu đồng ý cạnh nút Đặt hàng. Khách tích thì gửi `offers: true` kèm đơn; không gửi thì máy chủ giữ lựa chọn cũ. `GET /store/offers` trả `agreed`: `true`, `false`, hoặc `null` khi khách chưa có đơn nào (ẩn chỗ bật, tắt). `POST /store/offers` gửi `agreed` để bật hoặc tắt, có hiệu lực ngay, cửa hàng tạm nghỉ vẫn tắt được.
- `tier` của `GET /store/points` là hạng thành viên, `null` là cửa hàng không bật. `bonus` đã được tính vào `points` của đơn, app không tự nhân.
- Ưu đãi đơn đầu tiên nằm trong `reward` của đơn, `id` bằng 0 và `points_used` bằng 0: khi đó không ghi số điểm.
- `reward` của đơn khác `null` thì hiện một dòng: tên món, số tiền giảm hoặc chữ "Quà tặng", và `points_used` điểm.
- `ref`: 8 đến 64 chữ, số, dấu `-`. Tạo ngẫu nhiên khi khách bấm Đặt hàng, lưu trên điện thoại, đặt xong mới tạo mã khác. Gửi lại cùng `ref` thì nhận lại đơn cũ, **kể cả khi nội dung gửi lên đã khác**.
- Vì vậy nhận đơn về phải so với đơn vừa gửi (món, số lượng, người nhận, ghi chú, cách trả tiền, quà). Khác, hoặc đơn đó đang giao, đã giao hay đã hủy, thì không xóa giỏ mà hỏi khách: xem đơn cũ, hoặc đặt thêm đơn mới với `ref` mới.
- `checkout` khác `null` nghĩa là Zalo chưa báo khách xong bước thanh toán. Hiện nút **Tiếp tục thanh toán**, gọi lại `pay`.
- `bank` khác `null` khi đơn chuyển khoản còn chờ tiền. `content` là nội dung chuyển khoản, khách phải ghi đúng. `qr` là chuỗi VietQR đã có số tiền và nội dung.
- Khách tự hủy được khi `can_cancel` là `true` (đơn còn `new`; máy chủ bản cũ không có trường này thì ẩn nút): gửi `reason` là một trong `change_items` (đổi combo hoặc số lượng), `change_address` (đổi địa chỉ nhận), `mistake` (đặt nhầm), `not_needed` (không còn nhu cầu). Nhận lại đơn đã hủy; gửi lại lần nữa vẫn nhận đơn đó. Máy chủ tự trả hàng về kho, trả điểm, quà và ưu đãi đơn đầu tiên. Cửa hàng tạm nghỉ vẫn hủy được.
- Hủy đơn có `payment` là `paid` thì tiền không tự về: báo khách cửa hàng sẽ chuyển trả. Trả xong `payment` thành `refunded`. Đơn chuyển khoản còn `unpaid` thì nhắc khách lỡ chuyển rồi phải nhắn cửa hàng.
- Đơn từ `confirmed` trở đi: khách nhắn tin (`openChat` với Zalo OA, tin soạn sẵn mã đơn) hoặc gọi `phone` của `getStore`.

| `status` | Hiện | `payment` | Hiện |
|---|---|---|---|
| `new` | Chờ xác nhận | `unpaid`, `method` là `cod` | Trả tiền khi nhận hàng |
| `confirmed` | Đã xác nhận | `unpaid`, `method` là `bank` | Chờ chuyển khoản |
| `shipping` | Đang giao | `paid` | Đã thanh toán |
| `done` | Đã giao | `refunded` | Đã hoàn tiền |
| `canceled` | Đã hủy | | |

### Lỗi

Mọi lỗi có dạng `{"error": {"code": "...", "message": "..."}}`. `api.ts` đổi thành `ApiError`. Hiện nguyên văn `message` cho khách.

| HTTP | `code` | Mini App làm gì |
|---|---|---|
| 0 | `OFFLINE` | Hiện nút Thử lại. Chạy trên máy tính mà lỗi mọi lượt gọi thì kiểm tra proxy ở mục 4 |
| 401 | `TOKEN_INVALID` | `api.ts` tự đăng nhập lại một lần |
| 401 | `ZALO_LOGIN_FAILED` | Hiện `message`, có nút Thử lại |
| 403 | `REVIEW_NOT_ALLOWED` | Khách chưa nhận món này nên chưa đánh giá được. Hiện `message` |
| 404 | `NOT_FOUND` | Sản phẩm hoặc đơn không còn, quay lại danh sách |
| 409 | `OUT_OF_STOCK` | Hiện `message`, quay về giỏ. `extra.product_id` là sản phẩm hết hàng |
| 409 | `REWARD_UNAVAILABLE` | Hết món, thiếu điểm, hoặc voucher lớn hơn tiền hàng. Hiện `message`, bỏ chọn món, gọi lại `getPoints` |
| 409 | `FIRST_ORDER_CHANGED` | Hiện `message`, tính lại tổng tiền với `extra.first_discount` (0 là không được giảm), khách bấm Đặt hàng lần nữa |
| 409, 404 | `COUPON_UNAVAILABLE` | Mã sai, hết hạn, hết lượt hoặc chưa đủ đơn tối thiểu (404 khi hỏi mã, 409 khi đặt hàng). Hiện `message`, bỏ mã, gọi lại `getCoupons` |
| 409 | `WHEEL_UNAVAILABLE` | Đơn không còn lượt quay, hoặc vòng quay đã hết quà tháng này. Hiện `message`, gọi lại `getSpins` |
| 409 | `ORDER_LOCKED` | Cửa hàng vừa xác nhận đơn nên không tự hủy được. Hiện `message`, gọi lại `getOrder` |
| 409 | `TOO_MANY_ORDERS` | Khách đang có 5 đơn chờ xác nhận. Hiện `message`, giữ giỏ |
| 422 | `INVALID_INPUT` | `extra.fields` là lỗi từng ô (ví dụ `receiver.phone`), báo cạnh ô đó |
| 429 | `RATE_LIMITED` | Hiện `message`, không tự gọi lại liên tục |
| 503 | `STORE_CLOSED` | Cửa hàng tạm nghỉ: hiện `message` thay cho danh sách, tab Tài khoản và màn hình Đơn mua vẫn mở được |
| 503 | `API_DISABLED`, `MAINTENANCE`, `NEEDS_UPDATE` | Hiện `message` |
| 5xx | khác | Hiện `message`, có nút Thử lại |

## 4. Lớp gọi API

Tạo dự án bằng `zmp init` (`zmp-cli` 4.0.8), giữ phiên bản React và Vite mà mẫu sinh ra. Đã xem `zmp-sdk` 2.55.1 và `zmp-ui` 1.11.15-2. Chỉ thêm `qrcode` để vẽ mã chuyển khoản.

```bash
# .env.development
VITE_API_URL=/v1
# .env.production
VITE_API_URL=https://api.tenmien.vn/v1
```

```ts
// vite.config: chạy trên máy tính thì đi qua proxy, không cần CORS
server: { proxy: { "/v1": { target: "https://api.tenmien.vn", changeOrigin: true } } }
```

Chạy trên điện thoại thì dùng địa chỉ https đầy đủ. File `.env` do `zmp` tạo có token triển khai, không đưa vào git.

**`src/services/api.ts`**

```ts
import { CheckoutSDK, getAccessToken } from "zmp-sdk/apis";

const API_URL: string = import.meta.env.VITE_API_URL; // ví dụ https://api.tenmien.vn/v1, không có dấu / ở cuối

/** Phần kèm theo lỗi khi đặt hàng. fields: lỗi từng ô. first_discount: ưu đãi đơn đầu tiên còn được giảm. */
export type ErrorExtra = { fields?: Record<string, string | string[]>; first_discount?: number };

export class ApiError extends Error {
  constructor(public status: number, public code: string, message: string, public extra: ErrorExtra = {}) {
    super(message);
  }
}

async function call<T>(method: "GET" | "POST", path: string, data?: unknown, token = ""): Promise<T> {
  const headers: Record<string, string> = { Accept: "application/json" };
  if (data !== undefined) headers["Content-Type"] = "application/json";
  if (token) headers.Authorization = `Bearer ${token}`;
  let res: Response;
  try {
    res = await fetch(API_URL + path, { method, headers, body: data === undefined ? undefined : JSON.stringify(data) });
  } catch {
    throw new ApiError(0, "OFFLINE", "Không nối được máy chủ. Kiểm tra mạng rồi thử lại.");
  }
  const json = await res.json().catch(() => null);
  if (res.ok && json) return json;
  const error: ErrorExtra & { code?: string; message?: string } = json?.error ?? {};
  const { code = `HTTP_${res.status}`, message = "Máy chủ đang lỗi. Thử lại sau ít phút.", ...extra } = error;
  throw new ApiError(res.status, code, message, extra);
}

// Phiên chỉ giữ trong bộ nhớ: đăng nhập bằng Zalo không hỏi khách nên mỗi lần mở app lấy phiên mới.
let session: Promise<string> | null = null;
const login = () =>
  (session ??= getAccessToken()
    .then((access_token) => call<{ token: string }>("POST", "/store/login", { access_token }))
    .then((r) => r.token)
    .catch((e) => {
      session = null;
      throw e;
    }));

async function callAsBuyer<T>(method: "GET" | "POST", path: string, data?: unknown): Promise<T> {
  try {
    return await call<T>(method, path, data, await login());
  } catch (e) {
    if (!(e instanceof ApiError) || e.code !== "TOKEN_INVALID") throw e;
    session = null; // phiên hết hạn: đăng nhập lại một lần
    return call<T>(method, path, data, await login());
  }
}

const callMaybe = <T>(known: boolean, path: string) => (known ? callAsBuyer<T>("GET", path) : call<T>("GET", path));

export const getStore = () => call<Store>("GET", "/store");
export const getProducts = (page = 1) => call<Page<ProductCard>>("GET", `/store/products?page=${page}`);
export const getProduct = (id: string) => call<ProductDetail>("GET", `/store/products/${id}`);
/** Máy chủ chưa có API này thì trả lỗi, trang chủ tự ẩn banner. */
export const getBanners = () => call<{ items: Banner[] }>("GET", "/store/banners");
/** Menu trang chủ, đúng thứ tự cửa hàng đặt. Máy chủ bản cũ chưa có API này thì trả lỗi. */
export const getCategories = () => call<{ items: Category[] }>("GET", "/store/categories");
/** Món bán nhiều nhất, còn hàng. Máy chủ bản cũ chưa có API này thì trả lỗi, trang chủ tự ẩn kệ. */
export const getBestSellers = () => call<{ items: ProductCard[] }>("GET", "/store/best-sellers");
/** Bài ở trang Tin tức, mới đăng nhất trước. topic: mã mục, trống là tất cả. Máy chủ bản cũ chưa có API này thì trả lỗi, app tự ẩn trang Tin tức. */
export const getArticles = (page = 1, topic = "") => call<Page<ArticleCard> & { topics: { id: string; name: string }[] }>("GET", `/store/articles?page=${page}${topic && `&topic=${topic}`}`);
export const getArticle = (id: string) => call<Article>("GET", `/store/articles/${id}`);
/** Đánh giá của một sản phẩm, mới nhất trước. stars: các mức sao cách nhau dấu phẩy, trống là tất cả. */
export const getReviews = (productId: string, page = 1, stars = "") =>
  call<Page<Review> & { summary: ReviewSummary }>("GET", `/store/products/${productId}/reviews?page=${page}${stars && `&stars=${stars}`}`);
/** Món khách đã nhận, chưa đánh giá đứng trước. Máy chủ bản cũ chưa có API này thì trả lỗi, app tự ẩn phần viết đánh giá. */
export const getMyReviews = () => callAsBuyer<{ items: MyReviewItem[] }>("GET", "/store/reviews");
/** Gửi lại cho cùng sản phẩm thì sửa đánh giá cũ. */
export const sendReview = (review: { product_id: string; stars: number; comment: string; hide_name: boolean }) => callAsBuyer<MyReview>("POST", "/store/reviews", review);
/** known: khách đã đăng nhập lần nào chưa. Có thì kèm mã tặng riêng, chưa thì chỉ có mã công khai, không đăng nhập. */
export const getCoupons = (known: boolean) => callMaybe<{ items: Coupon[] }>(known, "/store/coupons");
/** Mã khách gõ tay. Không dùng được thì báo lỗi COUPON_UNAVAILABLE. */
export const getCoupon = (code: string, known: boolean) => callMaybe<Coupon>(known, `/store/coupons/${encodeURIComponent(code)}`);
export const getReferral = () => callAsBuyer<Referral>("GET", "/store/referral");
/** Mã các đơn đã giao còn lượt quay. Chỉ gọi khi wheel của cửa hàng khác null. */
export const getSpins = () => callAsBuyer<{ orders: string[] }>("GET", "/store/wheel");
/** Quay cho một đơn, nhận về mã đã trúng. Gửi lại cho cùng đơn thì nhận đúng mã đó, không quay lần hai. */
export const spin = (code: string) => callAsBuyer<Coupon>("POST", `/store/orders/${code}/spin`);
/** Khách có đang đồng ý nhận tin ưu đãi qua Zalo không, null là chưa có đơn nào. Chỉ gọi khi offers của cửa hàng là true. */
export const getOffers = () => callAsBuyer<{ agreed: boolean | null }>("GET", "/store/offers");
export const setOffers = (agreed: boolean) => callAsBuyer<{ agreed: boolean | null }>("POST", "/store/offers", { agreed });
export const getPoints = () => callAsBuyer<Points>("GET", "/store/points");
/** status: các trạng thái cách nhau dấu phẩy, trống là mọi đơn. */
export const getOrders = (page = 1, status = "") =>
  callAsBuyer<Page<Order> & { counts?: Record<Order["status"], number> }>("GET", `/store/orders?page=${page}${status && `&status=${status}`}`);
export const getOrder = (code: string) => callAsBuyer<Order>("GET", `/store/orders/${code}`);

/** ref: mã ngẫu nhiên giữ tới khi đặt xong, mất mạng rồi bấm lại vẫn gửi mã cũ để không thành hai đơn. Trùng mã thì nhận về đơn cũ, có thể khác đơn vừa gửi. */
export const createOrder = (order: NewOrder) => callAsBuyer<Order>("POST", "/store/orders", order);

/** Hủy đơn còn chờ xác nhận. Gửi lại khi đơn đã hủy thì nhận lại đơn đó. Chỉ gọi khi can_cancel của đơn là true. */
export const cancelOrder = (code: string, reason: CancelReason) => callAsBuyer<Order>("POST", `/store/orders/${code}/cancel`, { reason });

/** Mở màn hình thanh toán của Zalo. Truyền nguyên phần checkout của máy chủ: sửa một ký tự là sai mac. */
export const pay = (checkout: Checkout) => CheckoutSDK.createOrder(checkout);

export type CancelReason = "change_items" | "change_address" | "mistake" | "not_needed";
export type Page<T> = { page: number; total_pages: number; items: T[] };
/**
 * logo: link ảnh, trống là chưa đặt. free_ship_from: tiền hàng được miễn phí giao, 0 là không có.
 * first_order: giảm cho đơn đầu tiên khi tiền hàng đạt min_goods, null là không có.
 * referral: điểm cho mỗi người khi giới thiệu bạn bè, đơn đầu của người bạn phải đạt min_goods, null là không có.
 * wheel: vòng quay trúng mã giảm giá, null là không mở. rate: phần trăm trúng, cộng lại bằng 100. days: số ngày dùng mã.
 * offers: máy chủ ghi được lựa chọn nhận tin ưu đãi của khách.
 * shipping_fee là phí cho nơi không có trong shipping_zones. provinces: mã các tỉnh thành của khu vực. Máy chủ bản cũ không có các trường có dấu ?.
 */
export type Store = { name: string; logo?: string; phone: string; shipping_fee: number; free_ship_from?: number; shipping_zones?: { name: string; fee: number; provinces?: string[] }[]; first_order?: { discount: number; min_goods: number } | null; referral?: { points: number; min_goods: number } | null; wheel?: { prizes: { discount: number; min_goods: number; rate: number }[]; days: number } | null; offers?: boolean };
export type Category = { id: number; name: string };
/** Một phân loại (combo) của sản phẩm, giá riêng từng loại. */
export type Variant = { id: number; name: string; price: number; old_price: number | null; sale_until: string | null; in_stock: boolean; left?: number | null };
/** product_line: tên danh mục, trống là chưa xếp. old_price: giá gốc khi đang giảm, null là không giảm. sale_until: lúc hết giảm, null là chưa định.
 * rating: điểm trung bình và số đánh giá, máy chủ bản cũ không có. variants: các loại để khách chọn, trống là bán một loại; khi đó price là giá loại rẻ nhất còn hàng. variant_name: tên nhóm, ví dụ Combo.
 * sold: số đã bán. left: số còn lại khi sắp hết, null là còn nhiều hoặc đã hết. Máy chủ bản cũ không có hai trường này. */
export type ProductCard = { id: string; name: string; image: string; price: number; old_price?: number | null; sale_until?: string | null; in_stock: boolean; product_line: string; variant_name?: string; variants?: Variant[]; rating?: { average: number; total: number }; sold?: number; left?: number | null };
export type ProductDetail = ProductCard & {
  description: string; images: string[];
  ingredients: string; pack_spec: string; weight: string; brand: string; origin: string;
  shelf_life: string; maker_name: string; maker_address: string; plants?: Plant[];
};
/** Bài mục Cỏ cây cửa hàng gắn vào sản phẩm, theo thứ tự cửa hàng chọn. id: mở bằng getArticle. name: tên cây, chưa điền thì là tiêu đề bài. Máy chủ bản cũ không có plants. */
export type Plant = { id: number; name: string; summary: string; image: string };
/** name: tên đã che, trống là khách ẩn tên. variant: loại đã mua. */
export type Review = { id: number; name: string; stars: number; comment: string; variant: string; created_at: string };
export type ReviewSummary = { average: number; total: number; stars: Record<1 | 2 | 3 | 4 | 5, number> };
/** hidden: cửa hàng đã ẩn vì vi phạm, hidden_reason là lý do. */
export type MyReview = Review & { hide_name: boolean; hidden: boolean; hidden_reason: string };
export type MyReviewItem = { product_id: string; name: string; image: string; variant: string; review: MyReview | null };
export type Banner = {
  id: number; image: string; alt: string;
  link: { type: "product" | "line" | "points" | "none"; value: string };
};
/** topic: herb cỏ cây, remedy bài thuốc dân gian, health sức khỏe; hiện topic_name. image: ảnh bìa, trống là không có. */
export type ArticleCard = { id: number; topic: string; topic_name: string; title: string; summary: string; image: string; published_at: string; updated_at?: string };
/** blocks: nội dung theo thứ tự. source: nguồn tham khảo, trống thì ẩn. */
export type Article = ArticleCard & { source: string; blocks: ArticleBlock[] };
export type ArticleBlock = { type: "heading" | "text"; text: string } | { type: "list"; items: string[] } | { type: "image"; image: string };
/** code: mã khách thấy. min_goods: tiền hàng tối thiểu. ends_at: lúc hết hạn, null là chưa định. mine: quà tặng riêng khách này. */
export type Coupon = { code: string; name: string; discount: number; min_goods: number; ends_at: string | null; mine: boolean };
/** code: mã giới thiệu, trống khi khách chưa nhận đơn nào. joined, waiting: số bạn đã mua xong, đang chờ giao. earned: điểm đã được cộng. */
export type Referral = { code: string; joined: number; waiting: number; earned: number };
/** first_order: tài khoản này còn được ưu đãi đơn đầu tiên.
 * tier: hạng thành viên, null là cửa hàng không bật. spent: tiền hàng đã mua. current: tên hạng, trống là chưa có. bonus: phần trăm điểm cộng thêm, levels xếp từ thấp lên. */
export type Points = {
  points: number; point_spend: number; first_order?: boolean;
  tier?: { spent: number; current: string; levels: { name: string; from: number; bonus: number }[] } | null;
  rewards: { id: number; name: string; points: number; discount: number; in_stock: boolean }[];
};
export type NewOrder = {
  ref: string;
  method: "cod" | "bank";
  items: { product_id: string; variant_id?: number; quantity: number }[];
  receiver: { name: string; phone: string; address: string };
  note: string;
  province?: string;
  zone?: string;
  reward_id?: number;
  first_discount?: number;
  /** Không gửi cùng reward_id. coupon_discount: số tiền giảm đang hiện cho khách. */
  coupon?: string;
  coupon_discount?: number;
  /** Mã của người giới thiệu. */
  referral?: string;
  /** Khách vừa tích đồng ý nhận tin ưu đãi. Không tích thì không gửi, máy chủ giữ lựa chọn cũ. */
  offers?: true;
};
export type Order = {
  code: string; created_at: string;
  status: "new" | "confirmed" | "shipping" | "done" | "canceled";
  method: "cod" | "bank";
  payment: "unpaid" | "paid" | "refunded";
  items: { product_id: string; variant_id?: number; name: string; image: string; price: number; quantity: number }[];
  shipping_fee: number; total: number;
  points: number; points_used: number; reward: { id: number; name: string; discount: number } | null;
  receiver: { name: string; phone: string; address: string }; note: string;
  /** coupon: mã giảm giá đã dùng, trống là không dùng. referral_points: phần điểm giới thiệu đã nằm trong points. thanks: mã tặng cho đơn sau, spin: còn lượt quay, hai trường này chỉ có ở getOrder. */
  coupon?: string; referral_points?: number; thanks?: Coupon | null; spin?: boolean;
  zone?: string; carrier?: string; tracking_code?: string; cancel_reason?: string;
  /** Khách tự hủy được. Máy chủ bản cũ không có trường này. */
  can_cancel?: boolean;
  checkout: Checkout | null;
  bank: { bank: string; account_no: string; account_name: string; content: string; qr: string } | null;
};
export type Checkout = { amount: number; desc: string; item: { id: string; quantity: number; amount: number }[]; extradata: string; method: string; mac: string };
```

**Nghe kết quả thanh toán**, gắn một lần ở thành phần gốc của app:

```ts
import { events, EventName } from "zmp-sdk/apis";

useEffect(() => {
  const done = () => openOrder(currentOrderCode); // mở chi tiết đơn, trang đó gọi getOrder
  events.on(EventName.PaymentDone, done);
  return () => events.off(EventName.PaymentDone, done);
}, [currentOrderCode]);
```

Zalo báo máy chủ có thể chậm vài giây, khi đó `checkout` vẫn còn. Trong 10 giây đầu sau `PaymentDone`, ẩn nút Tiếp tục thanh toán rồi gọi lại `getOrder` một lần. Không hẹn giờ hỏi tiền về, vì nhân viên có thể phải xác nhận bằng tay.

**Mã QR chuyển khoản**: vẽ từ `bank.qr` bằng thư viện `qrcode` (`npm i qrcode`), kèm nút chép số tài khoản, số tiền và nội dung.

**Giỏ hàng**: lưu `[{ product_id, variant_id, quantity }]` bằng `nativeStorage` của `zmp-sdk/apis`. Mini App không có cookie hay `localStorage`. Phải xin quyền Native Storage ở Mini App Center, chưa được duyệt thì khách thường gặp lỗi, nên bọc `try/catch` và vẫn cho mua khi không lưu được.

Trên trình duyệt máy tính, `getAccessToken`, thanh toán và `nativeStorage` không chạy đầy đủ. Thử các phần này trong ứng dụng Zalo.

**Access token thử.** Chạy trên máy thì tạo ở trang quản trị, **Bán lẻ → Cài đặt cửa hàng → Đăng nhập thử trên máy**. Token là một chuỗi, gửi vào `POST /store/login` như token của Zalo và nhận về cùng dạng phiên, nên `api.ts` không cần sửa khi chuyển sang token thật. Mini App nhận token thử qua `tools/zalo-thu.ts`, chỉ có khi chạy `npm start`, không nằm trong bản đóng gói. Máy chủ trên hosting từ chối token thử.

## 5. Màn hình

Thanh dưới có 4 tab: Trang chủ, Danh mục, Giỏ hàng, Tài khoản. Đơn mua mở từ tab Tài khoản.

| Màn hình | Nội dung | API |
|---|---|---|
| Trang chủ | Ô tìm kiếm, banner chạy, biểu tượng danh mục, ưu đãi đơn đầu tiên, tặng điểm khi mở từ link của bạn bè, mã giảm giá, dải điểm, kệ Đang giảm giá (thành Flash Sale có đếm ngược khi mọi món giảm giá cùng hết hạn trong 3 ngày), kệ Bán chạy, dải bài Tin tức mới nhất, lưới Gợi ý cho bạn. Mỗi món có ảnh, tên, giá, giá gốc khi đang giảm, tim yêu thích, số đã bán, nút thêm nhanh, nhãn hết hàng | `getProducts`, `getCategories`, `getBanners`, `getBestSellers`, `getArticles`, `getCoupons`, `getPoints` khi đã quan tâm |
| Danh mục | Chọn danh mục hoặc Đang giảm giá, lưới sản phẩm | `getProducts`, `getCategories` |
| Chi tiết | Ảnh, giá, tên, số đã bán, số còn lại khi sắp hết, chọn combo (phân loại) kèm số tiền giảm so với giá gốc, mô tả, thông tin trên nhãn, thảo mộc trong sản phẩm (đọc bài trong bảng phủ), chọn số lượng, nút Thêm vào giỏ, nút Mua ngay (chỉ đặt món này, giỏ giữ nguyên), nút chia sẻ cho bạn bè Zalo, nhắn cửa hàng về món này | `getProduct`, `getArticle`, `openShareSheet` |
| Đánh giá | Điểm trung bình, số đánh giá từng mức sao, lọc theo sao, danh sách bình luận. Khách đã nhận món thì có nút viết hoặc sửa. Hai đánh giá mới nhất cũng hiện ở Chi tiết | `getReviews`, `getMyReviews` |
| Viết đánh giá | Chấm sao (bắt buộc), bình luận, câu bấm nhanh chép vào ô bình luận, ẩn tên. Mở từ Tài khoản, Chi tiết đơn, Đánh giá | `getMyReviews`, `sendReview` |
| Đánh giá của tôi | Món chờ đánh giá, đánh giá đã viết | `getMyReviews` |
| Giỏ hàng | Tích chọn món muốn đặt, đổi số lượng, xóa, tạm tính, phí giao hàng, còn thiếu bao nhiêu thì được miễn phí giao hoặc được giảm, gợi ý món mua thêm vừa đủ mức đó, nút Đặt hàng | `getProduct`, `getStore`, `getProducts`, `getCoupons` |
| Đặt hàng | Tên, số điện thoại, tỉnh thành, xã phường, số nhà, khu vực giao hàng khi khu vực chưa xếp tỉnh thành, ghi chú, chọn Trả khi nhận hàng hoặc Chuyển khoản, chọn hoặc gõ mã giảm giá, chọn quà hoặc voucher, tổng tiền, ô đồng ý nhận tin ưu đãi, nút Đặt hàng | `getCoupons`, `getCoupon`, `getPoints`, `getOffers`, `createOrder`, `pay` |
| Đơn mua | Lọc theo trạng thái, danh sách đơn: mã, ngày, ảnh, tổng tiền, trạng thái, nút Mua lại. Mục Đã giao là Lịch sử mua hàng | `getOrders` |
| Chi tiết đơn | Tiến độ, mã tặng cho đơn sau, vận đơn hoặc lý do hủy, thông tin chuyển khoản, sản phẩm, quà hoặc voucher đã đổi, điểm được cộng, người nhận, nút hủy đơn, nhắn tin, gọi, mua lại | `getOrder`, `pay`, `cancelOrder` |
| Tài khoản | Tên, điểm, số đơn theo trạng thái, bật hoặc tắt tin ưu đãi, lối vào các màn hình dưới đây | `getPoints`, `getOrders`, `getOffers`, `setOffers` |
| Điểm | Điểm đang có, cách tích điểm, hạng thành viên, mã giảm giá, danh sách quà và voucher. Đổi thì sang Giỏ hàng để đặt | `getPoints`, `getCoupons` |
| Giới thiệu bạn bè | Điểm mỗi người được, cách nhận, nút gửi link, số bạn đã mua và điểm đã được cộng. Mở từ Tài khoản khi cửa hàng có chương trình | `getStore`, `getReferral`, `openShareSheet` |
| Vòng quay | Vòng quay, nút quay kèm số lượt, bảng giải và tỉ lệ, mã vừa trúng. Mở từ Tài khoản khi cửa hàng mở vòng quay, từ Trang chủ và Chi tiết đơn khi còn lượt | `getStore`, `getSpins`, `spin` |
| Yêu thích | Các món đã bấm tim, lưu trên điện thoại | `getProduct` |
| Thông tin nhận hàng | Tên, số điện thoại, địa chỉ (ba ô như màn hình Đặt hàng) điền sẵn khi đặt hàng, lưu trên điện thoại | Không |
| Nhắn tin | Chọn chuyện cần hỏi, mở khung chat Zalo OA với tin soạn sẵn. Khách tự bấm gửi | `openChat`, `getOrders` |
| Tin tức | Chọn mục (cỏ cây, bài thuốc dân gian, sức khỏe), bài mới nhất hiện to ở đầu, danh sách bài. Bài không có ảnh bìa thì vẽ hình của mục. Mở từ Trang chủ và Tài khoản khi đã có bài | `getArticles` |
| Bài viết | Mục, tiêu đề, ngày đăng, ảnh bìa, nội dung, nguồn tham khảo, câu nhắc hỏi bác sĩ, bài cùng mục để đọc tiếp | `getArticle`, `getArticles` |
| Chính sách | Thông tin đơn vị bán và năm chính sách: bảo mật dữ liệu cá nhân, thanh toán, vận chuyển, kiểm hàng và đổi trả, giải quyết khiếu nại. Trang chủ cũng có danh sách này vì Nghị định 248/2026/NĐ-CP buộc đặt ở màn hình chính | `getStore` |

- Khóa nút Đặt hàng khi đang gửi. Tạo đơn xong mới xóa các món vừa đặt khỏi giỏ, món không tích thì giữ lại.
- Khi mở giỏ, lấy lại giá mới của từng sản phẩm.
- Ảnh dùng `loading="lazy"` và có kích thước cố định để trang không nhảy.
- Danh sách sản phẩm giữ trong bộ nhớ khi chuyển tab, không tải lại.

## 6. Quy định Zalo ảnh hưởng tới cách làm

- App có thanh toán **phải dùng Checkout SDK**, kể cả trả khi nhận hàng và chuyển khoản. Luôn mở `pay` trước, thông tin chuyển khoản trong chi tiết đơn chỉ để khách xem lại. Chuyển khoản trong Checkout SDK đang là bản Beta, nếu Zalo chưa cho dùng thì ẩn lựa chọn này, không bỏ qua `pay`.
- Cho xem sản phẩm mà không bắt đăng nhập. Không làm form tên và mật khẩu.
- Khách tự gõ số điện thoại. Ghi rõ ngay dưới ô: "Dùng để giao hàng và liên hệ về đơn". Không xin quyền lấy số điện thoại. Chỉ xin tên sau khi khách bấm Quan tâm Zalo OA.
- Không dẫn ra trang ngoài. Phải có trang chính sách ghi đúng tên đơn vị bán, nội dung do chủ cửa hàng xác nhận. Cạnh nút Đặt hàng và nút Quan tâm Zalo OA có câu đồng ý dẫn tới chính sách.
- Thực phẩm có thể phải nộp giấy tờ khi duyệt. Theo bài tổng hợp của bên thứ ba, ngành như thực phẩm chức năng bị xét kỹ hơn, nên hỏi Zalo trước. Không viết công dụng chữa bệnh.
- Vùng bấm tối thiểu 44 x 44 pt, tối đa 4 tab dưới, việc lâu hơn 300 ms phải có dấu hiệu đang tải.
- Gói tải lên tối đa 10 MB, mỗi file 3 MB.

## 7. Kiểm tra trước khi coi là xong

- [ ] Mở app lần đầu xem được sản phẩm, không bị hỏi quyền hay đăng nhập
- [ ] Bấm Quan tâm Zalo OA: đồng ý thì thấy điểm, từ chối thì vẫn đặt hàng được
- [ ] Bấm Đặt hàng hai lần, hoặc mất mạng rồi thử lại, kể cả sau khi đóng mở app: chỉ có một đơn
- [ ] Mất mạng khi đặt, sửa giỏ rồi đặt lại: nếu đơn trước đã tới cửa hàng thì app hỏi, giỏ không bị xóa
- [ ] Đổi giá ở trang quản trị khi hàng đang trong giỏ: đơn dùng giá mới, khách thấy tổng mới trước khi trả tiền
- [ ] Đặt giá khuyến mãi: app hiện giá mới kèm giá gốc gạch ngang, đơn tính giá mới
- [ ] Chọn tỉnh thành ở từng khu vực giao hàng, và đơn đủ mức miễn phí giao: tổng tiền trước khi đặt khớp với đơn
- [ ] Bấm chia sẻ ở chi tiết sản phẩm, gửi cho một tài khoản khác: người nhận bấm vào thì mở đúng món đó
- [ ] Khách mới đặt đơn đủ mức: được giảm đúng số tiền, đơn thứ hai không giảm nữa. Xóa app rồi vào lại bằng tài khoản đã mua: app báo không còn ưu đãi và hiện tổng mới trước khi đặt
- [ ] Món bán theo combo: chọn từng loại thấy đúng giá, bỏ hai loại vào giỏ thành hai dòng, đơn ghi đúng tên loại và trừ đúng tồn kho của loại đó
- [ ] Hết hàng khi đang đặt: báo đúng sản phẩm, giỏ còn nguyên
- [ ] Đóng màn hình thanh toán giữa chừng: đơn vẫn xem được, có nút Tiếp tục thanh toán
- [ ] Đổi voucher: `total` của đơn và số tiền trong màn hình thanh toán Zalo khớp nhau, điểm chỉ trừ một lần dù bấm lại
- [ ] Mã giảm giá: đơn đủ mức thì mã tốt nhất được chọn sẵn, chọn quà đổi điểm thì mã tự bỏ. Gõ mã sai, mã hết hạn: báo rõ dưới ô. Tổng tiền trước khi đặt khớp với đơn
- [ ] Đơn chuyển sang Đã giao: mở đơn thấy mã tặng cho đơn sau, tài khoản khác gõ mã đó không dùng được
- [ ] Mở vòng quay ở trang quản trị: đơn chuyển sang Đã giao thì có một lượt, quay xong mã có sẵn ở màn hình Đặt hàng, đơn đó không quay lại được. Tắt vòng quay thì lối vào biến mất
- [ ] Gửi link giới thiệu cho tài khoản Zalo khác: người đó đặt đơn đầu tiên, đơn đã giao và đã thu tiền thì cả hai được cộng điểm
- [ ] Ô nhận tin ưu đãi ở màn hình Đặt hàng không tích sẵn, bỏ qua vẫn đặt được. Tích rồi đặt: trang quản trị ghi khách Nhận ưu đãi. Tắt ở Tài khoản: trang quản trị ghi Không nhận tin
- [ ] Giỏ chưa đủ mức miễn phí giao: có gợi ý món, bấm dấu cộng là thêm vào giỏ và số còn thiếu giảm theo
- [ ] Đơn đã giao và đã thu tiền: màn hình Điểm tăng đúng `points` của đơn
- [ ] Bấm Nhắn tin: mở đúng khung chat Zalo OA, có tin soạn sẵn
- [ ] Đăng một bài Tin tức: Trang chủ và Tài khoản có lối vào, mở bài đọc đủ chữ và ảnh. Bỏ tích Đăng thì bài biến mất
- [ ] Gắn hai bài Cỏ cây vào một sản phẩm: trang sản phẩm có mục Thảo mộc, mở bài rồi bấm Đóng hoặc nút Quay lại của điện thoại thì vẫn ở trang sản phẩm, loại và số lượng đã chọn còn nguyên
- [ ] Đóng app rồi mở lại: giỏ hàng, yêu thích và thông tin nhận hàng còn nguyên
- [ ] Đơn chưa giao thì không thấy nút đánh giá. Chuyển đơn sang Đã giao: Tài khoản hiện món chờ đánh giá, gửi xong thấy ngay ở trang sản phẩm, sửa lại không thành hai đánh giá
- [ ] Người mua này không mở được đơn của người khác
- [ ] Hủy đơn đang chờ xác nhận: tồn kho đúng loại, điểm và ưu đãi trả lại. Đơn đã xác nhận không còn nút Hủy đơn
- [ ] Đơn chuyển khoản: quét mã QR ra đúng số tiền và nội dung `DH...`
- [ ] Nhân viên bấm Đã nhận tiền, Đã gửi hàng: khách mở lại đơn thấy đúng
- [ ] Chạy thử với ô Chạy thử thanh toán đang bật ở trang quản trị, bán thật thì tắt
- [ ] Chạy trong Zalo trên cả Android và iPhone

## Tài liệu Zalo

[Gọi API](https://docs.zaloplatforms.com/docs/MA/intro/best-practices/call-restful-api),
[lỗi thường gặp](https://docs.zaloplatforms.com/docs/MA/intro/getting-started/frequently-solved-issues),
[xác thực người dùng](https://docs.zaloplatforms.com/docs/MA/intro/best-practices/authen-user),
[xin quyền](https://docs.zaloplatforms.com/docs/MA/intro/request-permission),
[kiểm duyệt](https://docs.zaloplatforms.com/docs/MA/intro/censorship-overview),
[Checkout SDK](https://docs.zaloplatforms.com/docs/MA/checkoutSdk/intro),
[tạo đơn](https://docs.zaloplatforms.com/docs/MA/checkoutSdk/apis/createOrder).
