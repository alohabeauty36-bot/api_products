<?php

namespace App\Http\Middleware;

use App\Services\ApiLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Ghi nhật ký mọi lượt gọi /v1, sau khi đã trả lời xong để không làm khách chờ. */
class LogApi
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        $request->attributes->set('ended', microtime(true));

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        // Đo từ lúc PHP nhận yêu cầu, gồm cả thời gian nạp Laravel
        $from = $request->server('REQUEST_TIME_FLOAT');
        $end = $request->attributes->get('ended') ?? microtime(true);
        if ($request->is('v1', 'v1/*')) {
            ApiLog::record($request, $response, (int) max(0, round(($end - (float) ($from ?: $end)) * 1000)));
        }
    }
}
