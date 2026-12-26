import { App as ZaloApp, BottomNavigation, Icon, Route, SnackbarProvider, useLocation, useNavigate, ZMPRouter } from "zmp-ui";
import { Routes } from "react-router-dom";
import { CartProvider, useCart } from "./cart";
import { CartPage } from "./pages/cart";
import { CheckoutPage } from "./pages/checkout";
import { OrderPage } from "./pages/order";
import { OrdersPage } from "./pages/orders";
import { PointsPage } from "./pages/points";
import { PolicyPage } from "./pages/policy";
import { ProductPage } from "./pages/product";
import { ShopPage } from "./pages/shop";

export function App() {
  return (
    <ZaloApp theme="light">
      <SnackbarProvider>
        <CartProvider>
          <ZMPRouter>
            <Routes>
              <Route path="/" element={<ShopPage />} />
              <Route path="/san-pham/:id" element={<ProductPage />} />
              <Route path="/gio-hang" element={<CartPage />} />
              <Route path="/dat-hang" element={<CheckoutPage />} />
              <Route path="/don-hang" element={<OrdersPage />} />
              <Route path="/don-hang/:code" element={<OrderPage />} />
              <Route path="/diem" element={<PointsPage />} />
              <Route path="/chinh-sach" element={<PolicyPage />} />
              <Route path="*" element={<ShopPage />} />
            </Routes>
            <Tabs />
          </ZMPRouter>
        </CartProvider>
      </SnackbarProvider>
    </ZaloApp>
  );
}

function Tabs() {
  const { pathname } = useLocation();
  const navigate = useNavigate();
  const { items } = useCart();
  const count = items.reduce((sum, i) => sum + i.quantity, 0);
  if (!["/", "/gio-hang", "/don-hang", "/diem"].includes(pathname)) return null;
  return (
    <BottomNavigation fixed activeKey={pathname} onChange={(key) => navigate(key, { replace: true, animate: false })}>
      <BottomNavigation.Item key="/" label="Cửa hàng" icon={<Icon icon="zi-home" />} />
      <BottomNavigation.Item
        key="/gio-hang"
        label="Giỏ hàng"
        icon={
          <span className="tab-icon">
            <Bag />
            {count > 0 && <b className="badge">{count > 99 ? "99+" : count}</b>}
          </span>
        }
      />
      <BottomNavigation.Item key="/don-hang" label="Đơn hàng" icon={<Icon icon="zi-note" />} />
      <BottomNavigation.Item key="/diem" label="Điểm" icon={<Icon icon="zi-star" />} />
    </BottomNavigation>
  );
}

/** Bộ biểu tượng của Zalo không có hình túi mua hàng. */
const Bag = () => (
  <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
    <path d="M5 8h14l1 12H4L5 8Z" />
    <path d="M8.5 10.5V7a3.5 3.5 0 0 1 7 0v3.5" />
  </svg>
);
