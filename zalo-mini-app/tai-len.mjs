// Hỏi thông tin cửa hàng, đóng gói rồi tải Mini App lên Zalo. Mở bằng tai-len-zalo.bat, hoặc "npm run tai-len".
// Câu trả lời lưu ở .env (ID và mã đăng nhập Zalo) và .env.production.local; cả hai không đưa vào git.
import { spawnSync } from "node:child_process";
import { existsSync, readFileSync, writeFileSync } from "node:fs";
import { createInterface } from "node:readline/promises";
import { fileURLToPath } from "node:url";
import { parseEnv } from "node:util";

const ZMP = "npx --yes zmp-cli@4.0.8";
process.chdir(fileURLToPath(new URL(".", import.meta.url)));

const read = (file) => (existsSync(file) ? parseEnv(readFileSync(file, "utf8")) : {});
const write = (file, values, quote = "") => writeFileSync(file, Object.entries(values).map(([k, v]) => `${k}=${quote}${v}${quote}\n`).join(""));
const run = (command) => spawnSync(command, { shell: true, stdio: "inherit" }).status === 0;
const stop = (text) => {
  console.error(`\n${text}`);
  process.exit(1);
};

/** check trả câu báo lỗi, hoặc '' khi đúng. */
async function ask(rl, label, old, clean, check) {
  for (;;) {
    const typed = (await rl.question(`${label}${old ? ` [${old}]` : ""}: `)).trim();
    const value = clean(typed || old || "");
    const problem = await check(value);
    if (!problem) return value;
    console.log(`  ${problem}`);
  }
}

const cleanUrl = (text) => {
  const url = text.replace(/\/+$/, "");
  return !url || url.endsWith("/v1") ? url : `${url}/v1`;
};

async function checkServer(url) {
  if (!/^https:\/\/[^\s"]+$/.test(url)) return "Địa chỉ phải bắt đầu bằng https://, ví dụ https://api.tenmien.vn";
  try {
    const res = await fetch(`${url}/store`, { headers: { Accept: "application/json" }, signal: AbortSignal.timeout(20000) });
    const json = await res.json();
    if (res.ok && typeof json.shipping_fee === "number") {
      console.log(`  Đã nối được cửa hàng "${json.name}".`);
      return "";
    }
    if (json.error?.code === "STORE_CLOSED") {
      console.log("  Nối được máy chủ, nhưng cửa hàng đang đóng. Vào trang quản trị, Bán lẻ, Cài đặt cửa hàng, tích Mở cửa hàng.");
      return "";
    }
    return `Máy chủ báo: ${json.error?.message ?? `lỗi ${res.status}`}. Kiểm tra địa chỉ, và máy chủ đã có phần Bán lẻ chưa.`;
  } catch {
    return "Không gọi được máy chủ ở địa chỉ này. Kiểm tra lại địa chỉ và mạng.";
  }
}

const plain = (text) => text.replace(/["$`\\]/g, "");
const required = (value) => (value ? "" : "Ô này bắt buộc, Zalo kiểm tra khi duyệt.");

const zalo = read(".env");
const shop = read(".env.production.local");
const rl = createInterface({ input: process.stdin, output: process.stdout });
rl.on("SIGINT", () => stop("Đã dừng, chưa tải gì lên."));
console.log("Bấm Enter để giữ giá trị trong ngoặc vuông.\n");
const APP_ID = await ask(rl, "Mini App ID", zalo.APP_ID, plain, (v) => (/^\d{6,}$/.test(v) ? "" : "ID chỉ gồm chữ số, xem ở trang quản lý Mini App."));
const values = {
  VITE_API_URL: await ask(rl, "Địa chỉ máy chủ API", shop.VITE_API_URL, cleanUrl, checkServer),
  VITE_DON_VI: await ask(rl, "Tên đơn vị bán hàng, đúng như giấy phép", shop.VITE_DON_VI, plain, required),
  VITE_DIA_CHI: await ask(rl, "Địa chỉ đơn vị", shop.VITE_DIA_CHI, plain, required),
};
const yesNo = (v) => (/^[ck]$/.test(v) ? "" : "Gõ c (có) hoặc k (không).");
const lower = (v) => v.toLowerCase();
const bank = await ask(rl, "Cho khách chọn chuyển khoản, khi Zalo đã bật cách này cho bạn (c/k)", shop.VITE_CHUYEN_KHOAN === "1" ? "c" : "k", lower, yesNo);
const review = await ask(rl, "Tải bản để gửi Zalo duyệt? c: gửi duyệt được, k: chỉ để xem thử (c/k)", "k", lower, yesNo);
rl.close();

write(".env.production.local", { ...values, VITE_CHUYEN_KHOAN: bank === "c" ? "1" : "0" }, '"');
// Mã đăng nhập gắn với một Mini App, đổi ID thì phải đăng nhập lại.
write(".env", zalo.APP_ID === APP_ID && zalo.ZMP_TOKEN ? { APP_ID, ZMP_TOKEN: zalo.ZMP_TOKEN } : { APP_ID });

console.log("\nĐang cài thư viện...");
if (!run("npm ci --no-audit --no-fund")) stop("Không cài được thư viện. Kiểm tra mạng rồi chạy lại.");
if (!run("npm run build")) stop("Đóng gói bị lỗi, chưa tải gì lên. Gửi phần chữ ở trên cho người viết phần mềm.");

function login() {
  console.log("\nChọn dòng 1 rồi quét mã bằng Zalo của tài khoản quản lý Mini App.");
  run(`${ZMP} login`);
  if (!read(".env").ZMP_TOKEN) stop("Chưa đăng nhập được Zalo, chưa tải gì lên. Chạy lại rồi quét mã trong vòng 60 giây.");
}
const upload = () => run(`${ZMP} deploy -p${review === "c" ? " -t" : ""}`);

const hadToken = !!read(".env").ZMP_TOKEN;
if (!hadToken) login();
if (!upload()) {
  // Mã đăng nhập cũ có hạn dùng: đăng nhập lại một lần rồi thử tiếp.
  if (!hadToken) stop("Chưa tải lên được. Lý do nằm ở phần chữ phía trên.");
  write(".env", { APP_ID });
  login();
  if (!upload()) stop("Chưa tải lên được. Lý do nằm ở phần chữ phía trên.");
}
console.log(
  review === "c"
    ? "\nXong. Mở trang quản lý Mini App, Quản lý phiên bản, Danh sách phiên bản, chọn bản vừa tải rồi gửi xét duyệt."
    : "\nXong. Quét mã QR ở trên bằng Zalo để xem thử. Khi ổn, chạy lại và chọn c để tải bản gửi duyệt.",
);
