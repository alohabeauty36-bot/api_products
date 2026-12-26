import { useCallback, useEffect, useState, type ReactNode } from "react";
import { openPhone } from "zmp-sdk/apis";
import { Button, Header, Icon, Page, Spinner } from "zmp-ui";
import { ApiError, getProduct, getStore, type Order, type ProductDetail, type Store } from "./api";

export const money = (value: number) => `${value.toLocaleString("vi-VN")}đ`;
export const messageOf = (e: unknown) => (e instanceof ApiError ? e.message : "Zalo chưa phản hồi. Bạn thử lại nhé.");

/** Tải dữ liệu khi mở màn hình. reload giữ nội dung cũ trên màn hình cho tới khi có nội dung mới. */
export function useLoad<T>(fetcher: () => Promise<T>, deps: unknown[] = []) {
  const [state, setState] = useState<{ data?: T; error?: unknown; loading: boolean }>({ loading: true });
  const [turn, setTurn] = useState(0);
  useEffect(() => {
    let active = true;
    setState((s) => ({ ...s, error: undefined, loading: true }));
    fetcher().then(
      (data) => active && setState({ data, loading: false }),
      (error) => active && setState((s) => ({ ...s, error, loading: false })),
    );
    return () => {
      active = false;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [...deps, turn]);
  return { ...state, reload: useCallback(() => setTurn((n) => n + 1), []) };
}

/** Thông tin cửa hàng dùng ở nhiều màn hình, chỉ hỏi máy chủ một lần. Lỗi thì lần sau hỏi lại. */
let store: Promise<Store> | null = null;
export const loadStore = () =>
  (store ??= getStore().catch((e) => {
    store = null;
    throw e;
  }));

export type CartLine = { product_id: string; quantity: number; product: ProductDetail | null };

/** Giá mới nhất của từng món trong giỏ. product trống là sản phẩm không còn bán. */
export const loadCart = (items: { product_id: string; quantity: number }[]): Promise<CartLine[]> =>
  Promise.all(
    items.map(async (item) => ({
      ...item,
      product: await getProduct(item.product_id).catch((e) => {
        if (e instanceof ApiError && e.code === "NOT_FOUND") return null;
        throw e;
      }),
    })),
  );

export function Screen({ title, back = false, tabs = false, footer, children }: {
  title: string; back?: boolean; tabs?: boolean; footer?: ReactNode; children: ReactNode;
}) {
  return (
    <Page className={`screen${tabs ? " with-tabs" : ""}${footer ? " with-footer" : ""}`}>
      <Header title={title} showBackIcon={back} />
      {children}
      {footer && <div className="footer">{footer}</div>}
    </Page>
  );
}

export const Loading = () => (
  <div className="notice" role="status">
    <Spinner visible />
    <p>Đang tải</p>
  </div>
);

export function Notice({ text, action, onAction }: { text: string; action?: string; onAction?: () => void }) {
  return (
    <div className="notice">
      <p>{text}</p>
      {action && (
        <Button size="medium" variant="secondary" onClick={onAction}>
          {action}
        </Button>
      )}
    </div>
  );
}

export const LoadError = ({ error, onRetry }: { error: unknown; onRetry: () => void }) => (
  <Notice text={messageOf(error)} action="Thử lại" onAction={onRetry} />
);

/** Ảnh lấy từ Google Drive nên có lúc không tải được. */
export function Photo({ src, alt }: { src: string; alt: string }) {
  const [broken, setBroken] = useState("");
  return (
    <div className="photo">
      {src && broken !== src ? (
        <img src={src} alt={alt} loading="lazy" onError={() => setBroken(src)} />
      ) : (
        <Icon icon="zi-photo" className="photo-empty" />
      )}
    </div>
  );
}

export const Row = ({ label, children, strong }: { label: string; children: ReactNode; strong?: boolean }) => (
  <div className={`row${strong ? " strong" : ""}`}>
    <span>{label}</span>
    <span>{children}</span>
  </div>
);

export const CallStore = ({ phone }: { phone: string }) => (
  <Button fullWidth variant="secondary" prefixIcon={<Icon icon="zi-call" />} onClick={() => openPhone({ phoneNumber: phone }).catch(() => {})}>
    Gọi cửa hàng {phone}
  </Button>
);

const STATUS = { new: "Chờ xác nhận", confirmed: "Đã xác nhận", shipping: "Đang giao", done: "Đã giao", canceled: "Đã hủy" };
export const StatusTag = ({ status }: { status: Order["status"] }) => <span className={`tag tag-${status}`}>{STATUS[status]}</span>;
