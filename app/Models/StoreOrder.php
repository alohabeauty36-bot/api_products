<?php

namespace App\Models;

use App\Casts\Sealed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Đơn của người mua lẻ trên Zalo Mini App. */
class StoreOrder extends Model
{
    public const STATUSES = ['new' => 'Chờ xác nhận', 'confirmed' => 'Đã xác nhận', 'shipping' => 'Đang giao', 'done' => 'Đã giao', 'canceled' => 'Đã hủy'];

    /** Điểm còn lại: cộng khi đơn đã giao và đã thu tiền; đơn hủy hoặc hoàn tiền thì thôi cộng và trả điểm đã đổi. */
    public const BALANCE = "sum(case when status = 'done' and payment = 'paid' then points else 0 end)
        - sum(case when status <> 'canceled' and payment <> 'refunded' then points_used else 0 end)";

    protected $guarded = ['id'];

    protected $attributes = ['status' => 'new', 'payment' => 'unpaid', 'zalo_order_id' => '', 'points_used' => 0];

    protected $casts = ['items' => 'array', 'shipping_fee' => 'integer', 'total' => 'integer',
        'points' => 'integer', 'points_used' => 'integer', 'reward' => 'array',
        'name' => Sealed::class, 'phone' => Sealed::class, 'address' => Sealed::class, 'note' => Sealed::class];

    /** Mã đơn, cũng là nội dung chuyển khoản. */
    public function code(): string
    {
        return "DH$this->id";
    }

    public static function idFrom(string $code): int
    {
        return preg_match('/^DH(\d{1,18})$/i', $code, $m) ? (int) $m[1] : 0;
    }

    /** lock: đang đổi điểm, để hai đơn đặt cùng lúc không tiêu chung một số điểm. */
    public static function balance(string $buyer, bool $lock = false): int
    {
        return (int) self::query()->where('buyer', $buyer)->when($lock, fn ($query) => $query->lockForUpdate())->selectRaw(self::BALANCE.' as n')->value('n');
    }

    /** Số đơn theo từng trạng thái, luôn đủ mọi trạng thái. */
    public static function counts(Builder $orders): array
    {
        $counts = $orders->clone()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return array_map(fn ($status) => (int) ($counts[$status] ?? 0), array_combine($keys = array_keys(self::STATUSES), $keys));
    }

    public function toApi(): array
    {
        return ['code' => $this->code(), 'created_at' => $this->created_at->toIso8601String(), 'status' => $this->status,
            'method' => $this->method, 'payment' => $this->payment, 'items' => $this->items, 'shipping_fee' => $this->shipping_fee,
            'total' => $this->total, 'receiver' => $this->only(['name', 'phone', 'address']), 'note' => $this->note,
            'points' => $this->points, 'points_used' => $this->points_used, 'reward' => $this->reward];
    }
}
