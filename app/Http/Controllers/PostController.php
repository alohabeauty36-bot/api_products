<?php

namespace App\Http\Controllers;

use App\Models\Post;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** App báo lại các lượt đăng, và đọc nhật ký đăng chung của mọi máy trong tài khoản. */
class PostController
{
    private const PAGE = 500;

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'posts' => 'required|list|max:50',
            'posts.*.ref' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_.-]+$/'],
            'posts.*.shop' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]*$/'],
            'posts.*.product_id' => 'nullable|string|max:100',
            'posts.*.name' => 'nullable|string|max:500',
            'posts.*.status' => 'required|string|in:'.implode(',', array_keys(Post::STATUSES)),
            'posts.*.message' => 'nullable|string|max:300',
            'posts.*.ago' => 'required|integer|min:0|max:2592000',
        ]);
        $account = $request->attributes->get('account');
        $device = $request->attributes->get('token')->device;
        $rows = array_map(fn (array $p) => [
            'account_id' => $account->id, 'device_id' => $device?->id, 'ref' => $p['ref'], 'shop_key' => (string) ($p['shop'] ?? ''),
            'product_id' => ($p['product_id'] ?? '') === '' ? null : $p['product_id'], 'product_name' => mb_substr((string) ($p['name'] ?? ''), 0, 500),
            'status' => $p['status'], 'message' => mb_substr((string) ($p['message'] ?? ''), 0, 300),
            'posted_at' => now()->subSeconds($p['ago']),
        ], $data['posts']);
        // Gửi lại lượt đã có (mất mạng giữa chừng) thì bỏ qua, không đếm hai lần
        $saved = DB::table('posts')->insertOrIgnore($rows);

        return response()->json(['saved' => $saved]);
    }

    /** Các lượt đã đăng hoặc shop có sẵn, của mọi máy trong tài khoản. App gọi lại với since = next tới khi more = false. */
    public function index(Request $request): JsonResponse
    {
        $since = max(0, $request->integer('since'));
        $items = Post::query()->where('account_id', $request->attributes->get('account')->id)
            ->whereIn('status', ['posted', 'exists'])->where('id', '>', $since)
            ->orderBy('id')->limit(self::PAGE + 1)->get();
        $more = $items->count() > self::PAGE;
        $items = $items->take(self::PAGE);

        return response()->json(['items' => $items->map->toApi()->values()->all(), 'next' => $items->last()?->id ?? $since, 'more' => $more]);
    }
}
