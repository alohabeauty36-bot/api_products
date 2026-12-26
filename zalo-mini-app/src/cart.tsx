import { createContext, useContext, useEffect, useState, type ReactNode } from "react";
import { nativeStorage } from "zmp-sdk/apis";
import type { NewOrder } from "./api";

type CartItem = NewOrder["items"][number];
type Cart = { items: CartItem[]; setQuantity: (productId: string, quantity: number) => void; clear: () => void };

export const MAX_QUANTITY = 99;
export const MAX_PRODUCTS = 50;
const KEY = "gio-hang";

// Quyền Native Storage chưa được Zalo duyệt thì đọc ghi báo lỗi: giỏ vẫn dùng được, chỉ mất khi đóng app.
function load(): CartItem[] {
  try {
    return JSON.parse(nativeStorage.getItem(KEY) || "[]");
  } catch {
    return [];
  }
}

const Context = createContext<Cart>(null!);
export const useCart = () => useContext(Context);

export function CartProvider({ children }: { children: ReactNode }) {
  const [items, setItems] = useState(load);
  useEffect(() => {
    try {
      nativeStorage.setItem(KEY, JSON.stringify(items));
    } catch {
      // xem chú thích ở load
    }
  }, [items]);

  /** Số lượng 0 là bỏ khỏi giỏ. */
  const setQuantity = (product_id: string, quantity: number) =>
    setItems((old) => {
      const item = { product_id, quantity: Math.min(quantity, MAX_QUANTITY) };
      if (quantity <= 0) return old.filter((i) => i.product_id !== product_id);
      return old.some((i) => i.product_id === product_id) ? old.map((i) => (i.product_id === product_id ? item : i)) : [...old, item];
    });

  return <Context.Provider value={{ items, setQuantity, clear: () => setItems([]) }}>{children}</Context.Provider>;
}
