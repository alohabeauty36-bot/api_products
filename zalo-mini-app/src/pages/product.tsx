import { Button, useNavigate, useParams, useSnackbar } from "zmp-ui";
import { getProduct } from "../api";
import { MAX_PRODUCTS, MAX_QUANTITY, useCart } from "../cart";
import { Loading, LoadError, money, Photo, Row, Screen, useLoad } from "../ui";

export function ProductPage() {
  const { id = "" } = useParams();
  const navigate = useNavigate();
  const { openSnackbar } = useSnackbar();
  const { items, setQuantity } = useCart();
  const { data: p, error, reload } = useLoad(() => getProduct(encodeURIComponent(id)), [id]);

  const add = () => {
    const now = items.find((i) => i.product_id === id)?.quantity ?? 0;
    if (now >= MAX_QUANTITY || (!now && items.length >= MAX_PRODUCTS)) {
      openSnackbar({ type: "warning", text: now ? `Mỗi sản phẩm đặt tối đa ${MAX_QUANTITY}.` : `Mỗi đơn tối đa ${MAX_PRODUCTS} sản phẩm khác nhau.` });
      return;
    }
    setQuantity(id, now + 1);
    openSnackbar({
      type: "success",
      text: "Đã thêm vào giỏ",
      action: { text: "Xem giỏ", close: true, onClick: () => navigate("/gio-hang") },
    });
  };

  const details: [string, string][] = p
    ? [
        ["Thành phần", p.ingredients],
        ["Quy cách", p.pack_spec],
        ["Khối lượng", p.weight],
        ["Thương hiệu", p.brand],
        ["Xuất xứ", p.origin],
        ["Hạn dùng", p.shelf_life],
        ["Nhà sản xuất", p.maker_name],
        ["Địa chỉ sản xuất", p.maker_address],
      ]
    : [];

  return (
    <Screen
      title="Sản phẩm"
      back
      footer={
        p && (
          <Button fullWidth disabled={!p.in_stock} onClick={add}>
            {p.in_stock ? "Thêm vào giỏ" : "Hết hàng"}
          </Button>
        )
      }
    >
      {p ? (
        <>
          <div className="gallery">
            {(p.images.length ? p.images : [p.image]).map((src, i) => (
              <Photo key={i} src={src} alt={i ? "" : p.name} />
            ))}
          </div>
          {p.images.length > 1 && <p className="hint center">Vuốt ngang để xem {p.images.length} ảnh</p>}
          <section>
            <h1>{p.name}</h1>
            <b className="price big">{money(p.price)}</b>
          </section>
          {p.description && <section className="prose">{p.description}</section>}
          {details.some(([, value]) => value) && (
            <section>
              <h2>Thông tin sản phẩm</h2>
              {details.map(
                ([label, value]) =>
                  value && (
                    <Row key={label} label={label}>
                      {value}
                    </Row>
                  ),
              )}
            </section>
          )}
        </>
      ) : error ? (
        <LoadError error={error} onRetry={reload} />
      ) : (
        <Loading />
      )}
    </Screen>
  );
}
