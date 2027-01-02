<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Services\IpGuard;
use App\Services\Security;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** Bật, tắt và giới hạn tốc độ từng API theo mục Quản lý API. Đặt sau bước đăng nhập để đếm theo tài khoản. */
class ApiRule
{
    public function handle(Request $request, Closure $next)
    {
        $key = $request->is('v1/admin', 'v1/admin/*') ? 'v1/admin' : ($request->isMethod('HEAD') ? 'GET' : $request->method()).' '.$request->route()->uri();       // HEAD chạy cùng mã với GET nên chung giới hạn
        $rule = Security::apis()[$key] ?? null;
        if (! $rule) {
            return $next($request);
        }
        if (! $rule['enabled']) {
            // 503: app coi là tạm thời, không đẩy khách ra trang đăng nhập
            throw new ApiException(503, 'API_DISABLED', $rule['message'] ?: 'Chức năng này đang tạm ngừng. Thử lại sau.');
        }
        $who = $rule['per'] === 'account' ? 'a'.$request->attributes->get('account')?->id : IpGuard::key((string) $request->ip());
        $bucket = 'api:'.sha1("$key|$who");
        if (RateLimiter::tooManyAttempts($bucket, $rule['limit'])) {
            $wait = RateLimiter::availableIn($bucket);
            throw new ApiException(429, 'RATE_LIMITED', "Gọi quá nhanh. Chờ $wait giây rồi thử lại.", ['retry_after' => $wait]);
        }
        RateLimiter::hit($bucket, 60);

        return $next($request);
    }
}
