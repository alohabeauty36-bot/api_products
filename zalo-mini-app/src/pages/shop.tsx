import { useCallback, useEffect, useRef, useState } from "react";
import { useNavigate } from "zmp-ui";
import { ApiError, getProducts, type ProductCard } from "../api";
import { Loading, LoadError, loadStore, money, Notice, Photo, Screen, useLoad } from "../ui";

type List = { items: ProductCard[]; page: number; total: number };

// Giữ ngoài màn hình để chuyển tab không phải tải lại, và quay lại đúng chỗ đang xem.
let saved: List = { items: [], page: 0, total: 1 };
let savedScroll = 0;

export function ShopPage() {
  const navigate = useNavigate();
  const store = useLoad(loadStore);
  const [list, setList] = useState(saved);
  const [error, setError] = useState<unknown>();
  const busy = useRef(false);
  const end = useRef<HTMLDivElement>(null);

  const loadMore = useCallback(async () => {
    if (busy.current || saved.page >= saved.total) return;
    busy.current = true;
    setError(undefined);
    try {
      const next = await getProducts(saved.page + 1);
      const known = new Set(saved.items.map((p) => p.id));
      saved = { items: [...saved.items, ...next.items.filter((p) => !known.has(p.id))], page: next.page, total: next.total_pages };
      setList(saved);
    } catch (e) {
      setError(e);
    } finally {
      busy.current = false;
    }
  }, []);

  // Còn thấy cuối danh sách thì tải tiếp, kể cả khi trang vừa tải chưa đầy màn hình.
  useEffect(() => {
    if (list.page >= list.total || error) return;
    const watcher = new IntersectionObserver(([e]) => e.isIntersecting && loadMore(), { rootMargin: "400px" });
    watcher.observe(end.current!);
    return () => watcher.disconnect();
  }, [list, error, loadMore]);

  useEffect(() => {
    const page = document.querySelector(".screen")!;
    page.scrollTop = savedScroll;
    const remember = () => (savedScroll = page.scrollTop);
    page.addEventListener("scroll", remember, { passive: true });
    return () => page.removeEventListener("scroll", remember);
  }, []);

  const closed = [error, store.error].find((e) => e instanceof ApiError && e.code === "STORE_CLOSED");
  return (
    <Screen title={store.data?.name || "Cửa hàng"} tabs>
      {closed ? (
        <Notice text={(closed as ApiError).message} />
      ) : (
        <>
          <div className="grid">
            {list.items.map((p) => (
              <button key={p.id} type="button" className="card" onClick={() => navigate(`/san-pham/${encodeURIComponent(p.id)}`)}>
                <Photo src={p.image} alt="" />
                <span className="card-line">{p.product_line}</span>
                <span className="card-name">{p.name}</span>
                <span className="card-foot">
                  <b className="price">{money(p.price)}</b>
                  {!p.in_stock && <span className="tag">Hết hàng</span>}
                </span>
              </button>
            ))}
          </div>
          <div ref={end}>
            {error ? <LoadError error={error} onRetry={loadMore} /> : list.page < list.total && <Loading />}
          </div>
          {list.page > 0 && !list.items.length && <Notice text="Cửa hàng chưa có sản phẩm nào. Bạn quay lại sau nhé." />}
          {list.items.length > 0 && list.page >= list.total && (
            <button type="button" className="link" onClick={() => navigate("/chinh-sach")}>
              Chính sách và thông tin cửa hàng
            </button>
          )}
        </>
      )}
    </Screen>
  );
}
