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
export const getPoints = () => callAsBuyer<Points>("GET", "/store/points");
export const getOrders = (page = 1) => callAsBuyer<Page<Order>>("GET", `/store/orders?page=${page}`);
export const getOrder = (code: string) => callAsBuyer<Order>("GET", `/store/orders/${code}`);

/** ref: mã ngẫu nhiên tạo khi mở màn hình đặt hàng, bấm lại hay mất mạng vẫn gửi mã cũ để không thành hai đơn. */
export const createOrder = (order: NewOrder) => callAsBuyer<Order>("POST", "/store/orders", order);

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
export type Points = {
  points: number; point_spend: number;
  rewards: { id: number; name: string; points: number; discount: number; in_stock: boolean }[];
};
export type NewOrder = {
  ref: string;
  method: "cod" | "bank";
  items: { product_id: string; quantity: number }[];
  receiver: { name: string; phone: string; address: string };
  note: string;
  reward_id?: number;
};
export type Order = {
  code: string; created_at: string;
  status: "new" | "confirmed" | "shipping" | "done" | "canceled";
  method: "cod" | "bank";
  payment: "unpaid" | "paid" | "refunded";
  items: { product_id: string; name: string; image: string; price: number; quantity: number }[];
  shipping_fee: number; total: number;
  points: number; points_used: number; reward: { id: number; name: string; discount: number } | null;
  receiver: { name: string; phone: string; address: string }; note: string;
  checkout: Checkout | null;
  bank: { bank: string; account_no: string; account_name: string; content: string; qr: string } | null;
};
export type Checkout = { amount: number; desc: string; item: { id: string; quantity: number; amount: number }[]; extradata: string; method: string; mac: string };
