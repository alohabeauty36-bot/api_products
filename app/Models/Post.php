<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Một lượt đăng app báo lại. */
class Post extends Model
{
    public const STATUSES = ['posted' => 'Đã đăng', 'exists' => 'Shop có sẵn', 'failed' => 'Lỗi'];

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['posted_at' => 'datetime'];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function toApi(): array
    {
        return ['id' => $this->id, 'shop' => $this->shop_key, 'product_id' => $this->product_id, 'name' => $this->product_name,
            'status' => $this->status, 'message' => $this->message, 'at' => $this->posted_at->toIso8601String()];
    }
}
