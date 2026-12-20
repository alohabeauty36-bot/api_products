<?php

use App\Exceptions\ApiException;
use App\Exceptions\ErrorRenderer;
use App\Http\Middleware\CheckAppVersion;
use App\Http\Middleware\LogApi;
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
        $middleware->alias(['token' => TokenAuth::class, 'app.version' => CheckAppVersion::class]);
        $middleware->prepend(LogApi::class);
        // Kiểm tra đăng nhập trước khi tìm dữ liệu, để người lạ không dò được mã nào có thật (404 khác 401)
        $middleware->prependToPriorityList(SubstituteBindings::class, TokenAuth::class);
        // Mật khẩu giữ nguyên dấu cách khách gõ
        $middleware->trimStrings(except: ['password']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport(ApiException::class);
        $exceptions->report(fn (Throwable $e) => ErrorLog::record($e));
        $exceptions->render(fn (Throwable $e, Request $request) => $request->is('v1', 'v1/*')
            ? ErrorRenderer::render($e) : null);
    })
    ->create();
