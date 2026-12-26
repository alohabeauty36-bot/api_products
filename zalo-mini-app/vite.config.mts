import react from "@vitejs/plugin-react";
import { defineConfig, loadEnv } from "vite";
import zaloMiniApp from "zmp-vite-plugin";

export default defineConfig(({ command, mode }) => {
  const env = loadEnv(mode, process.cwd());
  const missing = ["VITE_API_URL", "VITE_DON_VI", "VITE_DIA_CHI"].filter((key) => !env[key]);
  if (command === "build" && missing.length) {
    throw new Error(`Thiếu ${missing.join(", ")}. Chạy "npm run tai-len" để điền, hoặc xem README.md.`);
  }
  return {
    base: "",
    plugins: [react(), zaloMiniApp()],
    // Trên máy tính gọi API qua proxy nên không cần CORS. Mặc định là máy chủ giả lập (npm run may-chu-gia).
    server: { proxy: { "/v1": { target: process.env.MAY_CHU ?? "http://127.0.0.1:8788", changeOrigin: true } } },
  };
});
