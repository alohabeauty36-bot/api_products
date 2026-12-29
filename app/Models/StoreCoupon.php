<?php

namespace App\Models;

use App\Exceptions\ApiException;
use App\Services\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** Mã giảm giá bán lẻ: mã của cửa hàng (buyer trống) và quà cảm ơn tặng riêng một khách. Mỗi đơn chỉ dùng một: mã, quà đổi điểm hoặc ưu đãi đơn đầu tiên. */
class StoreCoupon extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['discount' => 'integer', 'min_goods' => 'integer', 'ends_at' => 'datetime', 'total_limit' => 'integer', 'buyer_limit' => 'integer',
        'listed' => 'boolean', 'active' => 'boolean'];

    /** Bỏ dấu cách, viết hoa, để khách gõ thế nào cũng nhận. */
    public static function clean(string $code): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', '', $code));
    }

    /** Lượt đã dùng, đơn hủy thì trả lại lượt. */
    public function orders(): Builder
    {
        return StoreOrder::query()->where('coupon_id', $this->id)->where('status', '<>', 'canceled');
    }

    /** Mã còn hiệu lực, chưa xét số lượt. */
    public function scopeRunning(Builder $query): void
    {
        $query->where('active', true)->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    /** Lý do khách này không dùng được mã, '' là dùng được. buyer trống: khách chưa đăng nhập nên chỉ xét phần chung. */
    public function problem(string $buyer): string
    {
        return match (true) {
            ! $this->active || ($this->buyer !== null && $this->buyer !== $buyer) => 'Mã này không dùng được. Kiểm tra lại mã hoặc chọn mã khác.',
            $this->ends_at?->isPast() ?? false => 'Mã này đã hết hạn. Bạn chọn mã khác nhé.',
            $this->total_limit !== null && $this->orders()->count() >= $this->total_limit => 'Mã này đã hết lượt. Bạn chọn mã khác nhé.',
            $buyer !== '' && $this->orders()->where('buyer', $buyer)->count() >= $this->buyer_limit => 'Bạn đã dùng hết lượt của mã này. Bạn chọn mã khác nhé.',
            default => '',
        };
    }

    /** Mã để khách chọn: quà của riêng khách trước, rồi mã cửa hàng công khai, giảm nhiều đứng trước. */
    public static function forBuyer(string $buyer): Collection
    {
        return self::query()->running()->where(fn ($w) => $w->where(fn ($q) => $q->whereNull('buyer')->where('listed', true))->when($buyer !== '', fn ($q) => $q->orWhere('buyer', $buyer)))
            ->orderByRaw('buyer is null')->orderByDesc('discount')->orderBy('id')->limit(50)->get()->filter(fn (self $c) => $c->problem($buyer) === '')->values();
    }

    /** Giữ mã tới hết transaction, để các đơn cùng dùng một mã đi lần lượt. Gọi trước mọi câu đọc khác. */
    public static function hold(string $code): void
    {
        self::query()->where('code', self::clean($code))->lockForUpdate()->first('id');
    }

    /** Thu lại quà của một đơn đã trả hàng hoặc hoàn tiền. Đơn đã dùng quà giữ nguyên. */
    public static function takeBack(StoreOrder $order): void
    {
        self::query()->where('order_id', $order->id)->delete();
    }

    /** Dùng mã cho đơn đang đặt, trong transaction đã gọi hold. shown: số tiền giảm khách đang thấy. */
    public static function redeem(string $code, string $buyer, int $goods, int $shown): self
    {
        $coupon = self::query()->where('code', self::clean($code))->lockForUpdate()->first();
        $problem = match (true) {
            ! $coupon => 'Không có mã này. Kiểm tra lại mã hoặc chọn mã khác.',
            ($text = $coupon->problem($buyer)) !== '' => $text,
            $goods < $coupon->min_goods || $goods <= $coupon->discount => 'Mã này cần đơn từ '.number_format(max($coupon->min_goods, $coupon->discount + 1), 0, ',', '.').'đ tiền hàng. Mua thêm hoặc bỏ mã.',
            $coupon->discount < $shown => 'Mức giảm của mã này vừa thay đổi. Chọn lại mã rồi xem lại tổng tiền.',
            default => '',
        };
        if ($problem !== '') {
            throw new ApiException(409, 'COUPON_UNAVAILABLE', $problem);
        }

        return $coupon;
    }

    /** Quà cảm ơn khi đơn này giao xong. null là cửa hàng không tặng, hoặc đơn đã có quà. */
    public static function thank(StoreOrder $order): ?self
    {
        ['thanks_discount' => $discount, 'thanks_min' => $min, 'thanks_days' => $days] = Store::config();

        return $discount > 0 && self::query()->where('order_id', $order->id)->doesntExist() ? self::give($order, 'CAMON', 'Quà cảm ơn mua lại', $discount, $min, $days) : null;
    }

    /** Tặng riêng khách của đơn này một mã cho đơn sau. Mỗi đơn một mã. */
    public static function give(StoreOrder $order, string $prefix, string $name, int $discount, int $min, int $days): self
    {
        return self::giveBuyer($order->buyer, $prefix, $name, $discount, $min, $days, $order->id);
    }

    /** Tặng riêng một khách, dùng một lần. order: đơn được tặng quà, trống là chủ cửa hàng tự tặng (StoreCare). */
    public static function giveBuyer(string $buyer, string $prefix, string $name, int $discount, int $min, int $days, ?int $order = null): self
    {
        do {
            $code = $prefix.Store::randomCode(6);
        } while (self::query()->where('code', $code)->exists());

        return self::query()->create(['code' => $code, 'name' => $name, 'discount' => $discount, 'min_goods' => $min, 'ends_at' => now()->addDays($days)->endOfDay(),
            'buyer_limit' => 1, 'listed' => false, 'active' => true, 'buyer' => $buyer, 'order_id' => $order]);
    }

    /** mine: quà tặng riêng khách này. */
    public function toApi(): array
    {
        return ['code' => $this->code, 'name' => $this->name, 'discount' => $this->discount, 'min_goods' => $this->min_goods, 'ends_at' => $this->ends_at?->toIso8601String(), 'mine' => $this->buyer !== null];
    }
}
