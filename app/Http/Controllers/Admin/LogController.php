<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Services\ApiLog;
use App\Services\LogFiles;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Nhật ký: ai gọi API nào, gặp lỗi gì, và lỗi bên trong máy chủ. */
class LogController
{
    private const PER_PAGE = 50;

    private const IS_ERROR = '(status = 0 or status >= 400)';

    public function index(Request $request): JsonResponse
    {
        $status = (string) $request->query('status');
        $base = $this->filtered($request);
        $page = max(1, $request->integer('page', 1));
        // get() chứ không first(): thêm LIMIT 1 thì MariaDB đọc qua chỉ mục, nhật ký dài chậm gấp bốn lần
        $counts = array_map(intval(...), (array) (clone $base)->selectRaw('count(*) as total, sum('.self::IS_ERROR.") as error,
            sum(source = 'client') as client, sum(ms >= ?) as slow, sum(source = 'admin') as admin", [ApiLog::SLOW_MS])->get()->first());
        $total = $counts[$status] ?? $counts['total'];
        $pages = max(1, (int) ceil($total / self::PER_PAGE));

        return response()->json(['page' => min($page, $pages), 'total_pages' => $pages, 'total' => $total, 'counts' => $counts,
            'items' => $this->only($base, $status)->orderByDesc('created_at')->orderByDesc('id')->forPage(min($page, $pages), self::PER_PAGE)->get()
                ->map(fn ($r) => ['created_at' => $this->iso($r->created_at)] + (array) $r)]);
    }

    /** Tổng hợp theo người dùng, theo API và theo loại lỗi. */
    public function summary(Request $request): JsonResponse
    {
        $base = $this->filtered($request);
        $group = fn (array $by, string $more = '') => (clone $base)->groupBy($by)->select($by)
            ->selectRaw("count(*) as calls, sum(".self::IS_ERROR.") as errors, round(avg(ms)) as ms, max(ms) as max_ms, max(created_at) as last_at$more")->orderByDesc('calls')->limit(200)->get()
            ->map(fn ($r) => ['calls' => (int) $r->calls, 'errors' => (int) $r->errors, 'ms' => (int) $r->ms, 'max_ms' => (int) $r->max_ms,
                'last_at' => $this->iso($r->last_at)] + (array) $r);

        return response()->json([
            'users' => $group(['account_id', 'username'], ', count(distinct device) as devices'),
            'routes' => $group(['source', 'method', 'route']),
            'errors' => $this->only(clone $base, 'error')->groupBy('code', 'status')->select('code', 'status')
                ->selectRaw('count(*) as calls, count(distinct account_id) as users, max(message) as message, max(created_at) as last_at')->orderByDesc('calls')->limit(100)->get()
                ->map(fn ($r) => ['calls' => (int) $r->calls, 'users' => (int) $r->users, 'last_at' => $this->iso($r->last_at)] + (array) $r),
        ]);
    }

    public function errors(): JsonResponse
    {
        return response()->json(['items' => DB::table('server_errors')->orderByDesc('last_at')->limit(200)->get()
            ->map(fn ($r) => ['first_at' => $this->iso($r->first_at), 'last_at' => $this->iso($r->last_at)] + (array) $r)]);
    }

    /** Đã xử lý: bỏ khỏi danh sách. Lỗi xảy ra lại thì hiện lại. */
    public function resolve(int $error): Response
    {
        DB::table('server_errors')->where('id', $error)->delete();

        return response()->noContent();
    }

    public function files(Request $request): JsonResponse
    {
        $files = LogFiles::list();
        $name = (string) ($request->query('name') ?: ($files[0]['name'] ?? ''));
        if ($name === '') {
            return response()->json(['files' => [], 'name' => '', 'entries' => [], 'cut' => false]);
        }

        return response()->json(['files' => $files, 'name' => $name] + (LogFiles::entries($name)
            ?? throw ApiException::notFound('Không đọc được file log này. Có thể hosting vừa xóa, tải lại trang rồi thử lại.')));
    }

    private function filtered(Request $request): Builder
    {
        $days = in_array($request->integer('days'), [1, 7, 30], true) ? $request->integer('days') : 1;
        $q = trim((string) $request->query('q'));
        $like = '%'.addcslashes($q, '%_\\').'%';

        return DB::table('api_logs')->where('created_at', '>=', now()->subDays($days))
            ->when($request->query('account'), fn (Builder $b, $id) => $b->where('account_id', (int) $id))
            ->when($request->query('code'), fn (Builder $b, $code) => $b->where('code', (string) $code))
            ->when($q !== '', fn (Builder $b) => $b->whereAny(['username', 'device', 'path', 'code', 'message', 'ip'], 'like', $like));
    }

    private function only(Builder $b, string $status): Builder
    {
        return match ($status) {
            'error' => $b->whereRaw(self::IS_ERROR),
            'client' => $b->where('source', 'client'),
            'admin' => $b->where('source', 'admin'),
            'slow' => $b->where('ms', '>=', ApiLog::SLOW_MS),
            default => $b,
        };
    }

    private function iso(string $time): string
    {
        return Carbon::parse($time)->toIso8601String();
    }
}
