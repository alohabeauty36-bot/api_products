<?php

namespace App\Models;

use App\Casts\Sealed;
use Illuminate\Database\Eloquent\Model;

/** Đơn của người mua lẻ trên Zalo Mini App. */
class StoreOrder extends Model
{
    public const STATUSES = ['new' => 'Chờ xác nhận', 'confirmed' => 'Đã xác nhận', 'shipping' => 'Đang giao', 'done' => 'Đã giao', 'canceled' => 'Đã hủy'];

    protected $guarded = ['id'];

    protected $attributes = ['status' => 'new', 'payment' => 'unpaid', 'zalo_order_id' => ''];

    protected $casts = ['items' => 'array', 'shipping_fee' => 'integer', 'total' => 'integer',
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

    public function toApi(): array
    {
        return ['code' => $this->code(), 'created_at' => $this->created_at->toIso8601String(), 'status' => $this->status,
            'method' => $this->method, 'payment' => $this->payment, 'items' => $this->items, 'shipping_fee' => $this->shipping_fee,
            'total' => $this->total, 'receiver' => $this->only(['name', 'phone', 'address']), 'note' => $this->note];
    }
}
