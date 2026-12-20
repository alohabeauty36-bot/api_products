<?php

namespace App\Models;

use App\Services\Security;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** Phiên đăng nhập. Database chỉ giữ mã băm, lộ database cũng không dùng được phiên của khách. */
class Token extends Model
{
    public const APP = 'app';

    public const ADMIN = 'admin';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['created_at' => 'datetime', 'expires_at' => 'datetime', 'last_used_at' => 'datetime'];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /** Tạo phiên mới, trả về chuỗi gửi cho máy khách (chỉ có lúc này). */
    public static function issue(Account $account, string $scope, ?Device $device = null): string
    {
        $plain = Str::random(64);
        $account->tokens()->create([
            'device_id' => $device?->id, 'scope' => $scope, 'token_hash' => self::hash($plain), 'created_at' => now(), 'last_used_at' => now(),
            'ip' => (string) request()->ip(), 'agent' => mb_substr(mb_scrub((string) request()->userAgent()), 0, 200),
            'expires_at' => $scope === self::ADMIN ? now()->addHours(config('shoppe.admin_hours')) : now()->addDays(Security::get('token_days')),
        ]);

        return $plain;
    }

    public static function find(?string $plain, string $scope): ?self
    {
        if (! $plain) {
            return null;
        }
        $token = self::query()->with('account')->where('token_hash', self::hash($plain))->where('scope', $scope)->first();

        $idle = $scope === self::ADMIN && $token?->last_used_at?->lt(now()->subMinutes(Security::get('admin_idle_minutes')));

        return $token && ! $token->expires_at?->isPast() && ! $idle ? $token : null;
    }

    /** Còn dùng thì còn hạn: app bỏ lâu mới phải đăng nhập lại. Ghi thưa để không tốn lượt ghi database. */
    public function touchUsed(): void
    {
        if ($this->scope === self::APP && $this->last_used_at?->gt(now()->subHours(12))
            || $this->scope === self::ADMIN && $this->last_used_at?->gt(now()->subMinute())) {
            return;
        }
        $this->update(['last_used_at' => now()] + ($this->scope === self::APP ? ['expires_at' => now()->addDays(Security::get('token_days'))] : []));
    }
}
