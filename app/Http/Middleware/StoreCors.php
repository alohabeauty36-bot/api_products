<?php

namespace App\Http\Middleware;

use App\Services\Store;
use Closure;
use Illuminate\Http\Request;
use Throwable;

/** Cho website bán hàng gọi phần bán lẻ từ trình duyệt. Địa chỉ web đặt ở trang quản trị nên không ghi sẵn trong config/cors.php. */
class StoreCors
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->headers->has('Origin') && $request->is('v1/store', 'v1/store/*')) {
            try {
                $web = Store::config()['web_url'];
            } catch (Throwable) {
                $web = '';      // chưa cập nhật bảng: các bước sau sẽ báo rõ
            }
            if ($web !== '') {
                config(['cors.allowed_origins' => [...config('cors.allowed_origins'), $web]]);
            }
        }

        return $next($request);
    }
}
