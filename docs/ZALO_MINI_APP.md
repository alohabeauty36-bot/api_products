# Hướng dẫn API cho Zalo Mini App bán hàng

Đưa nguyên file này cho Claude ở dự án Mini App. File tự đủ, không cần mở repo máy chủ (`api_products`).

> **Các API `/store` ở đây chưa có trên máy chủ.** Đây là bản thống nhất để hai bên làm khớp nhau: Mini App theo mục 1 đến 6, máy chủ theo mục 7.

Tài liệu Zalo đọc ngày 24/12/2026. `src/api.ts` ở mục 4 đã chạy với máy chủ giả lập trong trình duyệt, chưa thử với Zalo và Checkout SDK thật.

## 1. Giao việc cho Claude

Mini App để **người mua lẻ** xem sản phẩm, đặt hàng, thanh toán và theo dõi đơn. Quản lý sản phẩm và đơn hàng nằm ở trang quản trị của máy chủ.

Quy tắc:

1. Không code thừa: không thêm thư viện, lớp hay màn hình ngoài mục 5. Không làm nút chưa có chức năng.
2. Chỉ gọi API ở mục 3. Không tự nghĩ ra API, trường dữ liệu hay mã lỗi. Thiếu thì dừng lại và hỏi.
3. Chép nguyên `src/api.ts` ở mục 4, mọi màn hình gọi máy chủ qua file đó.
4. Giao diện tiếng Việt, dùng `zmp-ui`. Mỗi màn hình có đủ trạng thái đang tải, trống và lỗi.
5. Tiền luôn do máy chủ tính. Tổng tiền trong giỏ chỉ để xem trước, sau khi đặt thì hiện `order.total`.
6. Không để khóa bí mật của Zalo App hay Checkout SDK trong Mini App. Không ghi token, địa chỉ, số điện thoại ra `console`.
7. Không gọi các API khác của máy chủ (`/auth/login`, `/me`, `/products`...). Chúng dành cho phần mềm App Shoppe, khác tài khoản và khác quyền.

## 2. Luồng mua hàng

1. Khách mở app, xem sản phẩm ngay, không phải đăng nhập.
2. Khách thêm vào giỏ. Giỏ chỉ nằm trên máy khách.
3. Khách bấm Đặt hàng, điền tên, số điện thoại, địa chỉ.
4. `createOrder` gửi đơn. Lần đầu, `api.ts` tự lấy mã truy cập Zalo và đăng nhập, khách không thấy gì.
5. Máy chủ tính tiền, tạo đơn, trả `order` và `checkout`.
6. `pay(checkout)` mở màn hình của Zalo để khách chọn cách thanh toán.
7. Khách xong thì có sự kiện `PaymentDone`. Mini App mở trang chi tiết đơn và gọi `getOrder`.

Kết quả thanh toán đúng là `order.payment` từ máy chủ. Không tự đánh dấu đã trả tiền theo kết quả ở Mini App.

## 3. API

Địa chỉ gốc: `https://api.tenmien.vn/v1` (thay bằng tên miền thật). JSON UTF-8, chỉ https. Tiền là số nguyên, đồng Việt Nam. Ngày giờ ISO 8601 có múi giờ.

| API | Hàm trong `api.ts` | Cần đăng nhập |
|---|---|---|
| `GET /store` | `getStore` | Không |
| `GET /store/products?page=` | `getProducts` | Không |
| `GET /store/products/{id}` | `getProduct` | Không |
| `POST /store/login` | `api.ts` tự gọi | Không |
| `POST /store/orders` | `createOrder` | Có |
| `GET /store/orders?page=` | `getOrders`, mới nhất trước | Có |
| `GET /store/orders/{code}` | `getOrder` | Có |

Kiểu dữ liệu nằm cuối `api.ts`. Những điều cần biết thêm:

- Danh sách trả 20 mục mỗi trang. Kéo tới cuối thì tải trang sau, tới `total_pages` thì dừng.
- `image`, `images` là link đặt thẳng vào `<img>` được. `image` trống thì dùng ảnh thay thế.
- `description` là chữ thường có xuống dòng: hiện bằng `white-space: pre-line`, không dùng `dangerouslySetInnerHTML`.
- `product_line` là `Trà`, `Cà phê`, `Ngũ cốc` hoặc `Khác`. Trường chữ không có dữ liệu là `""`, khi đó ẩn dòng đó.
- `shipping_fee` là một mức cố định cho mọi đơn.
- `quantity` từ 1 đến 99, mỗi đơn tối đa 50 sản phẩm khác nhau.
- `receiver.name` tối đa 100 ký tự, `address` 300, `note` 300. `phone` là số Việt Nam 10 chữ số, bắt đầu bằng 0.
- `ref`: tạo bằng `crypto.randomUUID()` khi mở màn hình đặt hàng, đặt xong mới tạo mã khác. Gửi lại cùng `ref` thì nhận lại đúng đơn cũ.

Trạng thái đơn:

| `status` | Hiện | `payment` | Hiện |
|---|---|---|---|
| `new` | Chờ xác nhận | `unpaid` | Chưa thanh toán |
| `confirmed` | Đã xác nhận | `cod` | Trả tiền khi nhận hàng |
| `shipping` | Đang giao | `paid` | Đã thanh toán |
| `done` | Đã giao | `failed` | Thanh toán lỗi |
| `canceled` | Đã hủy | `refunded` | Đã hoàn tiền |

### Lỗi

Mọi lỗi có dạng `{"error": {"code": "...", "message": "..."}}`. `api.ts` đổi thành `ApiError`. Hiện nguyên văn `message` cho khách.

| HTTP | `code` | Mini App làm gì |
|---|---|---|
| 0 | `OFFLINE` | Hiện nút Thử lại. Nếu lỗi mọi lượt gọi thì máy chủ chưa mở CORS (mục 7) |
| 401 | `TOKEN_INVALID` | `api.ts` tự đăng nhập lại một lần |
| 401 | `ZALO_LOGIN_FAILED` | Hiện `message`, có nút Thử lại |
| 404 | `NOT_FOUND` | Sản phẩm hoặc đơn không còn, quay lại danh sách |
| 409 | `OUT_OF_STOCK` | Hiện `message`, quay về giỏ. `extra.product_id` là sản phẩm hết hàng |
| 422 | `INVALID_INPUT` | `extra.fields` là lỗi từng ô, báo cạnh ô đó |
| 429 | `RATE_LIMITED` | Hiện `message`, không tự gọi lại liên tục |
| 503 | `API_DISABLED`, `MAINTENANCE` | Hiện `message` |
| 5xx | khác | Hiện `message`, có nút Thử lại |

## 4. Lớp gọi API

Tạo dự án bằng `zmp init` (`zmp-cli` 4.0.8), giữ phiên bản React và Vite mà mẫu sinh ra. Đã xem `zmp-sdk` 2.55.1 và `zmp-ui` 1.11.15-2. Không cần thêm thư viện nào khác.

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

**`src/api.ts`**

```ts
import { CheckoutSDK, getAccessToken } from "zmp-sdk/apis";

const API_URL: string = import.meta.env.VITE_API_URL; // ví dụ https://api.tenmien.vn/v1, không có dấu / ở cuối

export class ApiError extends Error {
  constructor(public status: number, public code: string, message: string, public extra: Record<string, any> = {}) {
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
  const { code = `HTTP_${res.status}`, message = "Máy chủ đang lỗi. Thử lại sau ít phút.", ...extra } = json?.error ?? {};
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

export const getStore = () => call<Store>("GET", "/store");
export const getProducts = (page = 1) => call<Page<ProductCard>>("GET", `/store/products?page=${page}`);
export const getProduct = (id: string) => call<ProductDetail>("GET", `/store/products/${id}`);
export const getOrders = (page = 1) => callAsBuyer<Page<Order>>("GET", `/store/orders?page=${page}`);
export const getOrder = (code: string) => callAsBuyer<Order>("GET", `/store/orders/${code}`);

/** ref: mã ngẫu nhiên tạo khi mở màn hình đặt hàng, bấm lại hay mất mạng vẫn gửi mã cũ để không thành hai đơn. */
export const createOrder = (order: NewOrder) => callAsBuyer<{ order: Order; checkout: Checkout }>("POST", "/store/orders", order);

/** Mở màn hình thanh toán của Zalo. Truyền nguyên phần checkout của máy chủ: sửa một ký tự là sai mac. */
export const pay = (checkout: Checkout) => CheckoutSDK.createOrder(checkout);

export type Page<T> = { page: number; total_pages: number; items: T[] };
export type Store = { name: string; phone: string; shipping_fee: number };
export type ProductCard = { id: string; name: string; image: string; price: number; in_stock: boolean; product_line: string };
export type ProductDetail = ProductCard & {
  description: string; images: string[];
  ingredients: string; pack_spec: string; weight: string; brand: string; origin: string;
  shelf_life: string; maker_name: string; maker_address: string;
};
export type NewOrder = {
  ref: string;
  items: { product_id: string; quantity: number }[];
  receiver: { name: string; phone: string; address: string };
  note: string;
};
export type Order = {
  code: string; created_at: string;
  status: "new" | "confirmed" | "shipping" | "done" | "canceled";
  payment: "unpaid" | "cod" | "paid" | "failed" | "refunded";
  items: { product_id: string; name: string; image: string; price: number; quantity: number }[];
  shipping_fee: number; total: number;
  receiver: { name: string; phone: string; address: string }; note: string;
};
export type Checkout = { amount: number; desc: string; item: { id: string; quantity: number; amount: number }[]; extradata: string; mac: string };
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

Máy chủ có thể nhận kết quả chậm hơn Mini App vài giây. Nếu `payment` còn `unpaid`, gọi lại `getOrder` sau 3 giây, tối đa 5 lần, rồi hiện nút Kiểm tra lại.

**Giỏ hàng**: lưu `[{ product_id, quantity }]` bằng `nativeStorage` của `zmp-sdk/apis`. Mini App không có cookie hay `localStorage`. Phải xin quyền Native Storage ở Mini App Center, chưa được duyệt thì khách thường gặp lỗi, nên bọc `try/catch` và vẫn cho mua khi không lưu được.

Trên trình duyệt máy tính, `getAccessToken`, thanh toán và `nativeStorage` không chạy đầy đủ. Thử các phần này trong ứng dụng Zalo.

## 5. Màn hình

Thanh dưới có 3 tab: Cửa hàng, Giỏ hàng, Đơn hàng.

| Màn hình | Nội dung | API |
|---|---|---|
| Cửa hàng | Danh sách sản phẩm: ảnh, tên, giá, nhãn hết hàng | `getProducts` |
| Chi tiết | Ảnh, tên, giá, mô tả, thành phần, quy cách, xuất xứ, nút Thêm vào giỏ | `getProduct` |
| Giỏ hàng | Đổi số lượng, xóa, tạm tính, phí giao hàng, nút Đặt hàng | `getStore` |
| Đặt hàng | Tên, số điện thoại, địa chỉ, ghi chú, tổng tiền, nút Thanh toán | `createOrder`, `pay` |
| Đơn hàng | Danh sách đơn: mã, ngày, tổng tiền, trạng thái | `getOrders` |
| Chi tiết đơn | Sản phẩm, người nhận, trạng thái đơn và thanh toán, nút gọi cửa hàng | `getOrder` |

- Khóa nút Thanh toán khi đang gửi. Tạo đơn xong mới xóa giỏ.
- Khi mở giỏ, lấy lại giá mới của từng sản phẩm.
- Ảnh dùng `loading="lazy"` và có kích thước cố định để trang không nhảy.
- Danh sách sản phẩm giữ trong bộ nhớ khi chuyển tab, không tải lại.

## 6. Quy định Zalo ảnh hưởng tới cách làm

- App có thanh toán **phải dùng Checkout SDK**, kể cả trả tiền khi nhận hàng. Không tự làm màn hình chuyển khoản hay mã QR riêng.
- Cho xem sản phẩm mà không bắt đăng nhập. Không làm form tên và mật khẩu.
- Khách tự gõ số điện thoại. Ghi rõ ngay dưới ô: "Dùng để giao hàng và liên hệ về đơn". Không xin quyền lấy số điện thoại, tên, ảnh.
- Không dẫn ra trang ngoài. Phải có trang chính sách ghi đúng tên đơn vị bán, nội dung do chủ cửa hàng cung cấp.
- Thực phẩm có thể phải nộp giấy tờ khi duyệt. Theo bài tổng hợp của bên thứ ba, ngành như thực phẩm chức năng bị xét kỹ hơn, nên hỏi Zalo trước. Không viết công dụng chữa bệnh.
- Vùng bấm tối thiểu 44 x 44 pt, tối đa 4 tab dưới, việc lâu hơn 300 ms phải có dấu hiệu đang tải.
- Gói tải lên tối đa 10 MB, mỗi file 3 MB.

## 7. Phần máy chủ (làm ở repo `api_products`)

Claude ở dự án Mini App chỉ đọc để hiểu, không làm phần này.

**Chủ cửa hàng cần chuẩn bị**: tài khoản Mini App đã xác thực, App Secret của Zalo App, Private Key của Checkout SDK, và khai cách thanh toán trong mục Checkout SDK. Nên bắt đầu bằng COD, sau đó bật thêm ZaloPay, MoMo hoặc VNPay mà không phải sửa Mini App.

**Dữ liệu cần thêm**

- Sản phẩm: bật bán lẻ hay không, giá bán lẻ, tồn kho bán lẻ. `price` và `stock` hiện có là gợi ý cho khách App Shoppe đăng Shopee, không phải giá và tồn kho của cửa hàng.
- Ảnh: link Google Drive hiện dùng là trang xem, không đặt vào `<img>` được. Máy chủ phải trả link ảnh hiển thị được.
- Tên và mô tả: lấy một bộ nội dung và xử lý xong mẫu `{a|b}` trước khi trả.
- Người mua (mã Zalo) và đơn hàng. Tên, số điện thoại, địa chỉ lưu bằng `Sealed`. Giá và tên sản phẩm chép vào đơn lúc đặt.
- Trang quản trị: xem đơn, đổi trạng thái, đặt phí giao hàng.

**CORS**: thêm `config/cors.php`. Laravel mặc định chỉ mở `api/*` nên hiện trình duyệt chặn mọi lượt gọi từ Mini App.

```php
<?php

return [
    'paths' => ['v1/store', 'v1/store/*'],
    'allowed_origins' => ['https://h5.zdn.vn', 'zbrowser://h5.zdn.vn'],
    'max_age' => 7200,
];
```

**`POST /store/login`** nhận `{"access_token"}`. Máy chủ gọi `GET https://graph.zalo.me/v2.0/me` với header `access_token` và `appsecret_proof` (HMAC-SHA256 dạng hex của access token, khóa là App Secret). Lấy `id` để tìm hoặc tạo người mua, trả `{"token"}`. Token phải có loại riêng, không dùng được cho API của App Shoppe hay trang quản trị. Zalo báo lỗi thì trả `401 ZALO_LOGIN_FAILED`.

**`POST /store/orders`**

- Bỏ qua mọi giá Mini App gửi. Kiểm tra và trừ tồn kho trong một giao dịch database.
- `ref` là duy nhất theo người mua. Đã có thì trả lại đơn cũ.
- Trả `checkout` gồm `amount`, `desc`, `item`, `extradata` (chuỗi JSON `{"order":"DH12"}`) và `mac`.
- `mac`: xếp tên trường theo bảng chữ cái, nối `amount=...&desc=...&extradata=...&item=...`, `item` đổi thành chuỗi JSON, rồi HMAC-SHA256 dạng hex bằng Private Key. Trong PHP phải dùng `json_encode` với `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES` cho giống JavaScript.

**Zalo gọi về**, khai hai địa chỉ này trong mục Checkout SDK:

| API | Khi nào | Việc cần làm |
|---|---|---|
| `POST /pay/zalo/notify` | Khách chọn COD hoặc chuyển khoản | Kiểm `mac` của `appId=...&orderId=...&method=...`. Gói tin không có mã đơn của mình, nên gọi `GET https://payment-mini.zalo.me/api/transaction/get-status` để đọc `extradata`. COD thì đặt `payment` là `cod` |
| `POST /pay/zalo/callback` | Cổng thanh toán báo kết quả | Kiểm `overallMac` của mọi trường trong `data` xếp theo bảng chữ cái. So `amount` với đơn, rồi đặt `paid` hoặc `failed` |

- Kiểm `mac` bằng `hash_equals`. `extradata` trả về được mã hóa kiểu URL.
- Trả `{"returnCode": 1, "returnMessage": "..."}`. Gọi lặp thì không xử lý hai lần.
- Giao xong đơn COD thì báo Zalo qua `POST https://payment-mini.zalo.me/api/transaction/{Mini App ID}/cod-callback-payment`.
- Quá 20 phút chưa có kết quả thì hỏi `get-status`, thất bại thì trả lại tồn kho.

## 8. Kiểm tra trước khi coi là xong

- [ ] Mở app lần đầu xem được sản phẩm, không bị hỏi quyền hay đăng nhập
- [ ] Bấm Thanh toán hai lần, hoặc mất mạng rồi thử lại: chỉ có một đơn
- [ ] Đổi giá ở trang quản trị khi hàng đang trong giỏ: đơn dùng giá mới, khách thấy tổng mới trước khi trả tiền
- [ ] Hết hàng khi đang đặt: báo đúng sản phẩm, giỏ còn nguyên
- [ ] Đóng màn hình thanh toán giữa chừng: đơn vẫn xem được, ghi Chưa thanh toán
- [ ] Người mua này không mở được đơn của người khác
- [ ] Thử bằng cách thanh toán `COD_SANDBOX` trước khi bật thật
- [ ] Chạy trong Zalo trên cả Android và iPhone

## Tài liệu Zalo

[Gọi API](https://docs.zaloplatforms.com/docs/MA/intro/best-practices/call-restful-api),
[lỗi thường gặp](https://docs.zaloplatforms.com/docs/MA/intro/getting-started/frequently-solved-issues),
[xác thực người dùng](https://docs.zaloplatforms.com/docs/MA/intro/best-practices/authen-user),
[xin quyền](https://docs.zaloplatforms.com/docs/MA/intro/request-permission),
[kiểm duyệt](https://docs.zaloplatforms.com/docs/MA/intro/censorship-overview),
[Checkout SDK](https://docs.zaloplatforms.com/docs/MA/checkoutSdk/intro),
[tạo đơn](https://docs.zaloplatforms.com/docs/MA/checkoutSdk/apis/createOrder),
[notify](https://docs.zaloplatforms.com/docs/MA/checkoutSdk/webhooks/notify),
[callback](https://docs.zaloplatforms.com/docs/MA/checkoutSdk/webhooks/callback),
[hỏi trạng thái](https://docs.zaloplatforms.com/docs/MA/checkoutSdk/apis/getOrderStatus),
[báo kết quả COD](https://docs.zaloplatforms.com/docs/MA/checkoutSdk/apis/updateOrderStatus).
