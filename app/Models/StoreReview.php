<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Đánh giá sao và bình luận của khách đã nhận hàng. Ai xem Mini App cũng đọc được, nên không lưu tên đầy đủ hay thông tin liên hệ. */
class StoreReview extends Model
{
    /** Số đơn đã giao gần nhất được xét khi hỏi khách mua món nào. */
    private const ORDERS = 200;

    protected $guarded = ['id'];

    protected $casts = ['stars' => 'integer', 'hidden_at' => 'datetime'];

    public function scopeVisible(Builder $query): void
    {
        $query->whereNull('hidden_at');
    }

    /** Món khách đã nhận, nhận gần nhất đứng trước: mã sản phẩm => [mã đơn trong bảng, dòng hàng trong đơn, tên người nhận]. */
    public static function received(string $buyer): array
    {
        $out = [];
        foreach (StoreOrder::query()->where(['buyer' => $buyer, 'status' => 'done'])->orderByDesc('done_at')->orderByDesc('id')->limit(self::ORDERS)->get(['id', 'items', 'name']) as $order) {
            foreach ($order->items as $item) {
                $out[$item['product_id']] ??= ['order_id' => $order->id, 'item' => $item, 'name' => (string) $order->name];
            }
        }

        return $out;
    }

    /** Điểm trung bình, tổng số và số đánh giá từng mức sao của một sản phẩm. */
    public static function summary(string $product): array
    {
        $counts = self::query()->visible()->where('product_id', $product)->selectRaw('stars, count(*) as n')->groupBy('stars')->pluck('n', 'stars');
        $stars = [];
        for ($i = 5; $i >= 1; $i--) {
            $stars[$i] = (int) ($counts[$i] ?? 0);
        }
        $total = array_sum($stars);

        return ['average' => $total ? round(array_sum(array_map(fn ($n, $star) => $n * $star, $stars, array_keys($stars))) / $total, 1) : 0, 'total' => $total, 'stars' => $stars];
    }

    /** Chỉ lấy tên, bỏ họ, rồi che giữa: Nguyễn Thị Lan thành L***n. */
    public static function mask(string $name): string
    {
        $last = (string) preg_replace('/^.*\s/u', '', trim($name));
        if ($last === '') {
            return '';
        }

        return mb_strtoupper(mb_substr($last, 0, 1)).'***'.(mb_strlen($last) > 1 ? mb_strtolower(mb_substr($last, -1)) : '');
    }

    /** Phần ai cũng xem được. */
    public function toApi(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'stars' => $this->stars, 'comment' => $this->comment, 'variant' => $this->variant, 'created_at' => $this->created_at->toIso8601String()];
    }
}
