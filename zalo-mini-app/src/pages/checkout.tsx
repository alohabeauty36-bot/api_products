import { useState } from "react";
import { Button, Input, useNavigate, useSnackbar } from "zmp-ui";
import { ApiError, createOrder, getPoints, pay, type NewOrder } from "../api";
import { useCart } from "../cart";
import { Loading, LoadError, loadCart, loadStore, messageOf, money, Notice, Row, Screen, useLoad } from "../ui";

const newRef = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, "0")).join("");

// Giữ tới khi đặt xong: mất mạng, thoát ra rồi vào lại vẫn gửi mã cũ nên không thành hai đơn.
let ref = newRef();

const METHODS: { id: NewOrder["method"]; name: string; about: string }[] = [
  { id: "cod", name: "Trả tiền khi nhận hàng", about: "Trả tiền mặt cho người giao hàng" },
  { id: "bank", name: "Chuyển khoản", about: "Có mã QR sau khi đặt, cửa hàng kiểm tra rồi giao" },
];
const methods = METHODS.filter((m) => m.id === "cod" || import.meta.env.VITE_CHUYEN_KHOAN !== "0");

export function CheckoutPage() {
  const navigate = useNavigate();
  const { openSnackbar } = useSnackbar();
  const { items, clear } = useCart();
  const cart = useLoad(() => Promise.all([loadCart(items), loadStore()]));
  const points = useLoad(getPoints);
  const [form, setForm] = useState({ name: "", phone: "", address: "", note: "" });
  const [method, setMethod] = useState<NewOrder["method"]>("cod");
  const [rewardId, setRewardId] = useState<number>();
  const [fields, setFields] = useState<Record<string, string>>({});
  const [sending, setSending] = useState(false);

  if (!cart.data) {
    return (
      <Screen title="Đặt hàng" back>
        {cart.error ? <LoadError error={cart.error} onRetry={cart.reload} /> : <Loading />}
      </Screen>
    );
  }

  const [lines, store] = cart.data;
  const goods = lines.reduce((sum, l) => sum + (l.product?.price ?? 0) * l.quantity, 0);
  const reward = points.data?.rewards.find((r) => r.id === rewardId);
  const total = goods - (reward?.discount ?? 0) + store.shipping_fee;

  const input = (key: keyof typeof form, field: string, label: string, maxLength: number, helperText?: string) => ({
    label,
    helperText,
    maxLength,
    value: form[key],
    status: fields[field] ? ("error" as const) : undefined,
    errorText: fields[field],
    onChange: (e: { target: { value: string } }) => {
      setForm({ ...form, [key]: e.target.value });
      setFields({ ...fields, [field]: "" });
    },
  });

  const submit = async () => {
    const receiver = { name: form.name.trim(), phone: form.phone.replace(/[\s.-]/g, ""), address: form.address.trim() };
    const wrong: Record<string, string> = {};
    if (!receiver.name) wrong["receiver.name"] = "Điền tên người nhận hàng.";
    if (!/^0\d{9}$/.test(receiver.phone)) wrong["receiver.phone"] = "Số điện thoại cần đủ 10 chữ số, bắt đầu bằng 0.";
    if (!receiver.address) wrong["receiver.address"] = "Điền địa chỉ để cửa hàng giao tới.";
    setFields(wrong);
    if (Object.keys(wrong).length) {
      openSnackbar({ type: "error", text: Object.values(wrong)[0] });
      return;
    }
    setSending(true);
    try {
      const order = await createOrder({ ref, method, items, receiver, note: form.note.trim(), ...(reward && { reward_id: reward.id }) });
      ref = newRef();
      clear();
      navigate(`/don-hang/${order.code}`, { replace: true });
      // Đóng hay lỗi màn hình thanh toán thì đơn vẫn còn, chi tiết đơn có nút Tiếp tục thanh toán.
      if (order.checkout) pay(order.checkout).catch(() => {});
    } catch (e) {
      setSending(false);
      openSnackbar({ type: "error", text: messageOf(e), duration: 5000 });
      const code = e instanceof ApiError ? e.code : "";
      if (code === "INVALID_INPUT") {
        const got = (e as ApiError).extra.fields ?? {};
        setFields(Object.fromEntries(Object.entries(got).map(([k, v]) => [k, String(Array.isArray(v) ? v[0] : v)])));
      } else if (code === "OUT_OF_STOCK") {
        navigate(-1);
      } else if (code === "REWARD_UNAVAILABLE") {
        setRewardId(undefined);
        points.reload();
      }
    }
  };

  return (
    <Screen
      title="Đặt hàng"
      back
      footer={
        <Button fullWidth loading={sending} disabled={sending} onClick={submit}>
          Đặt hàng, {money(total)}
        </Button>
      }
    >
      <section>
        <h2>Người nhận</h2>
        <Input {...input("name", "receiver.name", "Tên người nhận", 100)} />
        <Input {...input("phone", "receiver.phone", "Số điện thoại", 15, "Dùng để giao hàng và liên hệ về đơn")} inputMode="tel" />
        <Input {...input("address", "receiver.address", "Địa chỉ", 300, "Số nhà, đường, phường xã, tỉnh thành")} />
        <Input {...input("note", "note", "Ghi chú (không bắt buộc)", 300)} />
      </section>

      <section>
        <h2>Thanh toán</h2>
        {methods.map((m) => (
          <label key={m.id} className="choice">
            <input type="radio" name="method" checked={method === m.id} onChange={() => setMethod(m.id)} />
            <span>
              {m.name}
              <small>{m.about}</small>
            </span>
          </label>
        ))}
      </section>

      <section>
        <h2>Đổi điểm</h2>
        {points.data ? (
          <>
            <p className="hint">Bạn có {points.data.points.toLocaleString("vi-VN")} điểm. Mỗi đơn đổi được một món.</p>
            {!points.data.rewards.length && <p className="hint">Cửa hàng chưa có quà để đổi.</p>}
            {points.data.rewards.length > 0 && (
              <label className="choice">
                <input type="radio" name="reward" checked={!reward} onChange={() => setRewardId(undefined)} />
                <span>Không đổi điểm</span>
              </label>
            )}
            {points.data.rewards.map((r) => {
              const reason = !r.in_stock ? "Đã hết" : r.points > points.data!.points ? "Chưa đủ điểm" : r.discount >= goods ? "Cần mua thêm hàng" : "";
              return (
                <label key={r.id} className={`choice${reason ? " off" : ""}`}>
                  <input type="radio" name="reward" disabled={!!reason} checked={reward?.id === r.id} onChange={() => setRewardId(r.id)} />
                  <span>
                    {r.name}
                    <small>
                      {r.points.toLocaleString("vi-VN")} điểm{r.discount ? `, giảm ${money(r.discount)}` : ", quà gửi kèm đơn"}
                      {reason && `. ${reason}`}
                    </small>
                  </span>
                </label>
              );
            })}
          </>
        ) : points.error ? (
          <Notice text={messageOf(points.error)} action="Thử lại" onAction={points.reload} />
        ) : (
          <Loading />
        )}
      </section>

      <section>
        {lines.map((l) => (
          <Row key={l.product_id} label={`${l.product?.name ?? "Sản phẩm không còn bán"} x ${l.quantity}`}>
            {l.product && money(l.product.price * l.quantity)}
          </Row>
        ))}
        {reward && <Row label={reward.name}>{reward.discount ? `-${money(reward.discount)}` : "Quà tặng"}</Row>}
        <Row label="Phí giao hàng">{money(store.shipping_fee)}</Row>
        <Row label="Tổng cộng" strong>
          {money(total)}
        </Row>
      </section>
      <button type="button" className="link" onClick={() => navigate("/chinh-sach")}>
        Xem chính sách bán hàng và bảo mật
      </button>
    </Screen>
  );
}
