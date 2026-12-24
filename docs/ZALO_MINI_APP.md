# Hướng dẫn API cho Zalo Mini App

Đưa nguyên file này cho Claude ở dự án Mini App. File tự đủ, không cần mở repo máy chủ (`api_products`).

- Đối chiếu với mã máy chủ và tài liệu Zalo ngày 24/12/2026.
- `src/api.ts` ở mục 4 đã chạy thật với máy chủ này trong Chromium: đăng nhập, ký, lệch giờ, hết hạn, vượt số máy. **Chưa thử trong ứng dụng Zalo trên điện thoại.**

## 1. Giao việc cho Claude

Mini App dành cho **khách đang dùng App Shoppe** (phần mềm Windows đăng sản phẩm lên Shopee): xem tài khoản, thông báo, kho sản phẩm và lượt đăng trên điện thoại. Việc đăng lên Shopee vẫn do app Windows làm.

Quy tắc:

1. Không code thừa: không thêm thư viện, lớp hay màn hình ngoài mục 5. Không làm nút chưa có chức năng.
2. Chỉ gọi các API ở mục 3. Không tự nghĩ ra API, trường dữ liệu hay mã lỗi. Thiếu thì dừng lại và hỏi.
3. Chép nguyên `src/api.ts` ở mục 4, mọi màn hình gọi máy chủ qua file đó.
4. Giao diện tiếng Việt, dùng `zmp-ui`. Mỗi màn hình có đủ trạng thái đang tải, trống và lỗi.
5. Không ghi mật khẩu, token, khóa riêng ra `console`. Không gọi `/v1/admin/*`. Không để khóa bí mật của Zalo App trong Mini App.

Không dùng file này để làm cửa hàng bán cho người mua lẻ: máy chủ không có giỏ hàng, đơn hàng hay khách mua. `GET /products` là kho nội dung trả phí của khách, không phải danh mục công khai.

## 2. Việc phải xong trước khi gọi được API

### Máy chủ chưa mở cho trang web gọi (bắt buộc)

Mini App chạy như trang web tại `https://h5.zdn.vn`. Máy chủ hiện chưa trả header CORS cho `/v1` nên trình duyệt chặn mọi lượt gọi, và `api.ts` báo `OFFLINE`. Khi bắt đầu làm Mini App, thêm file `config/cors.php` vào repo `api_products` rồi đưa lên hosting:

```php
<?php

// Zalo Mini App gọi API từ trang h5.zdn.vn. Chỉ mở API của app, không mở /v1/admin.
return [
    'paths' => ['v1/auth/*', 'v1/me', 'v1/products', 'v1/products/*', 'v1/posts'],
    'allowed_origins' => ['https://h5.zdn.vn', 'zbrowser://h5.zdn.vn'],
    'max_age' => 7200,
];
```

Đã thử: `h5.zdn.vn` gọi được, trang khác và `/v1/admin` thì không. `zbrowser://h5.zdn.vn` là địa chỉ một số người làm Mini App ghi nhận, tài liệu Zalo chỉ nêu `https://h5.zdn.vn`.

Không thêm `localhost` vào đây. Khi chạy trên máy tính, dùng proxy của Vite ở mục 4.

### Số máy của tài khoản

Máy chủ coi Mini App là **một máy**. Gói Thường mặc định chỉ có 1 máy, nên khách đang dùng app Windows mà đăng nhập Mini App sẽ nhận `DEVICE_LIMIT`. Người bán tăng số máy của khách ở trang quản trị, mục Tài khoản.

### Đăng nhập khi phát hành công khai

Máy chủ hiện chỉ có đăng nhập bằng tên và mật khẩu. Cách này đủ để làm và chạy thử với người trong nhóm phát triển. Khi phát hành công khai:

- Zalo yêu cầu định danh người dùng theo chuẩn của Zalo, và nêu form tên, mật khẩu công khai là một lý do khiến app bị tắt tìm kiếm.
- Máy chủ **chưa có** đăng nhập bằng Zalo. Cần làm thêm: Mini App gửi `getAccessToken()` lên, máy chủ gọi `GET https://graph.zalo.me/v2.0/me` với header `access_token` và `appsecret_proof` (HMAC-SHA256 của access token, khóa là App Secret), rồi tìm tài khoản đã liên kết với `id` nhận được.
- Chưa chốt đường dẫn API và cách liên kết. Đừng viết trước phần này trong Mini App.

## 3. API dùng được

Địa chỉ gốc: `https://api.tenmien.vn/v1` (thay bằng tên miền thật). Gửi và nhận JSON UTF-8, chỉ https. Ngày giờ dạng ISO 8601 có múi giờ.

| API | Hàm trong `api.ts` | Dùng để | Giới hạn mặc định |
|---|---|---|---|
| `POST /auth/login` | `login` | Đăng nhập | 20 lượt/phút mỗi IP |
| `GET /me` | `getMe` | Tài khoản, thông báo, phiên bản kho | 30 lượt/phút |
| `POST /auth/logout` | `logout` | Đăng xuất, trả `204` | 60 lượt/phút mỗi IP |
| `GET /products` | `getProducts` | Danh sách kho, tối đa 100 sản phẩm mỗi trang | 60 lượt/phút |
| `GET /products/{id}/media` | `getMedia` | Link ảnh, video một sản phẩm | 180 lượt/phút |
| `GET /posts?since=` | `getPosts` | Lượt đăng của mọi máy, cũ trước mới sau, 500 lượt mỗi trang | 30 lượt/phút |

Giới hạn không ghi "mỗi IP" thì tính theo tài khoản. Người bán đổi được các số này và tắt được từng API.

Không gọi `POST /shops`, `POST /posts`, `POST /app/errors`, `GET /app/latest`: đó là việc của app Windows. Khai shop từ Mini App còn chiếm mất chỗ shop của khách.

Kiểu dữ liệu đầy đủ nằm cuối `api.ts`. Những điều kiểu dữ liệu không nói:

**`GET /me`**
- `expires_at: null` là không có hạn. `limits.*: null` là không giới hạn.
- `library.version` đổi khi kho có thay đổi, `library.count` là số sản phẩm.
- `config.contact` là cách liên hệ người bán, có thể trống.
- `config.settings`, `config.form` là cài đặt của app Windows, bỏ qua.
- `renew` chỉ có khi người bán bật tự gia hạn. **Không hiện trong Mini App**, lý do ở mục 6.

**`GET /products`**
- Gói Thường nhận 1 bộ `contents`, gói VIP nhận mọi bộ của đợt đang dùng.
- Danh sách **không có link ảnh**, chỉ có số lượng ở `media_counts`. Chỉ gọi `getMedia` khi mở chi tiết, đừng gọi cho cả danh sách.
- `name`, `description` có thể chứa mẫu `{cách 1|cách 2}`, có thể lồng nhau. App Windows chọn ngẫu nhiên khi đăng. Mini App lấy cách đầu tiên, từ trong ra ngoài.
- Trường chữ không có dữ liệu là `""`. `price`, `stock` có thể là `null`. Giá là đồng Việt Nam.

**`GET /products/{id}/media`**
- Gói Thường: 1 ảnh đại diện, 8 ảnh, tối đa 2 video. Máy chủ đã cắt sẵn.
- `url` thường là trang xem của Google Drive (`https://drive.google.com/file/d/<id>/view`), không đặt thẳng vào `<img>` được. Với link dạng này có thể thử `https://drive.google.com/thumbnail?id=<id>&sz=w800`. Địa chỉ này Google không cam kết và chưa được thử ở đây, nên phải có ảnh thay thế khi lỗi. Link không thuộc Drive thì dùng thẳng `url`.
- Người bán bật "Chỉ đưa ảnh kho cho shop được đăng" thì trả `409 SHOP_REQUIRED`. Hiện "Chưa xem được ảnh trên Mini App", các phần khác vẫn chạy.
- Không gửi header `X-App-Version`: máy chủ hiểu đó là phiên bản app Windows. Vì không gửi, khách VIP chỉ thấy ảnh thường, không thấy file kho VIP.

**`GET /posts`**
- `product_id: null` là sản phẩm khách tự thêm. `status`: `posted` là đã đăng, `exists` là shop có sẵn. Lượt lỗi không có trong danh sách.
- Muốn thấy lượt mới nhất phải đọc hết rồi đảo ngược. Lần làm mới sau gửi `since` bằng `next` lần trước.

### Lỗi

Mọi lỗi có dạng `{"error": {"code": "...", "message": "..."}}`. `api.ts` đổi thành `ApiError` có `status`, `code`, `message`, `extra`. Hiện nguyên văn `message`, trừ các dòng có ghi khác.

| HTTP | `code` | Mini App làm gì |
|---|---|---|
| 0 | `OFFLINE` | Mất mạng, hoặc máy chủ chưa mở CORS. Hiện nút Thử lại |
| 401 | `INVALID_CREDENTIALS` | Báo ở form đăng nhập |
| 401 | `TOKEN_INVALID`, `SIGNATURE_INVALID` | Về màn hình đăng nhập |
| 401 | `CLOCK_SKEW`, `REQUEST_REPLAYED` | `api.ts` tự ký lại và gọi lại một lần |
| 403 | `ACCOUNT_LOCKED` | Về màn hình đăng nhập |
| 403 | `ACCOUNT_EXPIRED` | Về màn hình đăng nhập. **Không hiện `message`** vì có thể kèm giá và số tài khoản. Ghi "Tài khoản đã hết hạn. Liên hệ người bán để được hỗ trợ." |
| 403 | `DEVICE_LIMIT` | Báo ở form đăng nhập |
| 403 | `IP_BLOCKED` | Hiện `message`, giữ phiên |
| 404 | `NOT_FOUND` | Sản phẩm không còn, quay lại danh sách |
| 409 | `SHOP_REQUIRED` | Xem phần ảnh ở trên |
| 422 | `INVALID_INPUT` | Hiện `message` |
| 426 | `APP_OUTDATED` | Lượt gọi thiếu chữ ký: lỗi lập trình, kiểm tra lại `api.ts` |
| 429 | `RATE_LIMITED` | Hiện `message`, không tự gọi lại liên tục |
| 503 | `API_DISABLED`, `MAINTENANCE`, `NEEDS_UPDATE` | Hiện `message`, giữ phiên |
| 5xx | khác | Hiện `message`, có nút Thử lại |

Sai mật khẩu 5 lần thì phải chờ 5 phút. Một IP gọi sai liên tục (mặc định 60 lần trong 10 phút) bị chặn 60 phút, nên đừng viết vòng lặp tự đăng nhập lại.

## 4. Lớp gọi API

| Gói | Phiên bản đã xem |
|---|---|
| `zmp-sdk` | 2.55.1 |
| `zmp-ui` | 1.11.15-2 |
| `zmp-cli` (cài toàn cục) | 4.0.8 |
| `@noble/curves` | 2.5.2 |
| `@noble/hashes` | 2.5.1 |

Tạo dự án bằng `zmp init`, giữ phiên bản React và Vite mà mẫu sinh ra, rồi cài thêm `npm i @noble/curves @noble/hashes`.

Dùng `@noble/curves` vì máy chủ cần chữ ký ECDSA P-256 dạng DER, còn `crypto.subtle` của trình duyệt trả dạng khác. Build báo lỗi `BigInt` thì đặt `build.target: "es2020"` trong `vite.config`.

**Địa chỉ máy chủ**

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
import { nativeStorage } from "zmp-sdk/apis";
import { p256 } from "@noble/curves/nist.js";
import { sha256 } from "@noble/hashes/sha2.js";
import { bytesToHex, hexToBytes, randomBytes, utf8ToBytes } from "@noble/hashes/utils.js";

const API_URL: string = import.meta.env.VITE_API_URL; // ví dụ https://api.tenmien.vn/v1, không có dấu / ở cuối
const KEY = "phien";

type Session = { deviceId: string; privateKey: string; token: string };

export class ApiError extends Error {
  constructor(public status: number, public code: string, message: string, public extra: Record<string, any> = {}) {
    super(message);
  }
}

// Khóa của máy tạo một lần rồi giữ mãi: đổi deviceId là tốn thêm một chỗ trong số máy của tài khoản.
// Đọc kho lỗi thì để lỗi văng ra, đừng tạo khóa mới đè lên khóa cũ.
function load(): Session {
  const raw = nativeStorage.getItem(KEY);
  if (raw) return JSON.parse(raw);
  const s = { deviceId: bytesToHex(randomBytes(16)), privateKey: bytesToHex(p256.utils.randomSecretKey()), token: "" };
  save(s);
  return s;
}
const save = (s: Session) => nativeStorage.setItem(KEY, JSON.stringify(s));

const base64 = (b: Uint8Array) => btoa(String.fromCharCode(...b));

// DER SubjectPublicKeyInfo của P-256 = phần đầu cố định + điểm 65 byte không nén.
const publicKey = (priv: Uint8Array) =>
  base64(new Uint8Array([...hexToBytes("3059301306072a8648ce3d020106082a8648ce3d030107034200"), ...p256.getPublicKey(priv, false)]));

let clockOffset = 0; // giây, chỉnh khi máy chủ báo CLOCK_SKEW

function sign(s: Session, method: string, pathAndQuery: string, body: string): Record<string, string> {
  const [path, query = ""] = pathAndQuery.split("?");
  const time = String(Math.floor(Date.now() / 1000) + clockOffset);
  const nonce = bytesToHex(randomBytes(16));
  const text = [method, path, query, time, nonce, bytesToHex(sha256(utf8ToBytes(body)))].join("\n");
  // noble tự băm SHA-256 trước khi ký; máy chủ cần dạng DER
  const signature = p256.sign(utf8ToBytes(text), hexToBytes(s.privateKey), { format: "der" });
  return { "X-Timestamp": time, "X-Nonce": nonce, "X-Signature": base64(signature) };
}

export async function call<T>(method: "GET" | "POST", path: string, data?: unknown, retry = true): Promise<T> {
  const s = load();
  const body = data === undefined ? "" : JSON.stringify(data);
  const headers: Record<string, string> = { Accept: "application/json", ...sign(s, method, path, body) };
  if (body) headers["Content-Type"] = "application/json";
  if (s.token) headers.Authorization = `Bearer ${s.token}`;

  let res: Response;
  try {
    res = await fetch(API_URL + path, { method, headers, body: body || undefined });
  } catch {
    throw new ApiError(0, "OFFLINE", "Không nối được máy chủ. Kiểm tra mạng rồi thử lại.");
  }
  if (res.status === 204) return undefined as T;
  const json = await res.json().catch(() => null);
  if (res.ok && json) return json;

  const { code = `HTTP_${res.status}`, message = "Máy chủ đang lỗi. Thử lại sau ít phút.", ...extra } = json?.error ?? {};
  if (retry && (code === "CLOCK_SKEW" || code === "REQUEST_REPLAYED")) {
    if (code === "CLOCK_SKEW") clockOffset = extra.server_time - Math.floor(Date.now() / 1000);
    return call<T>(method, path, data, false);
  }
  if (s.token && ["TOKEN_INVALID", "SIGNATURE_INVALID", "ACCOUNT_LOCKED", "ACCOUNT_EXPIRED"].includes(code)) save({ ...s, token: "" });
  throw new ApiError(res.status, code, message, extra);
}

export const hasSession = () => load().token !== "";

export async function login(username: string, password: string): Promise<Me> {
  save({ ...load(), token: "" });
  const s = load();
  const { token, ...me } = await call<Me & { token: string }>("POST", "/auth/login", {
    username, password, device_id: s.deviceId, device_name: "Zalo Mini App", app_version: "",
    public_key: publicKey(hexToBytes(s.privateKey)),
  });
  save({ ...s, token });
  return me;
}

export async function logout(): Promise<void> {
  await call("POST", "/auth/logout").catch(() => {});
  save({ ...load(), token: "" });
}

export const getMe = () => call<Me>("GET", "/me");
export const getMedia = (id: string) => call<Media>("GET", `/products/${id}/media`);

export async function getProducts(): Promise<Product[]> {
  const items: Product[] = [];
  for (let page = 1, total = 1; page <= total; page++) {
    const r = await call<{ total_pages: number; items: Product[] }>("GET", `/products?page=${page}&per_page=100`);
    items.push(...r.items);
    total = r.total_pages;
  }
  return items;
}

export async function getPosts(since = 0): Promise<{ items: Post[]; next: number }> {
  const items: Post[] = [];
  for (let more = true; more; ) {
    const r = await call<{ items: Post[]; next: number; more: boolean }>("GET", `/posts?since=${since}`);
    items.push(...r.items);
    since = r.next;
    more = r.more;
  }
  return { items, next: since };
}

export type Me = {
  account: {
    id: string; username: string; full_name: string;
    plan: "standard" | "vip" | "admin"; plan_name: string;
    expires_at: string | null; offline_hours: number;
    limits: { max_shops: number | null; max_images: number | null; max_videos: number | null; multi_content: boolean };
  };
  config: { version: string; contact: string; notices: { id: number; text: string; level: "info" | "warn" }[] };
  library: { version: string; count: number };
  renew?: { code: string; bank: string; account_no: string; account_name: string; prices: { months: number; amount: number; qr: string }[] };
};

export type Product = {
  id: string; batch: { id: string; name: string };
  contents: { name: string; description: string }[];
  media_counts: { covers: number; images: number; videos: number };
  price: number | null; stock: number | null;
  ingredients: string; pack_spec: string; weight: string; size: string; sku: string; brand: string; origin: string;
  shelf_life: string; maker_name: string; maker_address: string; product_line: string; category: string;
};

export type MediaFile = { id: string; name: string; url: string; private?: true };
export type Media = { covers: MediaFile[]; images: MediaFile[]; videos: MediaFile[] };

export type Post = {
  id: number; shop: string; product_id: string | null; name: string;
  status: "posted" | "exists"; message: string; at: string;
};
```

**Cách ký** (đã có trong `api.ts`, ghi lại để gỡ lỗi). Ký 6 dòng nối bằng `\n`, không xuống dòng ở cuối:

1. Phương thức: `GET`
2. Đường dẫn bỏ `/v1`: `/products`
3. Chuỗi sau dấu `?`, giữ nguyên từng ký tự. Không có thì để trống
4. `X-Timestamp`: giờ Unix tính bằng giây, lệch tối đa 300 giây
5. `X-Nonce`: 32 ký tự hex thường, mỗi lượt một mã mới
6. SHA-256 dạng hex của nội dung gửi lên. `GET` là SHA-256 của chuỗi rỗng

`/auth/login` cũng phải ký, bằng khóa riêng ứng với `public_key` gửi kèm. `/auth/logout` không bắt buộc ký.

**Lưu trữ**

- Mini App không có cookie, `localStorage`, `sessionStorage`. Dùng `nativeStorage`, cần `zmp-sdk` từ 2.43.0.
- Phải xin quyền Native Storage ở Mini App Center, mục Quyền Mini App. Chưa được duyệt thì chỉ người phát triển và quản trị app dùng được, khách khác gặp lỗi.
- Bộ nhớ này tối đa 5 MB, đầy thì Zalo xóa dữ liệu cũ nhất. **Chỉ lưu phiên đăng nhập.** Nếu lưu cả kho sản phẩm, phiên có thể bị xóa và khách mất thêm một chỗ máy.
- Mở bằng trình duyệt thường trên máy tính thì `nativeStorage` báo lỗi `-1404`. Chạy bằng `zmp start`, hoặc giả lập điện thoại có chữ `Zalo android/24120999` trong User-Agent.

## 5. Màn hình

Thanh dưới có 3 tab.

| Màn hình | Nội dung | API |
|---|---|---|
| Đăng nhập | Tên, mật khẩu, nút Đăng nhập. Chỉ hiện khi `hasSession()` là `false` hoặc phiên vừa bị ngắt | `login` |
| Tài khoản | Tên, gói, ngày hết hạn, số shop được dùng, thông báo (`warn` nổi bật hơn), cách liên hệ, nút Đăng xuất | `getMe`, `logout` |
| Kho | Tìm theo tên ngay trên máy, danh sách tên và số ảnh, video | `getProducts` |
| Chi tiết sản phẩm | Các bộ tên và mô tả, thông tin sản phẩm, ảnh | `getMedia` |
| Lượt đăng | Mới nhất trước: tên, mã shop, trạng thái, giờ | `getPosts` |

Để nhanh và ít gọi máy chủ:

- Mở app chỉ gọi `getMe`. Kho và lượt đăng tải khi khách mở tab đó.
- Giữ kho trong bộ nhớ suốt phiên mở app. Chỉ tải lại khi `library.version` khác lần tải trước.
- Quay lại app sau hơn 30 phút thì gọi `getMe` một lần, không hẹn giờ gọi liên tục.
- Ảnh dùng `loading="lazy"` và có kích thước cố định để trang không nhảy.

## 6. Quy định Zalo ảnh hưởng tới cách làm

- **Không bán hay gia hạn phần mềm trong Mini App.** Zalo cấm mua bán vật phẩm ảo, nội dung số chưa được phép, và app có thanh toán phải dùng Checkout SDK. Hiện bảng giá, số tài khoản hoặc mã QR từ `renew` dễ bị từ chối duyệt. Muốn làm thì hỏi Zalo trước.
- Không dẫn ra trang ngoài: không mở link Google Drive, không có nút tải app Windows.
- Không xin tên, ảnh, số điện thoại. Mini App này không cần các quyền đó.
- Vùng bấm tối thiểu 44 x 44 pt, tối đa 4 tab dưới, việc lâu hơn 300 ms phải có dấu hiệu đang tải.
- Gói tải lên tối đa 10 MB, mỗi file 3 MB. Ảnh trong app phải `import` để Vite đóng gói.

Tài liệu Zalo, đọc lại khi làm vì có thể đã đổi:
[gọi API](https://docs.zaloplatforms.com/docs/MA/intro/best-practices/call-restful-api),
[lỗi thường gặp](https://docs.zaloplatforms.com/docs/MA/intro/getting-started/frequently-solved-issues),
[xác thực người dùng](https://docs.zaloplatforms.com/docs/MA/intro/best-practices/authen-user),
[xin quyền](https://docs.zaloplatforms.com/docs/MA/intro/request-permission),
[kiểm duyệt](https://docs.zaloplatforms.com/docs/MA/intro/censorship-overview),
[phát hành](https://docs.zaloplatforms.com/docs/MA/intro/public-mini-program),
[Checkout SDK](https://docs.zaloplatforms.com/docs/MA/checkoutSdk/intro).

## 7. Kiểm tra trước khi coi là xong

- [ ] Sai mật khẩu, tài khoản hết hạn, vượt số máy: báo đúng câu, không treo
- [ ] Đóng Zalo rồi mở lại: vẫn còn đăng nhập, không tốn thêm máy ở trang quản trị
- [ ] Chỉnh giờ điện thoại lệch 1 tiếng: vẫn gọi được
- [ ] Tắt mạng rồi bật lại: có nút Thử lại và chạy tiếp
- [ ] Tài khoản Thường thấy 1 bộ tên, tài khoản VIP thấy đủ các bộ
- [ ] Không chỗ nào hiện giá gia hạn, số tài khoản, hay chữ `{a|b}` chưa xử lý
- [ ] Chạy trong Zalo trên cả Android và iPhone
