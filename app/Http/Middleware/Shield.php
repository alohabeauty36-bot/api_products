<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Exceptions\ErrorRenderer;
use App\Services\IpGuard;
use App\Services\Security;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

/** Lớp ngoài cùng: địa chỉ IP bị chặn, gói tin quá lớn, nơi được vào trang quản trị, header bảo vệ. */
class Shield
{
    private const APP_BYTES = 64 * 1024;

    private const ADMIN_BYTES = 4 * 1024 * 1024;

    public function handle(Request $request, Closure $next)
    {
        header_remove('X-Powered-By');
        $api = $request->is('v1', 'v1/*');
        try {
            $this->check($request, $api);
            $response = $next($request);
        } catch (ApiException $e) {
            $response = $api ? ErrorRenderer::render($e) : response($e->getMessage(), $e->status)->header('Content-Type', 'text/plain; charset=utf-8');
        }
        $headers = ['X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'no-referrer',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()', 'Cross-Origin-Resource-Policy' => 'same-origin'];
        if ($api) {
            $headers += ['Cache-Control' => 'no-store', 'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'"];
        }
        if ($request->secure()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000';
        }
        $response->headers->add($headers);

        return $response;
    }

    private function check(Request $request, bool $api): void
    {
        $admin = $request->is('v1/admin', 'v1/admin/*');
        if ((int) $request->server('CONTENT_LENGTH') > ($admin ? self::ADMIN_BYTES : self::APP_BYTES)) {
            throw new ApiException(413, 'TOO_LARGE', 'Dữ liệu gửi lên quá lớn.');
        }
        try {
            $block = IpGuard::blocking($request);
            $only = $admin ? Security::get('admin_ips') : [];
        } catch (QueryException) {
            return;     // chưa cập nhật bảng: các bước sau sẽ báo rõ
        }
        if ($block) {
            $wait = $block->until ? ' Thử lại sau '.max(1, (int) ceil(now()->diffInMinutes($block->until))).' phút.' : '';
            throw new ApiException(403, 'IP_BLOCKED', 'Địa chỉ mạng này đang bị chặn.'.$wait);
        }
        if ($only && ! in_array(IpGuard::key((string) $request->ip()), $only, true)) {
            throw new ApiException(403, 'IP_NOT_ALLOWED', 'Trang quản trị chỉ mở từ các địa chỉ mạng đã cho phép. Địa chỉ của bạn là '.$request->ip().'. Đổi mạng, hoặc đặt lại bằng trang /cai-dat.');
        }
    }
}
