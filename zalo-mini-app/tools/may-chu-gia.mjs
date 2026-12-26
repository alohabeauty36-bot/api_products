// Máy chủ giả lập phần bán lẻ (docs/ZALO_MINI_APP.md) để xem Mini App trên máy tính. Dữ liệu nằm trong bộ nhớ.
import { createServer } from "node:http";

const PORT = Number(process.env.PORT ?? 8788);
const LINES = ["Trà", "Cà phê", "Ngũ cốc", "Khác"];
const product = (n) => ({
  id: `SP${n}`, name: `${LINES[n % 4]} mẫu số ${n} gói 500g`, image: n % 5 ? `http://127.0.0.1:${PORT}/anh/${n}.svg` : "",
  price: 45000 + n * 5000, in_stock: n !== 3, product_line: LINES[n % 4],
});
const products = Array.from({ length: 27 }, (_, i) => product(i + 1));
const detail = (p) => ({
  ...p, description: `Mô tả của ${p.name}.\n\nPha với 200 ml nước nóng.`, images: p.image ? [p.image, p.image] : [],
  ingredients: "Thành phần mẫu", pack_spec: "Gói 500g", weight: "500g", brand: "", origin: "Việt Nam", shelf_life: "12 tháng", maker_name: "Cơ sở Mẫu", maker_address: "",
});
const rewards = [
  { id: 1, name: "Voucher 20.000đ", points: 50, discount: 20000, in_stock: true },
  { id: 2, name: "Ly sứ", points: 80, discount: 0, in_stock: true },
  { id: 3, name: "Voucher 500.000đ", points: 100, discount: 500000, in_stock: true },
  { id: 4, name: "Bình giữ nhiệt", points: 900, discount: 0, in_stock: true },
];
const orders = [];
let points = 120;

const fail = (status, code, message, extra = {}) => [status, { error: { code, message, ...extra } }];
const page = (list, n) => [200, { page: n, total_pages: Math.max(1, Math.ceil(list.length / 20)), items: list.slice((n - 1) * 20, n * 20) }];
const show = ({ ref, ...o }) => o;

function create(data) {
  const old = orders.find((o) => o.ref === data.ref);
  if (old) return [200, show(old)];
  if (!/^0\d{9}$/.test(data.receiver.phone)) return fail(422, "INVALID_INPUT", "Thông tin chưa đúng.", { fields: { "receiver.phone": ["Số điện thoại cần đủ 10 chữ số, bắt đầu bằng 0."] } });
  const items = data.items.map((i) => ({ ...products.find((p) => p.id === i.product_id), ...i }));
  const gone = items.find((i) => !i.in_stock);
  if (gone) return fail(409, "OUT_OF_STOCK", `${gone.name} không còn đủ số lượng bạn chọn. Giảm số lượng hoặc bỏ khỏi giỏ.`, { product_id: gone.id });
  const goods = items.reduce((sum, i) => sum + i.price * i.quantity, 0);
  const reward = rewards.find((r) => r.id === data.reward_id) ?? null;
  if (reward && (reward.points > points || reward.discount >= goods)) return fail(409, "REWARD_UNAVAILABLE", "Bạn chưa đủ điểm để đổi món này. Chọn món ít điểm hơn hoặc đặt hàng không đổi điểm.");
  points -= reward?.points ?? 0;
  const code = `DH${orders.length + 1001}`;
  const total = goods - (reward?.discount ?? 0) + 25000;
  const order = {
    ref: data.ref, code, created_at: new Date().toISOString(), status: "new", method: data.method, payment: "unpaid",
    items: items.map(({ product_id, name, image, price, quantity }) => ({ product_id, name, image, price, quantity })),
    shipping_fee: 25000, total, points: Math.floor((total - 25000) / 10000), points_used: reward?.points ?? 0,
    reward: reward && { id: reward.id, name: reward.name, discount: reward.discount }, receiver: data.receiver, note: data.note,
    checkout: { amount: total, desc: `Đơn hàng ${code}`, item: [], extradata: "{}", method: "{}", mac: "mau" },
    bank: data.method === "bank" ? { bank: "Vietcombank", account_no: "0123456789", account_name: "CUA HANG MAU", content: code, qr: `MA QR MAU ${code} ${total}` } : null,
  };
  orders.unshift(order);
  return [200, show(order)];
}

function answer(method, path, query, data, token) {
  const id = decodeURIComponent(path.split("/").pop());
  if (path === "/v1/store") return [200, { name: "Cửa hàng Mẫu", phone: "0900000000", shipping_fee: 25000 }];
  if (path === "/v1/store/products") return page(products, Number(query.get("page") ?? 1));
  if (path.startsWith("/v1/store/products/")) {
    const found = products.find((p) => p.id === id);
    return found ? [200, detail(found)] : fail(404, "NOT_FOUND", "Sản phẩm này không còn bán. Bạn xem sản phẩm khác nhé.");
  }
  if (path === "/v1/store/login") return [200, { token: "phien-mau" }];
  if (token !== "Bearer phien-mau") return fail(401, "TOKEN_INVALID", "Phiên đã hết hạn.");
  if (path === "/v1/store/points") return [200, { points, point_spend: 10000, rewards }];
  if (path === "/v1/store/orders") return method === "POST" ? create(data) : page(orders.map(show), Number(query.get("page") ?? 1));
  const order = orders.find((o) => o.code === id);
  return order ? [200, show(order)] : fail(404, "NOT_FOUND", "Không tìm thấy đơn này trong tài khoản Zalo của bạn.");
}

createServer(async (req, res) => {
  const url = new URL(req.url, "http://localhost");
  if (url.pathname.startsWith("/anh/")) {
    const hue = (parseInt(url.pathname.slice(5), 10) * 47) % 360;
    res.writeHead(200, { "Content-Type": "image/svg+xml" });
    res.end(`<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" fill="hsl(${hue} 30% 82%)"/><rect x="3" y="2" width="4" height="6" rx=".5" fill="hsl(${hue} 35% 40%)"/></svg>`);
    return;
  }
  let body = "";
  for await (const chunk of req) body += chunk;
  const [status, json] = answer(req.method, url.pathname, url.searchParams, body ? JSON.parse(body) : null, req.headers.authorization);
  res.writeHead(status, { "Content-Type": "application/json; charset=utf-8" });
  res.end(JSON.stringify(json));
}).listen(PORT, "127.0.0.1", () => console.log(`Máy chủ giả lập: http://127.0.0.1:${PORT}/v1`));
