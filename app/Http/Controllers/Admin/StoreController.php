<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\StoreController as PublicStore;
use App\Models\Product;
use App\Models\StoreOrder;
use App\Services\MediaLink;
use App\Services\Payment;
use App\Services\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Bán lẻ: nhân viên xác nhận đơn và tiền, giá và tồn kho bán lẻ, cài đặt cửa hàng. */
class StoreController
{
    private const PER_PAGE = 50;

    public function orders(Request $request): JsonResponse
    {
        $status = (string) $request->query('status');
        $q = trim((string) $request->query('q'));
        $orders = StoreOrder::query()->when($request->query('buyer'), fn ($query, $buyer) => $query->where('buyer', $buyer));
        $page = $orders->clone()->when(isset(StoreOrder::STATUSES[$status]), fn ($query) => $query->where('status', $status))
            ->when($q !== '', fn ($query) => $query->whereKey(StoreOrder::idFrom(ctype_digit($q) ? "DH$q" : $q)))
            ->orderByDesc('id')->paginate(self::PER_PAGE);
        $counts = StoreOrder::counts($orders);

        return response()->json(['page' => $page->currentPage(), 'total_pages' => $page->lastPage(), 'total' => $page->total(),
            'counts' => ['total' => array_sum($counts)] + $counts,
            'items' => collect($page->items())->map($this->row(...))->all()]);
    }

    /** Người mua lẻ, ai mua gần nhất đứng trước. Tên và số điện thoại lấy từ đơn mới nhất; tìm bằng mã đơn vì hai cột đó mã hóa. */
    public function customers(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));
        $page = StoreOrder::query()->when($q !== '', fn ($query) => $query->where('buyer', StoreOrder::query()->whereKey(StoreOrder::idFrom(ctype_digit($q) ? "DH$q" : $q))->value('buyer') ?? ''))
            ->selectRaw("buyer, max(id) as last_id, count(*) as orders, sum(case when payment = 'paid' then total else 0 end) as spent, ".StoreOrder::BALANCE.' as balance')
            ->groupBy('buyer')->orderByDesc('last_id')->toBase()->paginate(self::PER_PAGE);
        $last = StoreOrder::query()->findMany(collect($page->items())->pluck('last_id'))->keyBy('buyer');

        return response()->json(['page' => $page->currentPage(), 'total_pages' => $page->lastPage(), 'total' => $page->total(), 'counts' => ['total' => $page->total()],
            'items' => collect($page->items())->map(fn ($c) => ['buyer' => $c->buyer, 'orders' => (int) $c->orders, 'spent' => (int) $c->spent, 'points' => (int) $c->balance,
                'last_at' => $last[$c->buyer]->created_at->toIso8601String()] + $last[$c->buyer]->only(['name', 'phone']))->all()]);
    }

    public function rewards(): JsonResponse
    {
        return response()->json(['items' => DB::table('store_rewards')->orderBy('points')->get()]);
    }

    /** Thêm hoặc sửa quà, voucher. Đơn đã đổi giữ nguyên như lúc đặt. */
    public function saveReward(Request $request, ?int $reward = null): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:100', 'points' => 'required|integer|min:1|max:100000000',
            'discount' => 'nullable|integer|min:1000|max:1000000000', 'stock' => 'nullable|integer|min:0|max:1000000'],
            [], ['name' => 'tên', 'points' => 'số điểm', 'discount' => 'số tiền giảm', 'stock' => 'số lượng còn']);
        DB::table('store_rewards')->updateOrInsert(['id' => $reward], ['name' => $data['name'], 'points' => $data['points'],
            'discount' => $data['discount'] ?? 0, 'stock' => $data['stock'] ?? null]);

        return $this->rewards();
    }

    public function deleteReward(int $reward): JsonResponse
    {
        DB::table('store_rewards')->where('id', $reward)->delete();

        return $this->rewards();
    }

    /** Danh mục sản phẩm trên Mini App. products: số sản phẩm đã xếp vào, visible: trong đó khách đang thấy. */
    public function categories(): JsonResponse
    {
        $count = fn ($query) => $query->whereNotNull('store_products.category_id')->groupBy('store_products.category_id')
            ->selectRaw('store_products.category_id, count(*) as n')->pluck('n', 'category_id');
        $all = $count(DB::table('store_products'));
        $visible = $count(Product::query()->retail()->toBase());

        return response()->json(['items' => DB::table('store_categories')->orderBy('position')->orderBy('id')->get()
            ->map(fn ($c) => (array) $c + ['products' => (int) ($all[$c->id] ?? 0), 'visible' => (int) ($visible[$c->id] ?? 0)])]);
    }

    public function saveCategory(Request $request, ?int $category = null): JsonResponse
    {
        $order = 'Thứ tự là số từ 1.';
        $data = $request->validate(['name' => 'required|string|max:40', 'position' => 'required|integer|min:1|max:1000000'],
            ['position.required' => $order, 'position.integer' => $order, 'position.min' => $order], ['name' => 'tên danh mục', 'position' => 'thứ tự']);
        $all = DB::table('store_categories')->pluck('name', 'id');
        if ($category && ! isset($all[$category])) {
            throw ApiException::notFound('Danh mục này đã bị xóa. Tải lại trang để xem danh sách mới.');
        }
        $name = mb_strtolower($data['name']);
        if ($name === 'tất cả') {
            throw ValidationException::withMessages(['name' => 'Mini App đã có sẵn mục Tất cả. Đặt tên khác.']);
        }
        if ($all->except([$category])->contains(fn ($other) => mb_strtolower($other) === $name)) {
            throw ValidationException::withMessages(['name' => 'Đã có danh mục tên này. Đặt tên khác hoặc sửa danh mục cũ.']);
        }
        DB::transaction(function () use ($category, $data) {
            $others = DB::table('store_categories')->where('id', '<>', $category ?? 0);
            if ($others->clone()->where('position', $data['position'])->exists()) {
                $others->where('position', '>=', $data['position'])->increment('position');      // nhường chỗ, để điền 1 là đứng đầu thật
            }
            $category ? DB::table('store_categories')->where('id', $category)->update($data) : DB::table('store_categories')->insert($data);
        });

        return $this->categories();
    }

    /** Sản phẩm trong danh mục vẫn bán, chỉ thành chưa xếp. Banner đang mở danh mục này vẫn chạy nhưng không mở gì. */
    public function deleteCategory(int $category): JsonResponse
    {
        DB::transaction(function () use ($category) {
            DB::table('store_banners')->where(['link_type' => 'line', 'link_value' => (string) $category])->update(['link_type' => 'none', 'link_value' => '']);
            DB::table('store_categories')->where('id', $category)->delete();
        });

        return $this->categories();
    }

    /** preview: ảnh như khách thấy, để trang quản trị vẽ thử. */
    public function banners(): JsonResponse
    {
        return response()->json(['items' => DB::table('store_banners')->orderBy('position')->orderBy('id')->get()
            ->map(fn ($b) => ['active' => (bool) $b->active, 'preview' => MediaLink::imageUrl($b->image)] + (array) $b)]);
    }

    /** Thêm hoặc sửa banner trang chủ Mini App. */
    public function saveBanner(Request $request, ?int $banner = null): JsonResponse
    {
        $data = $request->validate(['image' => 'required|string|max:500', 'alt' => 'required|string|max:150',
            'link_type' => ['required', Rule::in(['product', 'line', 'points', 'none'])], 'link_value' => 'nullable|string|max:100',
            'position' => 'required|integer|min:1|max:1000000', 'active' => 'required|boolean'],
            ['alt.required' => 'Điền nội dung banner bằng chữ.', 'link_type' => 'Chọn nơi mở khi khách bấm banner.',
                'position.required' => 'Thứ tự là số từ 1.', 'position.integer' => 'Thứ tự là số từ 1.', 'position.min' => 'Thứ tự là số từ 1.'],
            ['image' => 'link ảnh', 'alt' => 'nội dung banner', 'link_value' => 'nơi mở', 'position' => 'thứ tự']);
        $banners = DB::table('store_banners');
        if ($banner && ! $banners->clone()->where('id', $banner)->exists()) {
            throw ApiException::notFound('Banner này đã bị xóa. Tải lại trang để xem danh sách mới.');
        }
        try {
            $data['image'] = MediaLink::parse($data['image'])->url;
        } catch (ApiException $e) {
            throw ValidationException::withMessages(['image' => $e->getMessage()]);
        }
        $data['link_value'] = $this->bannerTarget($data['link_type'], (string) ($data['link_value'] ?? ''), (bool) $data['active']);
        if ($data['active'] && $banners->clone()->where('active', true)->where('id', '<>', $banner ?? 0)->count() >= PublicStore::MAX_BANNERS) {
            throw ValidationException::withMessages(['active' => 'Đang bật đủ '.PublicStore::MAX_BANNERS.' banner. Tắt bớt một banner rồi bật lại.']);
        }
        $banner ? $banners->where('id', $banner)->update($data) : $banners->insert($data);

        return $this->banners();
    }

    public function deleteBanner(int $banner): JsonResponse
    {
        DB::table('store_banners')->where('id', $banner)->delete();

        return $this->banners();
    }

    /** Banner đang tắt thì không xét sản phẩm còn bán hay không, để tắt được banner có sản phẩm đã thôi bán lẻ. */
    private function bannerTarget(string $type, string $value, bool $active): string
    {
        if ($type === 'product') {
            $id = Product::query()->retail()->where('products.id', $value)->value('products.id');

            return $id ?? ($active || $value === '' ? throw ValidationException::withMessages(['link_value' => 'Sản phẩm này chưa bán lẻ. Đặt giá ở tab Sản phẩm trước, hoặc chọn sản phẩm khác.']) : $value);
        }
        if ($type === 'line') {
            $id = ctype_digit($value) ? DB::table('store_categories')->where('id', $value)->value('id') : null;

            return $id ? (string) $id : throw ValidationException::withMessages(['link_value' => 'Chọn một danh mục trong danh sách.']);
        }

        return '';
    }

    /** Nhân viên đổi trạng thái đơn hoặc xác nhận tiền. Hủy đơn thì trả hàng và quà về kho. */
    public function updateOrder(Request $request, int $order): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', Rule::in(array_keys(StoreOrder::STATUSES))], 'payment' => ['sometimes', Rule::in(['paid', 'refunded'])]]);
        [$order, $tell] = DB::transaction(function () use ($order, $data) {
            $order = StoreOrder::query()->lockForUpdate()->findOrFail($order);
            $tell = null;
            if (isset($data['payment']) && $data['payment'] !== $order->payment) {
                if ($order->payment !== ($data['payment'] === 'paid' ? 'unpaid' : 'paid') || ($data['payment'] === 'paid' && $order->status === 'canceled')) {
                    throw ApiException::invalid('Đơn này vừa được người khác xử lý. Đóng cửa sổ rồi mở lại đơn để xem.');
                }
                $order->payment = $data['payment'];
                $tell = $data['payment'] === 'paid' ? 1 : 2;
            }
            if (isset($data['status']) && $data['status'] !== $order->status) {
                if ($order->status === 'canceled') {
                    throw ApiException::invalid('Đơn đã hủy và hàng đã trả về kho nên không mở lại được. Nhờ khách đặt đơn mới.');
                }
                $order->status = $data['status'];
                if ($order->status === 'canceled') {
                    foreach ($order->items as $i) {
                        DB::table('store_products')->where('product_id', $i['product_id'])->increment('stock', $i['quantity']);
                    }
                    DB::table('store_rewards')->where('id', $order->reward['id'] ?? 0)->increment('stock');
                    $tell ??= $order->payment === 'unpaid' ? -1 : null;
                }
            }
            $order->save();

            return [$order, $tell];
        }, 3);

        return response()->json($this->row($order) + ['warning' => $tell === null ? '' : Store::tellZalo($order, $tell)]);
    }

    private function row(StoreOrder $order): array
    {
        return ['id' => $order->id, 'buyer' => $order->buyer, 'zalo_done' => $order->zalo_order_id !== ''] + $order->toApi();
    }

    /** Mọi sản phẩm trong kho kèm giá, tồn kho bán lẻ. state: selling đang bán, out hết hàng, blocked có giá nhưng khách chưa thấy, none không bán. */
    public function products(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));
        $like = '%'.addcslashes($q, '%_\\').'%';
        $status = (string) $request->query('status');
        $retail = DB::table('store_products')->get()->keyBy('product_id');
        $categories = DB::table('store_categories')->pluck('name', 'id');
        $all = Product::query()->withCurrentContents()
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->whereAny(['id', 'sku'], 'like', $like)
                ->orWhereHas('contents', fn ($c) => $c->where('name', 'like', $like))))
            ->orderBy('id')->get()->map(function (Product $p) use ($retail, $categories) {
                $name = $p->currentContents()->first()?->name;
                $sale = $retail[$p->id] ?? null;
                // Cùng điều kiện với Product::scopeReady, là thứ quyết định người mua có thấy sản phẩm
                $problem = match (true) {
                    ! $p->active => 'Sản phẩm đang ẩn. Mở sản phẩm, tab Cơ bản, tích Gửi sản phẩm này cho khách.',
                    $name === null => 'Chưa có tên và mô tả trong đợt đang dùng. Mở sản phẩm, tab Tên và mô tả để viết.',
                    default => '',
                };

                return ['id' => $p->id, 'name' => Product::firstVariant((string) $name), 'problem' => $problem,
                    'product_line' => (string) $p->product_line, 'category' => $categories[$sale?->category_id] ?? '',
                    'retail' => $sale ? ['price' => (int) $sale->price, 'stock' => (int) $sale->stock, 'category_id' => $sale->category_id] : null,
                    'state' => match (true) {
                        ! $sale => 'none',
                        $problem !== '' => 'blocked',
                        default => $sale->stock > 0 ? 'selling' : 'out',
                    }];
            });
        $found = $status === '' ? $all : $all->where('state', $status);
        $pages = max(1, (int) ceil($found->count() / self::PER_PAGE));
        $page = min($pages, max(1, $request->integer('page', 1)));

        return response()->json(['page' => $page, 'total_pages' => $pages, 'total' => $found->count(),
            'counts' => ['total' => $all->count()] + array_merge(['selling' => 0, 'out' => 0, 'blocked' => 0, 'none' => 0], $all->countBy('state')->all()),
            'items' => $found->forPage($page, self::PER_PAGE)->values()]);
    }

    /** Giá, tồn kho và danh mục bán lẻ. Giá trống là thôi bán lẻ. Không gửi category_id thì giữ danh mục cũ. */
    public function product(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate(['price' => 'nullable|integer|min:1000|max:1000000000', 'stock' => 'required_with:price|nullable|integer|min:0|max:1000000',
            'category_id' => 'sometimes|nullable|integer|exists:store_categories,id'],
            ['category_id' => 'Danh mục này đã bị xóa. Đóng cửa sổ rồi mở lại để chọn danh mục khác.'], ['price' => 'giá bán lẻ', 'stock' => 'tồn kho']);
        if (($data['price'] ?? null) === null) {
            DB::table('store_products')->where('product_id', $product->id)->delete();
        } else {
            DB::table('store_products')->updateOrInsert(['product_id' => $product->id], $data);
        }

        return response()->json(['retail' => DB::table('store_products')->where('product_id', $product->id)->first(['price', 'stock', 'category_id'])]);
    }

    public function settings(): JsonResponse
    {
        $config = Store::config();
        foreach (Store::SECRETS as $key) {
            $config["has_$key"] = $config[$key] !== '';
            unset($config[$key]);
        }

        unset($config['test_login']);

        return response()->json($config + ['logo_preview' => MediaLink::imageUrl($config['logo'], PublicStore::LOGO_WIDTH), 'dev_machine' => Store::onDevMachine(), 'banks' => Payment::BANKS, 'notify_url' => url('v1/store/zalo/notify')]);
    }

    /** Access token thử để đăng nhập Mini App khi chạy trên máy, chưa cần Zalo. */
    public function testToken(): JsonResponse
    {
        return response()->json(['access_token' => Store::createTestToken()]);
    }

    public function update(Request $request): JsonResponse
    {
        $names = ['name' => 'tên cửa hàng', 'logo' => 'link logo', 'phone' => 'số điện thoại', 'shipping_fee' => 'phí giao hàng', 'point_spend' => 'số tiền được 1 điểm', 'bank_bin' => 'ngân hàng', 'account_no' => 'số tài khoản',
            'account_name' => 'tên chủ tài khoản', 'app_id' => 'Mini App ID', 'app_secret' => 'App Secret', 'private_key' => 'Private Key'];
        $data = $request->validate(['enabled' => 'required|boolean', 'sandbox' => 'required|boolean', 'name' => 'nullable|string|max:100', 'logo' => 'nullable|string|max:500',
            'phone' => ['nullable', 'string', 'regex:/^0\d{8,10}$/'], 'shipping_fee' => 'nullable|integer|min:0|max:10000000',
            'point_spend' => 'nullable|integer|min:0|max:1000000000',
            'bank_bin' => ['nullable', Rule::in(array_keys(Payment::BANKS))], 'account_no' => ['nullable', 'string', 'regex:/^[0-9]{4,20}$/'],
            'account_name' => 'nullable|string|max:60', 'app_id' => ['nullable', 'string', 'regex:/^\d{5,30}$/'],
            'app_secret' => 'nullable|string|max:200', 'private_key' => 'nullable|string|max:200'], [], $names);
        // Ô khóa để trống là giữ khóa cũ
        $data = array_filter($data, fn ($v, $k) => $v !== null || ! in_array($k, Store::SECRETS, true), ARRAY_FILTER_USE_BOTH);
        if (isset($data['logo'])) {
            try {
                $data['logo'] = MediaLink::parse($data['logo'])->url;
            } catch (ApiException $e) {
                throw ValidationException::withMessages(['logo' => $e->getMessage()]);
            }
        }
        $data['shipping_fee'] = (int) ($data['shipping_fee'] ?? 0);
        $data['point_spend'] = (int) ($data['point_spend'] ?? 0);
        $data['account_name'] = strtoupper(Str::ascii((string) ($data['account_name'] ?? '')));
        $data = array_map(fn ($v) => $v ?? '', $data);
        $missing = array_diff_key(array_filter(array_merge(Store::config(), $data), fn ($v) => $v === ''), ['enabled' => 0, 'logo' => 0]);
        if ($data['enabled'] && $missing) {
            throw ApiException::invalid('Muốn mở cửa hàng thì điền thêm: '.implode(', ', array_intersect_key($names, $missing)).'.');
        }
        Store::save($data);

        return $this->settings();
    }
}
