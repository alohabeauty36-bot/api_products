<?php

namespace App\Services;

use App\Models\StoreOrder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Hạng thành viên và giới thiệu bạn bè. Mọi con số tính từ đơn đã giao và đã thu tiền, không có bảng điểm riêng. */
class StoreLoyalty
{
    /** Số đơn gần nhất của người giới thiệu được so số điện thoại. */
    private const PHONES = 50;

    /** Các hạng cửa hàng đang bật, thấp trước. from: tiền hàng đã mua, bonus: phần trăm điểm cộng thêm. */
    public static function levels(): array
    {
        $c = Store::config();

        return array_values(array_filter([['name' => 'Bạc', 'from' => $c['silver_from'], 'bonus' => $c['silver_bonus']], ['name' => 'Vàng', 'from' => $c['gold_from'], 'bonus' => $c['gold_bonus']]],
            fn ($l) => $l['from'] > 0 && $l['bonus'] > 0));
    }

    /** Hạng của khách để Mini App hiện, null là cửa hàng không bật. current trống là chưa có hạng. */
    public static function tier(string $buyer): ?array
    {
        if (! $levels = self::levels()) {
            return null;
        }
        $spent = (int) StoreOrder::query()->where(['buyer' => $buyer, 'status' => 'done', 'payment' => 'paid'])->sum(DB::raw('cast(total as signed) - cast(shipping_fee as signed)'));

        return ['spent' => $spent, 'current' => self::reached($levels, $spent)['name'] ?? '', 'levels' => $levels];
    }

    /** Phần trăm điểm cộng thêm của khách. */
    public static function bonus(string $buyer): int
    {
        $tier = self::tier($buyer);

        return $tier ? self::reached($tier['levels'], $tier['spent'])['bonus'] ?? 0 : 0;
    }

    /** Tên hạng theo tiền hàng đã mua, '' là chưa có hạng. */
    public static function name(int $spent): string
    {
        return self::reached(self::levels(), $spent)['name'] ?? '';
    }

    private static function reached(array $levels, int $spent): ?array
    {
        return collect($levels)->last(fn ($l) => $spent >= $l['from']);
    }

    /** Để Mini App giới thiệu, null là cửa hàng không bật. */
    public static function referral(): ?array
    {
        ['referral_points' => $points, 'referral_min' => $min] = Store::config();

        return $points > 0 ? ['points' => $points, 'min_goods' => $min] : null;
    }

    /** Khách đã nhận ít nhất một đơn mới giới thiệu được, để tài khoản lập ra chỉ để lấy điểm không dùng được. */
    private static function canRefer(string $buyer): bool
    {
        return StoreOrder::query()->where(['buyer' => $buyer, 'status' => 'done'])->exists();
    }

    /** Mã giới thiệu và kết quả. code trống là khách chưa nhận đơn nào. */
    public static function referralOf(string $buyer): array
    {
        $friends = StoreOrder::query()->where('referrer', $buyer)->where('status', '<>', 'canceled')->where('payment', '<>', 'refunded')
            ->selectRaw("coalesce(sum(case when status = 'done' and payment = 'paid' then 1 else 0 end), 0) as joined, count(*) as n, coalesce(sum(case when status = 'done' and payment = 'paid' then referral_points else 0 end), 0) as earned")->toBase()->first();

        return ['code' => self::referral() && self::canRefer($buyer) ? self::code($buyer) : '', 'joined' => (int) $friends->joined, 'waiting' => (int) ($friends->n - $friends->joined), 'earned' => (int) $friends->earned];
    }

    private static function code(string $buyer): string
    {
        $find = fn () => DB::table('store_referrals')->where('buyer', $buyer)->value('code');
        while (! $code = $find()) {
            try {
                DB::table('store_referrals')->insert(['buyer' => $buyer, 'code' => Store::randomCode(8)]);
            } catch (UniqueConstraintViolationException) {
                // mở hai màn hình cùng lúc, hoặc trùng mã người khác: hỏi lại
            }
        }

        return $code;
    }

    /**
     * Người giới thiệu cho đơn đầu tiên của khách. Gọi trong transaction đặt đơn, trước khi tạo đơn.
     * Mã sai, khách cũ, tự giới thiệu mình (cùng tài khoản hoặc cùng số điện thoại) thì bỏ qua, đơn vẫn đặt bình thường.
     */
    public static function referrerFor(string $buyer, string $code, string $phone, int $goods): ?string
    {
        $offer = self::referral();
        if (! $offer || $code === '' || $goods < $offer['min_goods']) {
            return null;
        }
        $referrer = DB::table('store_referrals')->where('code', strtoupper($code))->value('buyer');
        if ($referrer === null || $referrer === $buyer || ! self::canRefer($referrer) || ! StoreOrder::isFirst($buyer, true)) {
            return null;
        }
        $phones = StoreOrder::query()->where('buyer', $referrer)->latest('id')->limit(self::PHONES)->get(['id', 'phone'])->pluck('phone');

        return $phones->contains($phone) ? null : $referrer;
    }
}
