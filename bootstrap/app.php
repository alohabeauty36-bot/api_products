<?php

use App\Exceptions\ApiException;
use App\Exceptions\ErrorRenderer;
use App\Http\Middleware\ApiRule;
use App\Http\Middleware\CheckAppVersion;
use App\Http\Middleware\LogApi;
use App\Http\Middleware\Shield;
use App\Http\Middleware\StoreCors;
use App\Http\Middleware\TokenAuth;
use App\Services\ErrorLog;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'v1',
        // Trang quản trị và trang cài đặt: không dùng phiên, cookie nên không cần nhóm "web"
        then: fn () => Route::group([], base_path('routes/pages.php')),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['api.rule' => ApiRule::class, 'token' => TokenAuth::class, 'app.version' => CheckAppVersion::class]);
        $middleware->prepend([LogApi::class, StoreCors::class]);
        // Lấy đúng IP của khách khi có máy chủ trung gian: nội bộ của hosting, hoặc Cloudflare (cloudflare.com/ips).
        // Chỉ tin các địa chỉ này, nên người ngoài không tự khai IP khác được
        $middleware->trustProxies(at: ['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '::1', 'fc00::/7',
            '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20',
            '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
            '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32'],
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        $middleware->append(Shield::class);
        // Kiểm tra đăng nhập trước khi tìm dữ liệu, để người lạ không dò được mã nào có thật (404 khác 401)
        $middleware->prependToPriorityList(SubstituteBindings::class, TokenAuth::class);
        // Mật khẩu giữ nguyên dấu cách khách gõ
        $middleware->trimStrings(except: ['password', 'backup_password']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport(ApiException::class);
        $exceptions->report(fn (Throwable $e) => ErrorLog::record($e));
        $exceptions->render(fn (Throwable $e, Request $request) => $request->is('v1', 'v1/*')
            ? ErrorRenderer::render($e) : null);
    })
    ->create();
