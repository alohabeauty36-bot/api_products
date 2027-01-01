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
 * Voucher là tin quảng cáo nên chỉ tặng khách đã tự tích đồng ý trong Mini App. Mỗi lần đồng ý hay từ chối là một dòng trong store_contacts, dòng mới nhất có hiệu lực,
 * dòng cũ giữ lại để chứng minh khách đã đồng ý lúc nào.
 */
class StoreCare
{
    /** Khách thân thiết: từ bấy nhiêu đơn đã giao và đã thu tiền. */
    public const LOYAL_ORDERS = 2;

    /** Lâu chưa quay lại: không đặt đơn nào trong bấy nhiêu ngày. */
    public const AWAY_DAYS = 60;

    /** Số tin ưu đãi nhiều nhất cho một khách trong một tháng. Khớp với tinUuDai trong src/features/store/policies.ts bên zalo-app-mini. */
    public const OFFERS_PER_MONTH = 2;

    /** Người ghi khi khách tự chọn trong Mini App. Cửa hàng không bỏ được lựa chọn này thay khách. */
    private const SELF = 'Khách';

    private const CHOICES = ['agree', 'stop'];

    private const BOUGHT = "status = 'done' and payment = 'paid'";

    /** Người mua gom theo mã khách. source: chỉ khách từng đặt đơn ở nguồn này. status: loyal, away xếp theo tiền hàng đã mua; agreed khách đồng ý nhận tin ưu đãi; còn lại ai mua gần nhất đứng trước. */
    public static function buyers(string $status, string $q, string $source = ''): Builder
    {
        $query = StoreOrder::query()->whereNull('erase_at')->when($q !== '', fn ($w) => $w->whereIn('buyer', StoreOrder::query()->search($q)->select('buyer')))
            ->when(isset(StoreOrder::SOURCES[$source]), fn ($w) => $w->whereIn('buyer', StoreOrder::query()->where('source', $source)->select('buyer')))
            ->selectRaw("buyer, max(id) as last_id, count(*) as orders, group_concat(distinct source order by source desc) as sources, sum(case when payment = 'paid' then total else 0 end) as spent, ".StoreOrder::BALANCE.' as balance,
                sum(case when '.self::BOUGHT.' then 1 else 0 end) as bought,
                sum(case when '.self::BOUGHT." then cast(total as signed) - cast(shipping_fee as signed) else 0 end) as goods,
                max(case when status <> 'canceled' then created_at end) as last_buy")
            ->groupBy('buyer');

        return match ($status) {
            'loyal' => $query->having('bought', '>=', self::LOYAL_ORDERS)->orderByDesc('goods')->orderByDesc('last_id'),
            'away' => $query->having('bought', '>=', 1)->having('last_buy', '<', now()->subDays(self::AWAY_DAYS))->orderByDesc('goods')->orderByDesc('last_id'),
            'agreed' => $query->whereIn('buyer', DB::table('store_contacts')->where('kind', 'agree')
                ->whereIn('id', DB::table('store_contacts')->whereIn('kind', self::CHOICES)->groupBy('buyer')->selectRaw('max(id)'))->select('buyer'))->orderByDesc('last_id'),
            default => $query->orderByDesc('last_id'),
        };
    }

    public static function count(string $status, string $q, string $source = ''): int
    {
        return DB::query()->fromSub(self::buyers($status, $q, $source)->reorder()->toBase(), 'b')->count();
    }

    /** Lần soạn tin gần nhất của từng khách, khách có đồng ý nhận tin ưu đãi không, tháng này còn tặng được mấy voucher. */
    public static function contacts(array $buyers): array
    {
        $rows = DB::table('store_contacts')->leftJoin('store_coupons', 'store_coupons.id', '=', 'store_contacts.coupon_id')->whereIn('store_contacts.buyer', $buyers)
            ->orderBy('store_contacts.id')->get(['store_contacts.*', 'store_coupons.code']);
        $used = StoreOrder::query()->whereIn('coupon_id', $rows->pluck('coupon_id')->filter())->where('status', '<>', 'canceled')->pluck('coupon_id')->flip();

        return $rows->groupBy('buyer')->map(function ($all) use ($used) {
            $last = $all->whereNotIn('kind', self::CHOICES)->last();
            $choice = $all->whereIn('kind', self::CHOICES)->last();

            return ['stopped' => $choice?->kind === 'stop', 'stopped_self' => $choice?->kind === 'stop' && $choice->by === self::SELF,
                'agreed_at' => $choice?->kind === 'agree' ? Carbon::parse($choice->created_at)->toIso8601String() : null,
                'offers_left' => max(0, self::OFFERS_PER_MONTH - $all->where('kind', 'voucher')->where('created_at', '>=', now()->startOfMonth()->toDateTimeString())->count()),
                'contact' => $last ? ['at' => Carbon::parse($last->created_at)->toIso8601String(), 'kind' => $last->kind, 'code' => (string) $last->code, 'used' => isset($used[$last->coupon_id])] : null];
        })->all();
    }

    /** Ghi lần nhắn này. Tặng voucher thì tạo mã chỉ khách này dùng được, Mini App của khách hiện mã đó ngay. */
    public static function contact(string $buyer, string $kind, string $by, int $discount = 0, int $min = 0, int $days = 0): ?StoreCoupon
    {
        return DB::transaction(function () use ($buyer, $kind, $by, $discount, $min, $days) {
            self::known($buyer);
            $choice = self::choice($buyer);
            if ($choice === 'stop') {
                throw ApiException::invalid('Khách này không muốn nhận tin. Khách bật lại trong Mini App, mục Tài khoản, thì mới soạn tin được.');
            }
            if ($kind === 'voucher' && $choice !== 'agree') {
                throw ApiException::invalid('Khách này chưa đồng ý nhận tin ưu đãi. Khách tích ô đồng ý khi đặt hàng, hoặc bật trong Mini App, mục Tài khoản, thì mới tặng voucher được.');
            }
            if ($kind === 'voucher' && DB::table('store_contacts')->where(['buyer' => $buyer, 'kind' => 'voucher'])->where('created_at', '>=', now()->startOfMonth())->count() >= self::OFFERS_PER_MONTH) {
                throw ApiException::invalid('Tháng này đã tặng khách '.self::OFFERS_PER_MONTH.' voucher, đủ mức đã hứa trong chính sách bảo mật. Sang tháng sau hãy tặng tiếp.');
            }
            $coupon = $kind === 'voucher' ? StoreCoupon::giveBuyer($buyer, 'TRIAN', 'Quà tri ân khách thân thiết', $discount, $min, $days) : null;
            self::record($buyer, $kind, $by, $coupon?->id);

            return $coupon;
        }, 3);
    }

    /** Khách nhắn cửa hàng là không muốn nhận tin, hoặc bỏ dấu đã đánh nhầm: khi đó lựa chọn trước của khách có hiệu lực lại. */
    public static function stop(string $buyer, bool $stopped, string $by): void
    {
        DB::transaction(function () use ($buyer, $stopped, $by) {
            self::known($buyer);
            DB::table('store_contacts')->where(['buyer' => $buyer, 'kind' => 'stop'])->where('by', '<>', self::SELF)->delete();
            if ($stopped) {
                self::record($buyer, 'stop', $by);
            }
        }, 3);
    }

    /** Khách có đang đồng ý nhận tin ưu đãi không. null: chưa có đơn nào nên chưa có gì để chọn. */
    public static function agreed(string $buyer): ?bool
    {
        return StoreOrder::query()->where('buyer', $buyer)->whereNull('erase_at')->exists() ? self::choice($buyer) === 'agree' : null;
    }

    /** Khách tự bật, tắt trong Mini App. */
    public static function choose(string $buyer, bool $agreed): void
    {
        DB::transaction(function () use ($buyer, $agreed) {
            self::known($buyer, 'Bạn chọn được sau khi đặt đơn đầu tiên.');
            $kind = $agreed ? 'agree' : 'stop';
            if (self::choice($buyer) !== $kind) {
                self::record($buyer, $kind, self::SELF);
            }
        }, 3);
    }

    /** Lựa chọn đang có hiệu lực: agree, stop, null là chưa hỏi. */
    private static function choice(string $buyer): ?string
    {
        return DB::table('store_contacts')->where('buyer', $buyer)->whereIn('kind', self::CHOICES)->orderByDesc('id')->value('kind');
    }

    /** Khóa đơn của khách, để không ghi thêm cho khách đang được xóa dữ liệu. */
    private static function known(string $buyer, string $message = 'Không còn dữ liệu của khách này. Tải lại trang để xem.'): void
    {
        StoreOrder::query()->where('buyer', $buyer)->whereNull('erase_at')->orderBy('id')->lockForUpdate()->first('id')
            ?? throw ApiException::notFound($message);
    }

    private static function record(string $buyer, string $kind, string $by, ?int $coupon = null): void
    {
        DB::table('store_contacts')->insert(['buyer' => $buyer, 'kind' => $kind, 'coupon_id' => $coupon, 'by' => mb_substr($by, 0, 100), 'created_at' => now()]);
    }
}
