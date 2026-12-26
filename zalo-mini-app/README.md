# Zalo Mini App bán lẻ

Người mua xem sản phẩm, đặt hàng, theo dõi đơn, tích điểm và đổi quà ngay trong Zalo. Dữ liệu lấy từ phần Bán lẻ của máy chủ này ([docs/ZALO_MINI_APP.md](../docs/ZALO_MINI_APP.md)). Mini App không chứa khóa bí mật nào.

## Tải lên Zalo

### 1. Chuẩn bị một lần

1. Vào [developers.zalo.me](https://developers.zalo.me) tạo ứng dụng Zalo, rồi vào [mini.zalo.me/developers](https://mini.zalo.me/developers) tạo Mini App từ ứng dụng đó. Ghi lại **Mini App ID** (khác ID của ứng dụng Zalo).
2. Trong trang quản trị máy chủ, mở **Bán lẻ → Cài đặt cửa hàng**: điền thông tin cửa hàng, làm theo mục **Nối Zalo**, rồi tích **Mở cửa hàng**.
3. Ở **Sản phẩm → tab Bán lẻ**, điền giá và tồn kho cho ít nhất một sản phẩm.
4. Trong trang quản lý Mini App, xin quyền **Native Storage** để giỏ hàng còn nguyên khi khách đóng app.
5. Cài [Node.js](https://nodejs.org) bản LTS trên máy Windows.

### 2. Tải bản xem thử

Bấm đúp **`tai-len-zalo.bat`**, trả lời các câu hỏi, rồi quét mã QR bằng Zalo của tài khoản quản lý Mini App. Tải xong có thêm một mã QR để mở app trên điện thoại.

Câu trả lời được lưu trên máy, lần sau chỉ cần bấm Enter.

### 3. Gửi duyệt và phát hành

1. Đặt thử một đơn trên điện thoại, cả Android và iPhone nếu có. Danh sách cần thử nằm ở mục 7 của [docs/ZALO_MINI_APP.md](../docs/ZALO_MINI_APP.md).
2. Tắt **Chạy thử thanh toán** ở Cài đặt cửa hàng.
3. Chạy lại `tai-len-zalo.bat`, câu cuối chọn **c**.
4. Trong trang quản lý Mini App, hoàn tất xác thực đơn vị (liên kết Zalo OA đã xác thực, hoặc nộp giấy đăng ký kinh doanh).
5. Vào **Quản lý phiên bản → Danh sách phiên bản**, gửi xét duyệt bản vừa tải. Khi trạng thái là **Đã duyệt**, bấm **Publish**.

Đọc lại màn hình **Chính sách** trong app trước khi gửi duyệt. Nội dung nằm ở `src/pages/policy.tsx`, phải đúng với cách cửa hàng làm thật.

### Khi gặp lỗi

| Thấy | Cách xử lý |
|---|---|
| Không gọi được máy chủ ở địa chỉ này | Mở `https://api.tenmien.vn/v1/store` bằng trình duyệt. Không ra chữ thì sửa tên miền hoặc SSL trước |
| Permission denied | Tài khoản Zalo vừa quét không quản lý Mini App này, hoặc sai Mini App ID |
| Mở app thấy "Cửa hàng đang tạm nghỉ" | Chưa tích **Mở cửa hàng** trong trang quản trị |
| Xem được sản phẩm nhưng tab Đơn hàng báo chưa xác nhận được tài khoản Zalo | Sai **App Secret** ở mục Nối Zalo |
| Bấm Đặt hàng, có đơn nhưng không mở được màn hình thanh toán | Sai **Private Key**, hoặc chưa thêm COD, chuyển khoản trong Checkout SDK |

## Sửa code

```
npm install
npm run may-chu-gia      # máy chủ giả lập, cửa sổ thứ nhất
npm start                # mở http://localhost:5173, cửa sổ thứ hai
```

Muốn xem với máy chủ thật thì đặt biến `MAY_CHU=https://api.tenmien.vn` trước khi chạy `npm start`.

Trình duyệt máy tính không có đăng nhập Zalo, bộ nhớ giỏ hàng và thanh toán. Các tab Đơn hàng, Điểm và bước đặt hàng chỉ thử được trong ứng dụng Zalo.

- `src/api.ts` chép nguyên từ mục 4 của `docs/ZALO_MINI_APP.md`. Đổi thì sửa cả hai nơi.
- `src/ui.tsx`: phần dùng chung (tải dữ liệu, khung màn hình, báo lỗi). `src/cart.tsx`: giỏ hàng. Mỗi màn hình một file trong `src/pages`.
- Màu và khoảng cách ở `src/app.css`.
