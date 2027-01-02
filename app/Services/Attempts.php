<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Đếm số lần thử mật khẩu, mã xác minh, mã đơn. Giữ chỗ trước khi kiểm tra và giữ chỗ từng lượt một: kiểm tra rồi mới đếm thì
 * nhiều lượt gửi cùng lúc đều thấy chưa quá giới hạn. Kiểm tra đúng thì gọi clear hoặc giveBack.
 */
class Attempts
{
    /** false là đã hết lượt. */
    public static function take(string $key, int $max, int $seconds): bool
    {
        return Cache::lock("giu-cho:$key", 10)->betweenBlockedAttemptsSleepFor(20)->block(5, function () use ($key, $max, $seconds) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return false;
            }
            RateLimiter::hit($key, $seconds);

            return true;
        });
    }

    public static function giveBack(string $key, int $seconds): void
    {
        RateLimiter::decrement($key, $seconds);
    }

    public static function minutesLeft(string $key): int
    {
        return max(1, (int) ceil(RateLimiter::availableIn($key) / 60));
    }
}
