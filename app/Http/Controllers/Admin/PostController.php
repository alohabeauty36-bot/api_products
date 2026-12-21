<?php

namespace App\Http\Controllers\Admin;

use App\Models\Account;
use App\Models\Post;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Lượt đăng app báo lại: sản phẩm nào được đăng nhiều, khách nào đang dùng, khách nào đã ngừng. */
class PostController
{
    private const PER_PAGE = 50;

    public function index(Request $request): JsonResponse
    {
        $days = $this->days($request);
        $q = trim((string) $request->query('q'));
        $page = Post::query()->with('account:id,username')->where('posted_at', '>=', now()->subDays($days))
            ->when($request->query('account'), fn ($query, $id) => $query->where('account_id', $id))
            ->when($request->query('product'), fn ($query, $id) => $query->where('product_id', $id))
            ->when(array_key_exists((string) $request->query('status'), Post::STATUSES), fn ($query) => $query->where('status', $request->query('status')))
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->where('product_name', 'like', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('product_id', $q)->orWhereIn('account_id', Account::query()->where('username', 'like', '%'.addcslashes($q, '%_\\').'%')->select('id'))))
            ->orderByDesc('id')->paginate(self::PER_PAGE);
        $counts = Post::query()->where('posted_at', '>=', now()->subDays($days))
            ->when($request->query('account'), fn ($query, $id) => $query->where('account_id', $id))
            ->when($request->query('product'), fn ($query, $id) => $query->where('product_id', $id))
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return response()->json(['page' => $page->currentPage(), 'total_pages' => $page->lastPage(), 'total' => $page->total(),
            'counts' => ['total' => (int) $counts->sum()] + array_map(fn ($k) => (int) ($counts[$k] ?? 0), array_combine(array_keys(Post::STATUSES), array_keys(Post::STATUSES))),
            'items' => collect($page->items())->map(fn (Post $p) => $p->toApi() + ['account_id' => $p->account_id, 'username' => $p->account?->username ?? ''])->all()]);
    }

    /** Tổng hợp: sản phẩm đăng nhiều nhất, khách đăng nhiều nhất, khách còn hạn mà không đăng gì. */
    public function summary(Request $request): JsonResponse
    {
        $days = $this->days($request);
        $from = now()->subDays($days);
        $base = fn () => Post::query()->where('posted_at', '>=', $from)->where('status', 'posted');
        $names = Product::query()->with('contents')->get()->mapWithKeys(fn (Product $p) => [$p->id => $p->currentContents()->first()?->name ?? $p->id]);
        $products = $base()->whereNotNull('product_id')
            ->selectRaw('product_id, count(*) as posted, count(distinct account_id) as accounts, count(distinct shop_key) as shops')
            ->groupBy('product_id')->orderByDesc('posted')->limit(20)->get()
            ->map(fn ($r) => ['product_id' => $r->product_id, 'name' => $names[$r->product_id] ?? $r->product_id,
                'posted' => (int) $r->posted, 'accounts' => (int) $r->accounts, 'shops' => (int) $r->shops]);
        $usernames = Account::query()->pluck('username', 'id');
        $accounts = $base()->selectRaw('account_id, count(*) as posted, count(distinct shop_key) as shops, max(posted_at) as last_at')
            ->groupBy('account_id')->orderByDesc('posted')->limit(20)->get()
            ->map(fn ($r) => ['id' => $r->account_id, 'username' => $usernames[$r->account_id] ?? '', 'posted' => (int) $r->posted,
                'shops' => (int) $r->shops, 'last_at' => \Illuminate\Support\Carbon::parse($r->last_at)->toIso8601String()]);
        // Khách còn hạn, không khóa, mà không đăng lượt nào: dễ bỏ đi khi hết hạn, nên hỏi thăm trước
        $last = Post::query()->where('status', 'posted')->selectRaw('account_id, max(posted_at) as last_at')->groupBy('account_id')->pluck('last_at', 'account_id');
        $idle = Account::query()->where('plan', '!=', 'admin')->where('locked', false)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->whereNotIn('id', $base()->select('account_id'))->orderBy('expires_at')->limit(50)->get()
            ->map(fn (Account $a) => ['id' => $a->id, 'username' => $a->username, 'full_name' => $a->full_name,
                'expires_at' => $a->expires_at?->toIso8601String(), 'last_at' => isset($last[$a->id]) ? \Illuminate\Support\Carbon::parse($last[$a->id])->toIso8601String() : null]);
        $totals = Post::query()->where('posted_at', '>=', $from)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return response()->json(['days' => $days,
            'counts' => ['posted' => (int) ($totals['posted'] ?? 0), 'exists' => (int) ($totals['exists'] ?? 0), 'failed' => (int) ($totals['failed'] ?? 0),
                'accounts' => (int) $base()->distinct()->count('account_id'), 'shops' => (int) $base()->distinct()->count(DB::raw("concat(account_id, '|', shop_key)"))],
            'products' => $products, 'accounts' => $accounts, 'idle' => $idle]);
    }

    private function days(Request $request): int
    {
        return in_array($request->integer('days'), [1, 7, 30, 90], true) ? $request->integer('days') : 30;
    }
}
