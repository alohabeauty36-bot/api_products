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

    /** Shop này có được đăng không: '' = được, 'unknown' = chưa khai, 'limit' = vượt số shop của gói. */
    public static function check(Account $account, string $key): string
    {
        $keys = $account->shops()->pluck('shop_key');
        $at = $keys->search($key);
        if ($at === false) {
            return 'unknown';
        }

        return $account->max_shops !== null && $at >= $account->max_shops ? 'limit' : '';
    }

    public function toApi(): array
    {
        return ['key' => $this->shop_key, 'name' => $this->name, 'first_seen' => $this->first_seen->toIso8601String(),
            'last_seen' => $this->last_seen->toIso8601String()];
    }
}
