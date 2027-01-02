# API cho website bán hàng

Website dùng chung sản phẩm, giá, mã giảm giá, tin tức và đơn hàng với Zalo Mini App. Xem hàng, đánh giá, mã giảm giá, điểm: đọc [ZALO_MINI_APP.md](ZALO_MINI_APP.md), các API đó nhận phiên web như nhận phiên Zalo. File này chỉ ghi phần riêng của web.

## Cài đặt

Trang quản trị, **Website → Kết nối**:

- **Địa chỉ website**: máy chủ chỉ cho trình duyệt gọi `/v1/store` từ đúng địa chỉ này (và từ Zalo). Có `www` hay không phải đúng như địa chỉ khách thấy.
- **Client ID của Google**: tạo ở Google Cloud, loại Web application, Authorized JavaScript origins là địa chỉ website. Không cần Client Secret. Trống thì web không có nút đăng nhập, khách vẫn mua được.

## Giao diện web

Chủ đặt ở menu **Website**, web đọc ở trường `web` của `GET /store`. Mini App bỏ qua trường này.

- `name`, `logo`: trống ở trang Website thì máy chủ gửi tên và logo của cửa hàng. `show_name` là `false` khi logo đã có chữ.
- `color` (nền chữ trắng) và `accent` (nền chữ đen) dạng `#rrggbb`, máy chủ chỉ nhận màu đủ tương phản 4.5.
- `sections`: `[{"key", "on", "title"}]` theo thứ tự hiện ở trang chủ. `key`: `hero`, `categories`, `benefits`, `sale`, `best`, `news`. `title` trống thì web dùng tên có sẵn.
- `hidden`: mã các phần đang ẩn, gồm `tiles`, `news`, `points`, `coupons`, `lookup`, `zalo`, `login`, `reviews`, `sold`, `related`.
- `benefits`: `[{"icon", "text"}]`, trống thì web tự ghi theo phí giao và điểm.
- `notice_on`, `notice`, `notice_link`: dòng thông báo trên cùng. Các trường còn lại là chữ hoặc link, trống thì web không hiện.

## Đường dẫn

Mọi trang web một cấp, đuôi `.html`, ví dụ `tenmien.vn/tra-dinh-lang.html`. Sản phẩm, danh mục, bài viết có trường `slug` ở `GET /store/products`, `/products/{id}`, `/best-sellers`, `/categories`, `/articles`, `/articles/{id}` và ở `plants`. Chủ đổi ở ô **Đường dẫn trên website** trong form của từng mục; bỏ trống thì máy chủ tự đặt theo mã sản phẩm, tên danh mục, tiêu đề bài.

- Ba loại dùng chung bảng `store_slugs` nên không trùng nhau, và không trùng trang có sẵn của web (`StoreSlug::PAGES`, khớp `PAGES` ở `src/lib/utils/urls.ts` bên `web-tra-moc-tam`).
- Đổi tên không đổi đường dẫn. Đổi đường dẫn thì đường dẫn cũ được giữ, `GET /store/web/moved` trả `{"items": [{"from", "to"}]}` để web chuyển hướng hẳn. Trong đó có cả mã sản phẩm, vì đơn hàng và đánh giá chỉ có `product_id`.

## Nội dung riêng của sản phẩm

`GET /store/products/{id}` có trường `web`: `{"blocks", "faqs": [{"q", "a"}]}`. `blocks` cùng dạng với nội dung bài viết; trống thì web dùng `description`. `faqs` trống thì web ẩn mục Câu hỏi thường gặp. Mini App bỏ qua trường này. Lưu ở bảng `store_product_web`, thôi bán lẻ vẫn giữ.

Trang quản trị lưu qua `PUT /v1/admin/products/{id}/retail`: `web_description` (tối đa 20.000 chữ), `faqs` (tối đa 10 câu). Không gửi thì giữ nguyên.

## Nội dung riêng của danh mục

`GET /store/categories` có trường `web` ở mỗi danh mục: `{"title", "description", "blocks"}`. `title`, `description` là tiêu đề và mô tả trên Google, trống thì web tự ghi. `blocks` là đoạn giới thiệu dưới danh sách sản phẩm, cùng dạng với nội dung bài viết, trống thì ẩn. Mini App bỏ qua trường này.

Trang quản trị lưu qua `POST`, `PUT /v1/admin/store/categories`: `web_title` (tối đa 60 chữ cái), `web_description` (200), `web_intro` (5.000). Không gửi thì giữ nguyên.

## Ba loại khách

| Khách | `buyer` | Trang quản trị ghi |
|---|---|---|
| Đăng nhập Zalo | số Zalo | Tài khoản Zalo |
| Đăng nhập Google | `web-...` | Tài khoản web |
| Mua không tài khoản | `khach-...`, tính từ số điện thoại bằng băm có khóa | Mua trên web, không tài khoản |

Nối tài khoản web với Zalo thì `buyer` đổi thành số Zalo, hai bên chung đơn và điểm. Đơn có cờ `source`: `zalo` hoặc `web`, ghi lúc đặt và không đổi về sau.

## API

| API | Việc | Phiên |
|---|---|---|
| `GET /store/web` | `{"google_client_id"}` | Không |
| `GET /store/web/moved` | Đường dẫn cũ và đường dẫn đang dùng | Không |
| `POST /store/web/login` | Gửi `credential` là ID token của nút Google, nhận `{"token", "name", "linked"}` | Không |
| `GET /store/web/me` | `{"name", "linked"}` | Web |
| `DELETE /store/web/me` | Xóa tài khoản chưa có đơn. Có đơn thì lỗi `HAS_ORDERS`, cửa hàng xóa giúp | Web |
| `POST /store/web/logout` | Đăng xuất mọi máy | Web |
| `POST /store/web/orders` | Đặt hàng, cùng dữ liệu gửi như `POST /store/orders` | Tùy |
| `POST /store/web/lookup` | `{"code", "phone"}`, trả đơn như `GET /store/orders/{code}` | Không |
| `POST /store/web/cancel` | `{"code", "phone", "reason"}` | Không |
| `POST /store/web/claim` | `{"code", "claim"}`: đưa đơn vừa đặt không tài khoản vào tài khoản đang đăng nhập | Web |
| `POST /store/link-code` | Mini App xin mã nối, nhận `{"code", "expires_at"}`, dùng một lần trong 10 phút | Zalo |
| `POST /store/web/link` | `{"code"}`: nối với Zalo | Web |

- Phiên web dài 30 ngày, gửi ở `Authorization: Bearer`. Không dùng cookie.
- `claim` chỉ có trong kết quả đặt hàng không tài khoản. Lưu trên máy khách, không đưa lên địa chỉ trang. Không thay bằng mã đơn và số điện thoại được, vì hai thứ này in trên phiếu giao.
- Khách không tài khoản không đổi điểm, không có ưu đãi đơn đầu tiên, và không có điểm giới thiệu. Điểm của đơn chỉ dùng được sau khi đưa đơn vào tài khoản.
- Tra sai 10 lần trong một giờ cho một số điện thoại thì bị chặn một giờ. Mỗi địa chỉ IP đặt tối đa 20 đơn không tài khoản mỗi giờ.
- Đơn web luôn có `checkout` là `null`, vì không đi qua Checkout SDK của Zalo.

| HTTP | `code` | Web làm gì |
|---|---|---|
| 401 | `GOOGLE_LOGIN_FAILED` | Hiện `message`, cho bấm đăng nhập lại |
| 503 | `GOOGLE_LOGIN_OFF`, `GOOGLE_UNREACHABLE` | Hiện `message`, khách vẫn mua được |
| 409 | `ALREADY_LINKED`, `ZALO_TAKEN`, `HAS_ORDERS` | Hiện `message` |

## Dữ liệu cá nhân

Bảng `store_accounts` chỉ có tên (mã hóa) và băm có khóa của mã tài khoản Google. Không lưu email, ảnh đại diện. Xóa dữ liệu khách (`StoreErasure`) và xóa dữ liệu test (`StoreTestData`) đều xóa bảng này.
