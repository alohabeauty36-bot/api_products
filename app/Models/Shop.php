<?php

namespace App\Models;

use App\Casts\Sealed;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Shop Shopee khách đã dùng. Xếp theo lúc dùng lần đầu: gói N shop thì N shop đầu được đăng. */
class Shop extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['first_seen' => 'datetime', 'last_seen' => 'datetime', 'name' => Sealed::class];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function toApi(): array
    {
        return ['key' => $this->shop_key, 'name' => $this->name, 'first_seen' => $this->first_seen->toIso8601String(),
            'last_seen' => $this->last_seen->toIso8601String()];
    }
}
