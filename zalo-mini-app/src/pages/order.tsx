import QRCode from "qrcode";
import { useEffect, useState } from "react";
import { events, EventName } from "zmp-sdk/apis";
import { Button, useNavigate, useParams, useSnackbar } from "zmp-ui";
import { getOrder, pay, type Order } from "../api";
import { CallStore, Loading, LoadError, loadStore, money, Photo, Row, Screen, StatusTag, useLoad } from "../ui";

const paymentText = (o: Order) =>
  o.payment === "paid" ? "Đã thanh toán" : o.payment === "refunded" ? "Đã hoàn tiền" : o.method === "cod" ? "Trả tiền khi nhận hàng" : "Chờ chuyển khoản";

export function OrderPage() {
  const { code = "" } = useParams();
  const navigate = useNavigate();
  const { openSnackbar } = useSnackbar();
  const { data: order, error, loading, reload } = useLoad(() => getOrder(code), [code]);
  const store = useLoad(loadStore);
  const [settling, setSettling] = useState(false);

  // Khách vừa xong màn hình thanh toán: Zalo báo máy chủ có thể chậm vài giây, nên hỏi lại một lần sau 10 giây.
  useEffect(() => {
    let timer = 0;
    const done = () => {
      setSettling(true);
      reload();
      clearTimeout(timer);
      timer = window.setTimeout(() => {
        setSettling(false);
        reload();
      }, 10000);
    };
    events.on(EventName.PaymentDone, done);
    return () => {
      events.off(EventName.PaymentDone, done);
      clearTimeout(timer);
    };
  }, [reload]);

  const back = () => navigate("/don-hang", { replace: true });
  if (!order) {
    return (
      <Screen title="Chi tiết đơn" back>
        {error ? <LoadError error={error} onRetry={reload} /> : <Loading />}
      </Screen>
    );
  }

  const checkout = settling ? null : order.checkout;
  const earned = order.status === "done" && order.payment === "paid";
  return (
    <Screen
      title={`Đơn ${order.code}`}
      back
      footer={
        checkout ? (
          <Button
            fullWidth
            onClick={() => pay(checkout).catch(() => openSnackbar({ type: "error", text: "Chưa mở được màn hình thanh toán của Zalo. Thử lại hoặc gọi cửa hàng." }))}
          >
            Tiếp tục thanh toán
          </Button>
        ) : (
          <Button fullWidth variant="secondary" loading={loading} onClick={reload}>
            Cập nhật trạng thái
          </Button>
        )
      }
    >
      <section>
        <div className="order-head">
          <StatusTag status={order.status} />
          <span className="hint">{new Date(order.created_at).toLocaleString("vi-VN", { dateStyle: "short", timeStyle: "short" })}</span>
        </div>
        {order.status === "new" && <p>Đã đặt hàng, cửa hàng sẽ gọi xác nhận.</p>}
        <Row label="Thanh toán">{paymentText(order)}</Row>
      </section>

      {order.bank && <Bank bank={order.bank} total={order.total} />}

      <section>
        <h2>Sản phẩm</h2>
        {order.items.map((i) => (
          <div key={i.product_id} className="line">
            <Photo src={i.image} alt="" />
            <div className="line-body">
              <span className="line-name">{i.name}</span>
              <span className="order-head">
                <span className="hint">
                  {money(i.price)} x {i.quantity}
                </span>
                <b>{money(i.price * i.quantity)}</b>
              </span>
            </div>
          </div>
        ))}
        {order.reward && (
          <Row label={`${order.reward.name} (${order.points_used.toLocaleString("vi-VN")} điểm)`}>
            {order.reward.discount ? `-${money(order.reward.discount)}` : "Quà tặng"}
          </Row>
        )}
        <Row label="Phí giao hàng">{money(order.shipping_fee)}</Row>
        <Row label="Tổng cộng" strong>
          {money(order.total)}
        </Row>
        {order.points > 0 && order.status !== "canceled" && order.payment !== "refunded" && (
          <p className="hint">
            {earned ? `Đã cộng ${order.points.toLocaleString("vi-VN")} điểm` : `Được ${order.points.toLocaleString("vi-VN")} điểm khi hoàn tất đơn`}
          </p>
        )}
      </section>

      <section>
        <h2>Người nhận</h2>
        <p>
          {order.receiver.name}, {order.receiver.phone}
        </p>
        <p>{order.receiver.address}</p>
        {order.note && <p className="hint">Ghi chú: {order.note}</p>}
      </section>

      {store.data?.phone && (
        <section>
          <p className="hint">Cần đổi hoặc hủy đơn, gọi cho cửa hàng.</p>
          <CallStore phone={store.data.phone} />
        </section>
      )}
      <button type="button" className="link" onClick={back}>
        Xem tất cả đơn hàng
      </button>
    </Screen>
  );
}

function Bank({ bank, total }: { bank: NonNullable<Order["bank"]>; total: number }) {
  const { openSnackbar } = useSnackbar();
  const [qr, setQr] = useState("");
  useEffect(() => {
    QRCode.toDataURL(bank.qr, { width: 480, margin: 2 }).then(setQr, () => setQr(""));
  }, [bank.qr]);

  const copy = async (label: string, value: string) => {
    const ok = await copyText(value);
    openSnackbar(ok ? { type: "success", text: `Đã chép ${label}` } : { type: "error", text: `Không chép được. ${value}` });
  };
  const lines: [string, string, string][] = [
    ["Số tài khoản", "số tài khoản", bank.account_no],
    ["Số tiền", "số tiền", String(total)],
    ["Nội dung", "nội dung", bank.content],
  ];
  return (
    <section>
      <h2>Chuyển khoản</h2>
      {qr && <img className="qr" src={qr} alt={`Mã QR chuyển ${money(total)} vào tài khoản ${bank.account_no}`} />}
      <Row label="Ngân hàng">{bank.bank}</Row>
      <Row label="Chủ tài khoản">{bank.account_name}</Row>
      {lines.map(([label, short, value]) => (
        <div key={label} className="row">
          <span>{label}</span>
          <button type="button" className="copy" onClick={() => copy(short, value)}>
            {label === "Số tiền" ? money(total) : value} <u>Chép</u>
          </button>
        </div>
      ))}
      <p className="hint">Ghi đúng nội dung để cửa hàng nhận ra khoản tiền của bạn.</p>
    </section>
  );
}

/** Một số máy chặn navigator.clipboard trong Zalo nên có cách chép cũ dự phòng. */
async function copyText(value: string) {
  try {
    await navigator.clipboard.writeText(value);
    return true;
  } catch {
    const box = document.createElement("textarea");
    box.value = value;
    box.readOnly = true;
    box.style.cssText = "position:fixed;opacity:0";
    document.body.append(box);
    box.select();
    const ok = document.execCommand("copy");
    box.remove();
    return ok;
  }
}
