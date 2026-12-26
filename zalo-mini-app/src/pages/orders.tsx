import { useState } from "react";
import { Button, useNavigate } from "zmp-ui";
import { getOrders, type Order } from "../api";
import { Loading, LoadError, messageOf, money, Notice, Screen, StatusTag, useLoad } from "../ui";

export function OrdersPage() {
  const navigate = useNavigate();
  const first = useLoad(getOrders);
  const [more, setMore] = useState<{ items: Order[]; page: number }>({ items: [], page: 1 });
  const [moreState, setMoreState] = useState({ loading: false, error: "" });

  const loadMore = async () => {
    setMoreState({ loading: true, error: "" });
    try {
      const next = await getOrders(more.page + 1);
      setMore({ items: [...more.items, ...next.items], page: next.page });
      setMoreState({ loading: false, error: "" });
    } catch (e) {
      setMoreState({ loading: false, error: messageOf(e) });
    }
  };

  if (!first.data) {
    return (
      <Screen title="Đơn hàng" tabs>
        {first.error ? <LoadError error={first.error} onRetry={first.reload} /> : <Loading />}
      </Screen>
    );
  }
  // Có đơn mới giữa hai lần tải thì trang sau lặp lại đơn cuối trang trước.
  const orders = [...new Map([...first.data.items, ...more.items].map((o) => [o.code, o])).values()];
  return (
    <Screen title="Đơn hàng" tabs>
      {!orders.length && <Notice text="Bạn chưa có đơn nào." action="Xem sản phẩm" onAction={() => navigate("/", { replace: true, animate: false })} />}
      {orders.map((o) => (
        <button key={o.code} type="button" className="order" onClick={() => navigate(`/don-hang/${o.code}`)}>
          <span className="order-head">
            <b>{o.code}</b>
            <StatusTag status={o.status} />
          </span>
          <span className="line-name">
            {o.items[0]?.name}
            {o.items.length > 1 && ` và ${o.items.length - 1} sản phẩm khác`}
          </span>
          <span className="order-head">
            <span className="hint">{new Date(o.created_at).toLocaleDateString("vi-VN")}</span>
            <b className="price">{money(o.total)}</b>
          </span>
        </button>
      ))}
      {more.page < first.data.total_pages && (
        <div className="notice">
          {moreState.error && <p>{moreState.error}</p>}
          <Button size="medium" variant="secondary" loading={moreState.loading} onClick={loadMore}>
            Xem đơn cũ hơn
          </Button>
        </div>
      )}
    </Screen>
  );
}
