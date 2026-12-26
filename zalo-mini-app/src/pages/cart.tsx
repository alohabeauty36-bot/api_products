import { Button, useNavigate } from "zmp-ui";
import { MAX_QUANTITY, useCart } from "../cart";
import { Loading, LoadError, loadCart, loadStore, money, Notice, Photo, Row, Screen, useLoad } from "../ui";

export function CartPage() {
  const navigate = useNavigate();
  const { items, setQuantity } = useCart();
  // Lấy lại giá mỗi lần mở giỏ; đổi số lượng thì không cần tải lại.
  const { data, error, reload } = useLoad(() => Promise.all([loadCart(items), loadStore()]));

  if (!items.length) {
    return (
      <Screen title="Giỏ hàng" tabs>
        <Notice text="Giỏ hàng đang trống." action="Xem sản phẩm" onAction={() => navigate("/", { replace: true, animate: false })} />
      </Screen>
    );
  }
  if (!data) {
    return (
      <Screen title="Giỏ hàng" tabs>
        {error ? <LoadError error={error} onRetry={reload} /> : <Loading />}
      </Screen>
    );
  }

  const [lines, store] = data;
  const shown = items.map((item) => ({ ...item, product: lines.find((l) => l.product_id === item.product_id)?.product ?? null }));
  const blocked = shown.some((l) => !l.product?.in_stock);
  const goods = shown.reduce((sum, l) => sum + (l.product?.price ?? 0) * l.quantity, 0);
  return (
    <Screen
      title="Giỏ hàng"
      tabs
      footer={
        <Button fullWidth disabled={blocked} onClick={() => navigate("/dat-hang")}>
          Đặt hàng
        </Button>
      }
    >
      <section>
        {shown.map(({ product_id, quantity, product }) => (
          <div key={product_id} className="line">
            <Photo src={product?.image ?? ""} alt="" />
            <div className="line-body">
              <span className="line-name">{product?.name ?? "Sản phẩm không còn bán"}</span>
              {product && <b className="price">{money(product.price)}</b>}
              {!product?.in_stock && <span className="error">{product ? "Hết hàng, bỏ khỏi giỏ để đặt món khác." : "Bỏ khỏi giỏ để đặt món khác."}</span>}
              <div className="line-tools">
                {product?.in_stock && (
                  <div className="stepper">
                    <button type="button" aria-label="Bớt một" disabled={quantity <= 1} onClick={() => setQuantity(product_id, quantity - 1)}>
                      −
                    </button>
                    <span aria-live="polite">{quantity}</span>
                    <button type="button" aria-label="Thêm một" disabled={quantity >= MAX_QUANTITY} onClick={() => setQuantity(product_id, quantity + 1)}>
                      +
                    </button>
                  </div>
                )}
                <button type="button" className="link" onClick={() => setQuantity(product_id, 0)}>
                  Xóa
                </button>
              </div>
            </div>
          </div>
        ))}
      </section>
      <section>
        <Row label="Tạm tính">{money(goods)}</Row>
        <Row label="Phí giao hàng">{money(store.shipping_fee)}</Row>
        <Row label="Tổng cộng" strong>
          {money(goods + store.shipping_fee)}
        </Row>
      </section>
    </Screen>
  );
}
