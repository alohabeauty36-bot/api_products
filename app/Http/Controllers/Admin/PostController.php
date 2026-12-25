<?php

namespace App\Http\Controllers\Admin;

use App\Models\Account;
use App\Models\Post;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Lượt đăng app báo lại: sản phẩm nào được đăng nhiều, khách nào đang dùng, khách nào đã ngừng. */
class PostController
{
    private const PER_PAGE = 50;

    public function index(Request $request): JsonResponse
    {
        $days = $this->days($request);
        $q = trim((string) $request->query('q'));
        $base = Post::query()->where('posted_at', '>=', now()->subDays($days))
            ->when($request->query('account'), fn ($query, $id) => $query->where('account_id', $id))
            ->when($request->query('product'), fn ($query, $id) => $query->where('product_id', $id));
        $page = $base->clone()->with('account:id,username')
            ->when(array_key_exists((string) $request->query('status'), Post::STATUSES), fn ($query) => $query->where('status', $request->query('status')))
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->where('product_name', 'like', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('product_id', $q)->orWhereIn('account_id', Account::query()->where('username', 'like', '%'.addcslashes($q, '%_\\').'%')->select('id'))))
            ->orderByDesc('id')->paginate(self::PER_PAGE);
        $counts = $base->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return response()->json(['page' => $page->currentPage(), 'total_pages' => $page->lastPage(), 'total' => $page->total(),
            'counts' => ['total' => (int) $counts->sum()] + collect(Post::STATUSES)->map(fn ($_, $k) => (int) ($counts[$k] ?? 0))->all(),
            'items' => collect($page->items())->map(fn (Post $p) => $p->toApi() + ['account_id' => $p->account_id, 'username' => $p->account?->username ?? ''])->all()]);
    }

    /** Tổng hợp: sản phẩm đăng nhiều nhất, khách đăng nhiều nhất, khách còn hạn mà không đăng gì. */
    public function summary(Request $request): JsonResponse
    {
        $days = $this->days($request);
        $from = now()->subDays($days);
        $base = fn () => Post::query()->where('posted_at', '>=', $from)->where('status', 'posted');
        $products = $base()->whereNotNull('product_id')
            ->selectRaw('product_id, count(*) as posted, count(distinct account_id) as accounts, count(distinct shop_key) as shops')
            ->groupBy('product_id')->orderByDesc('posted')->limit(20)->get();
        $names = Product::query()->withCurrentContents()->findMany($products->pluck('product_id'))
            ->mapWithKeys(fn (Product $p) => [$p->id => $p->currentContents()->first()?->name]);
        $products = $products->map(fn ($r) => ['product_id' => $r->product_id, 'name' => $names[$r->product_id] ?? $r->product_id,
            'posted' => (int) $r->posted, 'accounts' => (int) $r->accounts, 'shops' => (int) $r->shops]);
        $accounts = $base()->with('account:id,username')->selectRaw('account_id, count(*) as posted, count(distinct shop_key) as shops, max(posted_at) as last_at')
            ->groupBy('account_id')->orderByDesc('posted')->limit(20)->get()
            ->map(fn ($r) => ['id' => $r->account_id, 'username' => $r->account?->username ?? '', 'posted' => (int) $r->posted,
                'shops' => (int) $r->shops, 'last_at' => Carbon::parse($r->last_at)->toIso8601String()]);
        // Khách còn hạn, không khóa, mà không đăng lượt nào: dễ bỏ đi khi hết hạn, nên hỏi thăm trước
        $idle = Account::query()->where('plan', '!=', 'admin')->where('locked', false)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->whereNotIn('id', $base()->select('account_id'))
            ->withMax(['posts' => fn ($q) => $q->where('status', 'posted')], 'posted_at')->orderBy('expires_at')->limit(50)->get()
            ->map(fn (Account $a) => ['id' => $a->id, 'username' => $a->username, 'full_name' => $a->full_name, 'expires_at' => $a->expires_at?->toIso8601String(),
                'last_at' => $a->posts_max_posted_at ? Carbon::parse($a->posts_max_posted_at)->toIso8601String() : null]);
        $totals = Post::query()->where('posted_at', '>=', $from)->groupBy('status')
            ->selectRaw('status, count(*) as n, count(distinct account_id) as accounts, count(distinct account_id, shop_key) as shops')->get()->keyBy('status');
        $posted = $totals['posted'] ?? null;

        return response()->json(['days' => $days,
            'counts' => collect(Post::STATUSES)->map(fn ($_, $k) => (int) ($totals[$k]->n ?? 0))->all()
                + ['accounts' => (int) $posted?->accounts, 'shops' => (int) $posted?->shops],
            'products' => $products, 'accounts' => $accounts, 'idle' => $idle]);
    }

    private function days(Request $request): int
    {
        return in_array($request->integer('days'), [1, 7, 30, 90], true) ? $request->integer('days') : 30;
    }
}
