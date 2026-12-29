<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\StoreCoupon;
use App\Models\StoreOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Vòng quay trúng mã giảm giá: đơn đã giao được quay một lượt, lượt nào cũng trúng. Kết quả do máy chủ rút đúng tỉ lệ đã báo cho khách.
 * Mức chi trong tháng tính theo tổng số tiền giảm của các mã đã trúng, dù khách chưa dùng.
 */
class StoreWheel
{
    /** Khách quay được trong số ngày này sau khi nhận hàng. */
    public const SPIN_DAYS = 14;

    /** Số lượt đang chờ trả về cho Mini App nhiều nhất. */
    private const LIST = 20;

    /** Vòng quay để Mini App hiện, null là đang tắt hoặc hết mức chi tháng này. rate: phần trăm trúng. */
    public static function show(): ?array
    {
        $c = Store::config();
        // Không đủ tiền cho giải lớn nhất thì đóng cả vòng quay, không lặng lẽ bỏ giải đó: tỉ lệ khách thấy phải luôn đúng
        if (! $c['wheel_on'] || ! $c['wheel_prizes'] || self::spent() + max(array_column($c['wheel_prizes'], 'discount')) > $c['wheel_budget']) {
            return null;
        }

        return ['prizes' => $c['wheel_prizes'], 'days' => $c['wheel_days']];
    }

    /** Tổng tiền giảm của các mã đã trúng trong tháng này. */
    public static function spent(): int
    {
        return (int) DB::table('store_spins')->where('created_at', '>=', now()->startOfMonth())->sum('discount');
    }

    /** Đơn còn lượt quay của một khách. Đơn đã được tặng quà cảm ơn thì không quay nữa. */
    public static function waiting(string $buyer): Builder
    {
        return StoreOrder::query()->where(['buyer' => $buyer, 'status' => 'done'])->where('payment', '<>', 'refunded')->where('done_at', '>', now()->subDays(self::SPIN_DAYS))
            ->whereNotExists(fn ($q) => $q->from('store_spins')->whereColumn('store_spins.order_id', 'store_orders.id'))
            ->whereNotExists(fn ($q) => $q->from('store_coupons')->whereColumn('store_coupons.order_id', 'store_orders.id'));
    }

    /** Mã các đơn còn lượt quay, đơn sắp hết hạn quay trước. */
    public static function codes(string $buyer): array
    {
        return self::show() ? self::waiting($buyer)->orderBy('done_at')->limit(self::LIST)->pluck('code')->all() : [];
    }

    /** Quay cho một đơn. Mất mạng rồi gửi lại thì nhận đúng mã đã trúng, không quay lần hai. */
    public static function spin(string $buyer, string $code): StoreCoupon
    {
        $coupon = DB::transaction(function () use ($buyer, $code) {
            DB::table('settings')->where('name', 'store_json')->lockForUpdate()->first();       // mọi lượt quay lần lượt, để không vượt mức chi tháng
            $order = StoreOrder::query()->where('buyer', $buyer)->lockForUpdate()->firstWhere('code', $code)
                ?? throw ApiException::notFound('Không tìm thấy đơn này trong tài khoản Zalo của bạn.');
            if ($won = StoreCoupon::query()->where(['order_id' => $order->id, 'buyer' => $buyer])->first()) {
                return $won;
            }
            if (! self::waiting($buyer)->whereKey($order->id)->exists()) {
                throw new ApiException(409, 'WHEEL_UNAVAILABLE', 'Đơn này không còn lượt quay. Mỗi đơn đã giao quay được một lượt, trong '.self::SPIN_DAYS.' ngày.');
            }
            if (! $wheel = self::show()) {
                return StoreCoupon::thank($order);      // hết mức chi sau khi khách nhận hàng: tặng quà cảm ơn thay thế, nếu cửa hàng có đặt
            }
            $prize = self::draw($wheel['prizes']);
            DB::table('store_spins')->insert(['order_id' => $order->id, 'discount' => $prize['discount'], 'created_at' => now()]);
            $order->log('Khách', 'Quay trúng mã giảm '.number_format($prize['discount'], 0, ',', '.').'đ');

            return StoreCoupon::give($order, 'QUAY', 'Quà vòng quay', $prize['discount'], $prize['min_goods'], $wheel['days']);
        }, 3);

        return $coupon ?? throw new ApiException(409, 'WHEEL_UNAVAILABLE', 'Vòng quay tháng này đã hết quà. Bạn quay lại vào tháng sau nhé.');
    }

    /** Rút một giải. Tổng tỉ lệ luôn là 100, đã kiểm tra khi lưu. */
    private static function draw(array $prizes): array
    {
        $n = random_int(1, 100);
        foreach ($prizes as $prize) {
            if (($n -= $prize['rate']) <= 0) {
                return $prize;
            }
        }

        return $prizes[0];
    }
}
