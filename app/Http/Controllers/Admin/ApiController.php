<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Models\Setting;
use App\Services\Security;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Quản lý API: danh sách, số lượt gọi, bật tắt, giới hạn tốc độ. */
class ApiController
{
    public function index(): JsonResponse
    {
        $stats = DB::table('api_logs')->where('created_at', '>=', now()->subDay())->where('source', '!=', 'client')
            ->groupBy('source', 'method', 'route')->select('source', 'method', 'route')
            ->selectRaw("count(*) as calls, sum(case when status >= 400 then 1 else 0 end) as errors, sum(case when code = 'RATE_LIMITED' then 1 else 0 end) as limited, round(avg(ms)) as ms")->get();
        $items = [];
        foreach (Security::apis() as $key => $api) {
            $rows = $stats->filter(fn ($r) => $key === 'v1/admin' ? $r->source === 'admin' : "$r->method $r->route" === $key);
            $items[] = ['key' => $key, 'calls' => (int) $rows->sum('calls'), 'errors' => (int) $rows->sum('errors'), 'limited' => (int) $rows->sum('limited'),
                'ms' => (int) round($rows->avg('ms') ?? 0)] + $api;
        }

        return response()->json(['items' => $items]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => 'required|string', 'enabled' => 'required|boolean', 'limit' => 'required|integer|min:1|max:10000', 'message' => 'nullable|string|max:300']);
        $api = config('api_catalog')[$data['key']] ?? throw ApiException::notFound('Không có API này. Tải lại trang rồi thử lại.');
        if (! $api['off'] && ! $data['enabled']) {
            throw ApiException::invalid("Không tắt được API {$api['name']}.");
        }
        if ($data['key'] === 'v1/admin' && $data['limit'] < 60) {
            throw ApiException::invalid('Trang quản trị cần ít nhất 60 lượt mỗi phút, thấp hơn thì chính bạn bị chặn.');
        }
        $rules = json_decode(Setting::all()['api_rules'], true) ?: [];
        $rules[$data['key']] = ['enabled' => $data['enabled'], 'limit' => $data['limit'], 'message' => (string) ($data['message'] ?? '')];
        Setting::put(['api_rules' => json_encode($rules, JSON_UNESCAPED_UNICODE)]);

        return $this->index();
    }
}
