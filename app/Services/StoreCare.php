<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\StoreCoupon;
use App\Models\StoreOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Chăm sóc khách cũ: ai mua nhiều, ai lâu chưa quay lại, tin cảm ơn và voucher tặng riêng.
 * Máy chủ chỉ tạo voucher và ghi lại; chủ cửa hàng tự gửi tin từ Zalo của mình. Không gửi tự động vì Zalo xếp tin tặng voucher vào loại hậu mãi,
 * có điều kiện, mẫu tin và khung giờ riêng, khác tin báo đơn ở ZaloMessage.
 */
class StoreCare
{
    /** Khách thân thiết: từ bấy nhiêu đơn đã giao và đã thu tiền. */
    public const LOYAL_ORDERS = 2;

    /** Lâu chưa quay lại: không đặt đơn nào trong bấy nhiêu ngày. */
    public const AWAY_DAYS = 60;

    private const BOUGHT = "status = 'done' and payment = 'paid'";

    /** Người mua gom theo tài khoản Zalo. status: loyal, away xếp theo tiền hàng đã mua; còn lại ai mua gần nhất đứng trước. */
    public static function buyers(string $status, string $q): Builder
    {
        $query = StoreOrder::query()->whereNull('erase_at')->when($q !== '', fn ($w) => $w->whereIn('buyer', StoreOrder::query()->search($q)->select('buyer')))
            ->selectRaw("buyer, max(id) as last_id, count(*) as orders, sum(case when payment = 'paid' then total else 0 end) as spent, ".StoreOrder::BALANCE.' as balance,
                sum(case when '.self::BOUGHT.' then 1 else 0 end) as bought,
                sum(case when '.self::BOUGHT." then cast(total as signed) - cast(shipping_fee as signed) else 0 end) as goods,
                max(case when status <> 'canceled' then created_at end) as last_buy")
            ->groupBy('buyer');

        return match ($status) {
            'loyal' => $query->having('bought', '>=', self::LOYAL_ORDERS)->orderByDesc('goods')->orderByDesc('last_id'),
            'away' => $query->having('bought', '>=', 1)->having('last_buy', '<', now()->subDays(self::AWAY_DAYS))->orderByDesc('goods')->orderByDesc('last_id'),
            default => $query->orderByDesc('last_id'),
        };
    }

    public static function count(string $status, string $q): int
    {
        return DB::query()->fromSub(self::buyers($status, $q)->reorder()->toBase(), 'b')->count();
    }

    /** Lần soạn tin gần nhất của từng khách, và khách nào không muốn nhận tin. */
    public static function contacts(array $buyers): array
    {
        $rows = DB::table('store_contacts')->leftJoin('store_coupons', 'store_coupons.id', '=', 'store_contacts.coupon_id')->whereIn('store_contacts.buyer', $buyers)
            ->orderBy('store_contacts.id')->get(['store_contacts.*', 'store_coupons.code']);
        $used = StoreOrder::query()->whereIn('coupon_id', $rows->pluck('coupon_id')->filter())->where('status', '<>', 'canceled')->pluck('coupon_id')->flip();

        return $rows->groupBy('buyer')->map(function ($all) use ($used) {
            $last = $all->where('kind', '<>', 'stop')->last();

            return ['stopped' => $all->contains('kind', 'stop'),
                'contact' => $last ? ['at' => Carbon::parse($last->created_at)->toIso8601String(), 'kind' => $last->kind, 'code' => (string) $last->code, 'used' => isset($used[$last->coupon_id])] : null];
        })->all();
    }

    /** Ghi lần nhắn này. Tặng voucher thì tạo mã chỉ khách này dùng được, Mini App của khách hiện mã đó ngay. */
    public static function contact(string $buyer, string $kind, string $by, int $discount = 0, int $min = 0, int $days = 0): ?StoreCoupon
    {
        return DB::transaction(function () use ($buyer, $kind, $by, $discount, $min, $days) {
            self::known($buyer);
            if (DB::table('store_contacts')->where(['buyer' => $buyer, 'kind' => 'stop'])->exists()) {
                throw ApiException::invalid('Khách này đã báo không muốn nhận tin. Khi khách đồng ý lại thì bỏ đánh dấu ở cửa sổ của khách rồi soạn tin.');
            }
            $coupon = $kind === 'voucher' ? StoreCoupon::giveBuyer($buyer, 'TRIAN', 'Quà tri ân khách thân thiết', $discount, $min, $days) : null;
            self::record($buyer, $kind, $by, $coupon?->id);

            return $coupon;
        }, 3);
    }

    /** Khách nhắn không muốn nhận tin nữa, hoặc đồng ý nhận lại. */
    public static function stop(string $buyer, bool $stopped, string $by): void
    {
        DB::transaction(function () use ($buyer, $stopped, $by) {
            self::known($buyer);
            DB::table('store_contacts')->where(['buyer' => $buyer, 'kind' => 'stop'])->delete();
            if ($stopped) {
                self::record($buyer, 'stop', $by);
            }
        }, 3);
    }

    /** Khóa đơn của khách, để không ghi thêm cho khách đang được xóa dữ liệu. */
    private static function known(string $buyer): void
    {
        StoreOrder::query()->where('buyer', $buyer)->whereNull('erase_at')->orderBy('id')->lockForUpdate()->first('id')
            ?? throw ApiException::notFound('Không còn dữ liệu của khách này. Tải lại trang để xem.');
    }

    private static function record(string $buyer, string $kind, string $by, ?int $coupon = null): void
    {
        DB::table('store_contacts')->insert(['buyer' => $buyer, 'kind' => $kind, 'coupon_id' => $coupon, 'by' => mb_substr($by, 0, 100), 'created_at' => now()]);
    }
}
