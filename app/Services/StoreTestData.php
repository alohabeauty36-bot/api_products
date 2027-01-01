<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\StoreCoupon;
use App\Models\StoreOrder;
use App\Models\StoreReview;
use App\Models\StoreVariant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Xóa hẳn đơn đặt thử theo từng người mua, khác StoreErasure (khách thật yêu cầu xóa, vẫn giữ mã đơn, số tiền cho kế toán).
 * Điểm, doanh thu, lượt dùng mã, hàng bán chạy đều tính từ đơn nên xóa đơn là hết. Thêm bảng ghi theo đơn hoặc người mua thì xóa cả ở đây.
 */
class StoreTestData
{
    /** Số người xóa nhiều nhất trong một lần. */
    public const MAX = 200;

    public static function buyers(string $status, string $q): Builder
    {
        $bank = "exists (select 1 from payments where payments.store_order_id = store_orders.id)";

        return StoreOrder::query()->when($q !== '', fn ($w) => $w->whereIn('buyer', StoreOrder::query()->search($q)->select('buyer')))
            ->selectRaw("buyer, max(id) as last_id, count(*) as orders, min(created_at) as first_at, sum(case when payment = 'paid' then total else 0 end) as paid, sum(case when $bank then 1 else 0 end) as bank")
            ->groupBy('buyer')->when($status === 'bank', fn ($w) => $w->having('bank', '>', 0))->orderByDesc('last_id');
    }

    public static function count(string $status, string $q): int
    {
        return DB::query()->fromSub(self::buyers($status, $q)->reorder()->toBase(), 'b')->count();
    }

    /** @return array{buyers: int, orders: int, reviews: int, payments: int, missed: list<string>} missed: món phải tự cộng kho */
    public static function delete(array $buyers, int $expected, bool $restock, string $by): array
    {
        $result = DB::transaction(function () use ($buyers, $expected, $restock) {
            $orders = StoreOrder::query()->whereIn('buyer', $buyers)->orderBy('id')->lockForUpdate()->get();
            if ($orders->count() !== $expected) {
                throw new ApiException(409, 'ORDERS_CHANGED', "Những người này đang có {$orders->count()} đơn, khác $expected đơn bạn vừa xem. Danh sách đã tải lại, xem lại rồi chọn lại.");
            }
            $missed = $restock ? self::restock($orders->where('status', '<>', 'canceled')) : [];
            $ids = $orders->pluck('id')->all();
            $codes = $orders->pluck('code')->flip();
            // Khoản đã khớp với đơn, và khoản chưa khớp hoặc đã bỏ qua mà nội dung ghi mã của đơn này
            $loose = DB::table('payments')->whereIn('status', ['unmatched', 'ignored'])->where('content', 'like', '%DH%')->get(['id', 'content'])
                ->filter(fn ($p) => $codes->has(StorePayment::orderCode($p->content)))->pluck('id');
            $payments = DB::table('payments')->where(fn ($w) => $w->whereIn('store_order_id', $ids)->orWhereIn('id', $loose))->delete();
            $reviews = StoreReview::query()->whereIn('buyer', $buyers)->delete();
            StoreCoupon::query()->where(fn ($w) => $w->whereIn('buyer', $buyers)->orWhereIn('order_id', $ids))->delete();
            foreach (['store_referrals', 'store_contacts', 'store_accounts'] as $table) {
                DB::table($table)->whereIn('buyer', $buyers)->delete();
            }
            DB::table('store_spins')->whereIn('order_id', $ids)->delete();
            StoreOrder::query()->whereIn('referrer', $buyers)->whereNotIn('buyer', $buyers)->update(['referrer' => null]);     // bạn bè được giới thiệu vẫn giữ điểm của họ
            StoreOrder::query()->whereIn('id', $ids)->delete();        // lịch sử đơn xóa theo khóa ngoại

            return ['codes' => $codes->keys(), 'buyers' => $orders->unique('buyer')->count(), 'orders' => count($ids), 'reviews' => $reviews, 'payments' => $payments, 'missed' => $missed];
        }, 3);
        // Đơn không còn nên lịch sử đơn cũng mất: để lại dấu vết ở nhật ký, chỉ có mã đơn. Mức warning vì hosting chỉ ghi từ mức này
        foreach ($result['codes']->chunk(100) as $part) {
            Log::warning("$by đã xóa dữ liệu test, các đơn: ".$part->implode(', '));
        }
        unset($result['codes']);

        return $result;
    }

    /** Trả hàng và quà của các đơn chưa hủy về kho; đơn đã hủy thì lúc hủy đã xử lý kho rồi. Cộng theo thứ tự sản phẩm để không khóa chéo với đơn đang đặt. */
    private static function restock(iterable $orders): array
    {
        $sums = [];
        $rewards = [];
        foreach ($orders as $order) {
            foreach ($order->items as $i) {
                $variant = $i['variant_id'] ?? null;
                $row = &$sums[$i['product_id'].'|'.$variant];
                $row = ['product' => $i['product_id'], 'variant' => $variant, 'name' => $i['name'], 'n' => ($row['n'] ?? 0) + $i['quantity']];
                unset($row);
            }
            if ($id = $order->reward['id'] ?? 0) {
                $rewards[$id] = ($rewards[$id] ?? 0) + 1;
            }
        }
        ksort($sums);
        $missed = [];
        foreach ($sums as $s) {
            if (! StoreVariant::restock($s['product'], $s['variant'], $s['n'])) {
                $missed[] = "{$s['name']} x {$s['n']}";
            }
        }
        foreach ($rewards as $id => $n) {
            DB::table('store_rewards')->where('id', $id)->increment('stock', $n);       // quà không giới hạn số lượng thì stock trống, cộng vẫn trống
        }

        return $missed;
    }
}
