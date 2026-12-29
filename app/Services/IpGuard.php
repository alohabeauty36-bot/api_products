<?php

namespace App\Services;

use App\Models\Token;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/** Chặn địa chỉ IP: do bạn thêm, hoặc tự chặn khi một nơi gọi sai liên tục. */
class IpGuard
{
    /** Dấu hiệu dò tìm: sai mật khẩu, token giả, chữ ký giả, gói tin gửi lại. Địa chỉ không có cũng tính. */
    private const BAD = ['INVALID_CREDENTIALS', 'OTP_INVALID', 'TOKEN_INVALID', 'SIGNATURE_INVALID', 'REQUEST_REPLAYED', 'WEBHOOK_KEY_INVALID'];

    private const WINDOW = 600;

    /** IPv6: một người có cả dải /64 nên tính chung. */
    public static function key(string $ip): string
    {
        $raw = @inet_pton($ip);

        return $raw !== false && strlen($raw) === 16 ? inet_ntop(substr($raw, 0, 8).str_repeat("\0", 8)) : $ip;
    }

    /** Dòng chặn còn hiệu lực với lượt gọi này, null = cho qua. */
    public static function blocking(Request $request): ?object
    {
        $row = DB::table('ip_blocks')->where('ip', self::key((string) $request->ip()))
            ->where(fn ($q) => $q->whereNull('until')->orWhere('until', '>', now()))->first();
        // Tự chặn không áp cho cửa hàng bán lẻ và khách đã đăng nhập: nhiều khách có thể chung một IP của nhà mạng. Phần bán lẻ còn giới hạn lượt gọi ở ApiRule
        if ($row?->auto && ($request->is('v1/store', 'v1/store/*') || Token::find($request->bearerToken(), Token::APP) || Token::find($request->bearerToken(), Token::ADMIN))) {
            return null;
        }

        return $row;
    }

    public static function watch(Request $request, int $status, string $code): void
    {
        $bad = in_array($code, self::BAD, true) || ($status === 404 && ! $request->route());
        $ip = (string) $request->ip();
        if (! $bad || ! Security::get('auto_block') || self::exempt($ip)) {
            return;
        }
        $key = self::key($ip);
        if (RateLimiter::hit("bad:$key", self::WINDOW) >= Security::get('block_after')) {
            $minutes = Security::get('block_minutes');
            self::block($key, "Gọi sai liên tục, lần cuối: ".($code ?: 'địa chỉ không có'), $minutes, true);
            RateLimiter::clear("bad:$key");
        }
    }

    public static function block(string $ip, string $reason, ?int $minutes, bool $auto = false): void
    {
        $key = self::key($ip);
        if ($auto && DB::table('ip_blocks')->where('ip', $key)->where('auto', false)->exists()) {
            return;     // đã bị bạn chặn tay
        }
        DB::table('ip_blocks')->updateOrInsert(['ip' => $key], ['auto' => $auto, 'reason' => mb_substr($reason, 0, 200),
            'until' => $minutes === null ? null : now()->addMinutes($minutes), 'created_at' => now()]);
    }

    /** Không tự chặn mạng nội bộ, chính máy chủ, và nơi quản trị đang đăng nhập. */
    private static function exempt(string $ip): bool
    {
        return ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
            || $ip === request()->server('SERVER_ADDR')
            || DB::table('tokens')->where('scope', Token::ADMIN)->where('ip', $ip)->where('last_used_at', '>', now()->subHours(12))->exists();
    }
}
