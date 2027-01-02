<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\StoreController as PublicStore;
use App\Models\Product;
use App\Models\StoreArticle;
use App\Models\StoreCoupon;
use App\Models\StoreOrder;
use App\Models\StoreReview;
use App\Models\StoreVariant;
use App\Services\MediaLink;
use App\Services\Payment;
use App\Services\Store;
use App\Services\StoreProductWeb;
use App\Services\StoreSlug;
use App\Services\StoreCare;
use App\Services\StoreErasure;
use App\Services\StoreLoyalty;
use App\Services\StoreWeb;
use App\Services\StoreWheel;
use App\Services\Telegram;
use App\Services\ZaloMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

use function Illuminate\Support\defer;

/** Bán lẻ: nhân viên xác nhận đơn và tiền, giá và tồn kho bán lẻ, cài đặt cửa hàng. */
class StoreController
{
    private const PER_PAGE = 50;

    public function orders(Request $request): JsonResponse
    {
        $status = (string) $request->query('status');
        $q = trim((string) $request->query('q'));
        $source = (string) $request->query('source');
        $orders = StoreOrder::query()->when($request->query('buyer'), fn ($query, $buyer) => $query->where('buyer', $buyer))
            ->when(isset(StoreOrder::SOURCES[$source]), fn ($query) => $query->where('source', $source));
        $debt = fn ($query) => $query->where(['status' => 'done', 'payment' => 'unpaid']);        // đã giao mà chưa thu tiền
        $page = $orders->clone()->when($status === 'debt', $debt)->when($status === 'owed', fn ($query) => $query->owed())->when(isset(StoreOrder::STATUSES[$status]), fn ($query) => $query->where('status', $status))
            ->when($q !== '', fn ($query) => $query->search($q))
            ->orderByDesc('id')->paginate(self::PER_PAGE);
        $counts = StoreOrder::counts($orders);

        return response()->json(['page' => $page->currentPage(), 'total_pages' => $page->lastPage(), 'total' => $page->total(),
            'counts' => ['total' => array_sum($counts), 'debt' => $debt($orders->clone())->count(), 'owed' => $orders->clone()->owed()->count()] + $counts,
            'overdue' => Store::overdue(48)->count(), 'hold_hours' => Store::config()['hold_hours'],
            'items' => collect($page->items())->map($this->row(...))->all()]);
    }

    /**
     * Người mua lẻ. status: loyal khách thân thiết, away lâu chưa quay lại, agreed đồng ý nhận tin ưu đãi (StoreCare), bỏ trống là mọi khách, ai mua gần nhất đứng trước.
     * Tên và số điện thoại lấy từ đơn mới nhất; tìm bằng mã đơn hoặc số điện thoại đầy đủ vì hai cột đó mã hóa.
     */
    public function customers(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));
        $source = (string) $request->query('source');
        $page = StoreCare::buyers((string) $request->query('status'), $q, $source)->toBase()->paginate(self::PER_PAGE);
        $buyers = collect($page->items())->pluck('buyer')->all();
        $invited = StoreOrder::invited($buyers);
        $contacts = StoreCare::contacts($buyers);
        $kinds = StoreWeb::kinds($buyers);
        $last = StoreOrder::query()->findMany(collect($page->items())->pluck('last_id'))->keyBy('buyer');

        return response()->json(['page' => $page->currentPage(), 'total_pages' => $page->lastPage(), 'total' => $page->total(),
            'counts' => ['total' => StoreCare::count('', $q, $source), 'loyal' => StoreCare::count('loyal', $q, $source), 'away' => StoreCare::count('away', $q, $source), 'agreed' => StoreCare::count('agreed', $q, $source)],
            'items' => collect($page->items())->map(fn ($c) => ['buyer' => $c->buyer, 'kind' => $kinds[$c->buyer], 'sources' => explode(',', $c->sources), 'orders' => (int) $c->orders, 'spent' => (int) $c->spent, 'points' => (int) $c->balance + (int) ($invited[$c->buyer] ?? 0),
                'bought' => (int) $c->bought, 'goods' => (int) $c->goods, 'tier' => StoreLoyalty::name((int) $c->goods), 'last_at' => $last[$c->buyer]->created_at->toIso8601String()]
                + $last[$c->buyer]->only(['name', 'phone']) + ($contacts[$c->buyer] ?? ['stopped' => false, 'stopped_self' => false, 'agreed_at' => null, 'offers_left' => StoreCare::OFFERS_PER_MONTH, 'contact' => null]))->all()]);
    }

    /** Ghi một lần nhắn khách; kind voucher thì tạo mã tặng riêng. Trang quản trị soạn sẵn tin, chủ cửa hàng tự gửi trên Zalo. Mã Zalo gửi trong nội dung như eraseCustomer. */
    public function contactCustomer(Request $request): JsonResponse
    {
        $data = $request->validate(['buyer' => 'required|string|max:64', 'kind' => ['required', Rule::in(['thanks', 'voucher'])],
            'discount' => 'required_if:kind,voucher|nullable|integer|min:1000|max:1000000000', 'min_goods' => 'required_if:kind,voucher|nullable|integer|gt:discount|max:1000000000',
            'days' => 'required_if:kind,voucher|nullable|integer|min:1|max:365'],
            ['min_goods.gt' => 'Đơn tối thiểu phải lớn hơn số tiền giảm.', 'required_if' => 'Tặng voucher thì cần điền :attribute.'],
            ['buyer' => 'mã khách', 'kind' => 'loại tin', 'discount' => 'số tiền giảm', 'min_goods' => 'đơn tối thiểu', 'days' => 'số ngày dùng']);
        $coupon = StoreCare::contact($data['buyer'], $data['kind'], (string) $request->attributes->get('account')->username, (int) ($data['discount'] ?? 0), (int) ($data['min_goods'] ?? 0), (int) ($data['days'] ?? 0));

        return response()->json(['coupon' => $coupon?->toApi()]);
    }

    /** Khách báo không muốn nhận tin, hoặc bỏ dấu đã đánh nhầm. */
    public function stopCustomer(Request $request): JsonResponse
    {
        $data = $request->validate(['buyer' => 'required|string|max:64', 'stopped' => 'required|boolean'], [], ['buyer' => 'mã khách', 'stopped' => 'lựa chọn']);
        StoreCare::stop($data['buyer'], (bool) $data['stopped'], (string) $request->attributes->get('account')->username);

        return response()->json(['stopped' => (bool) $data['stopped']]);
    }

    /** Đánh giá của khách, mới nhất trước. status: low từ 3 sao trở xuống, hidden đang ẩn. Tìm theo mã đơn, mã sản phẩm hoặc chữ trong bình luận. */
    public function reviews(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));
        $like = '%'.addcslashes($q, '%_\\').'%';
        $low = fn ($query) => $query->where('stars', '<=', 3);
        $hidden = fn ($query) => $query->whereNotNull('hidden_at');
        $page = StoreReview::query()->when($request->query('status') === 'low', $low)->when($request->query('status') === 'hidden', $hidden)
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->whereAny(['product_id', 'comment'], 'like', $like)->orWhereIn('order_id', StoreOrder::query()->search($q)->select('id'))))
            ->orderByDesc('id')->paginate(self::PER_PAGE);

        return response()->json(['page' => $page->currentPage(), 'total_pages' => $page->lastPage(), 'total' => $page->total(),
            'counts' => ['total' => StoreReview::query()->count(), 'low' => $low(StoreReview::query())->count(), 'hidden' => $hidden(StoreReview::query())->count()],
            'items' => $this->reviewRows(collect($page->items()))]);
    }

    /** Ẩn đánh giá vi phạm hoặc hiện lại. Bắt buộc có lý do, khách viết đánh giá thấy lý do này. */
    public function updateReview(Request $request, int $review): JsonResponse
    {
        $data = $request->validate(['hidden' => 'required|boolean', 'reason' => 'required_if_accepted:hidden|nullable|string|max:200'],
            ['reason.required_if_accepted' => 'Chọn lý do ẩn đánh giá này.'], ['reason' => 'lý do']);
        $review = StoreReview::query()->find($review) ?? throw ApiException::notFound('Đánh giá này đã bị xóa. Tải lại trang để xem danh sách mới.');
        $review->update($data['hidden'] ? ['hidden_at' => now(), 'hidden_by' => (string) $request->attributes->get('account')->username, 'hidden_reason' => $data['reason']]
            : ['hidden_at' => null, 'hidden_by' => '', 'hidden_reason' => '']);

        return response()->json($this->reviewRows(collect([$review]))[0]);
    }

    private function reviewRows(Collection $reviews): array
    {
        $orders = StoreOrder::query()->findMany($reviews->pluck('order_id'), ['id', 'code', 'items'])->keyBy('id');

        return $reviews->map(fn (StoreReview $r) => $r->toApi() + ['product_id' => $r->product_id, 'order_id' => $r->order_id, 'order_code' => $orders[$r->order_id]->code,
            'product' => collect($orders[$r->order_id]->items)->firstWhere('product_id', $r->product_id)['name'] ?? $r->product_id,
            'hidden_at' => $r->hidden_at?->toIso8601String(), 'hidden_by' => $r->hidden_by, 'hidden_reason' => $r->hidden_reason])->values()->all();
    }

    /** Xóa dữ liệu của một khách theo yêu cầu. Mã Zalo gửi trong nội dung, không nằm trên địa chỉ, để nhật ký API không ghi lại. */
    public function eraseCustomer(Request $request): JsonResponse
    {
        $data = $request->validate(['buyer' => 'required|string|max:64'], [], ['buyer' => 'mã khách']);

        return response()->json(StoreErasure::request($data['buyer'], (string) $request->attributes->get('account')->username));
    }

    /** Người nhận của đơn đang giữ theo luật, chỉ để đối chiếu khi cơ quan nhà nước yêu cầu hoặc có tranh chấp. Mỗi lần xem ghi vào lịch sử đơn. */
    public function heldReceiver(Request $request, int $order): JsonResponse
    {
        $order = StoreOrder::query()->whereNotNull('erase_at')->whereNull('erased_at')->find($order)
            ?? throw ApiException::notFound('Đơn này không còn thông tin người nhận.');
        $order->log((string) $request->attributes->get('account')->username, 'Xem người nhận đang giữ theo luật');

        return response()->json($order->only(['name', 'phone', 'address']));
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

    /** Mã giảm giá của cửa hàng, không gồm quà cảm ơn tặng riêng từng khách. used: số đơn đang dùng mã, không tính đơn hủy. */
    public function coupons(): JsonResponse
    {
        $used = fn ($query) => StoreOrder::query()->where('status', '<>', 'canceled')->whereIn('coupon_id', $query->select('id'));
        $gifts = fn (bool $wheel) => StoreCoupon::query()->whereNotNull('buyer')->whereNotNull('order_id')->whereIn('order_id', DB::table('store_spins')->select('order_id'), 'and', ! $wheel);
        $counts = $used(StoreCoupon::query()->whereNull('buyer'))->groupBy('coupon_id')->selectRaw('coupon_id, count(*) as n')->pluck('n', 'coupon_id');

        return response()->json(['items' => StoreCoupon::query()->whereNull('buyer')->orderByDesc('id')->get()->map(fn (StoreCoupon $c) => ['ends_on' => $c->ends_at?->format('Y-m-d'), 'used' => $n = (int) ($counts[$c->id] ?? 0),
            'state' => match (true) {
                ! $c->active => 'off',
                $c->ends_at?->isPast() ?? false => 'ended',
                $c->total_limit !== null && $n >= $c->total_limit => 'out',
                default => 'running',
            }] + $c->only(['id', 'code', 'name', 'discount', 'min_goods', 'total_limit', 'buyer_limit', 'listed', 'active'])),
            'thanks' => ['given' => $gifts(false)->count(), 'used' => $used($gifts(false))->count()],
            'care' => ['given' => ($care = StoreCoupon::query()->whereNotNull('buyer')->whereNull('order_id'))->count(), 'used' => $used($care)->count()],
            'wheel' => ['given' => DB::table('store_spins')->count(), 'used' => $used($gifts(true))->count(), 'spent' => StoreWheel::spent(), 'budget' => Store::config()['wheel_budget'], 'on' => Store::config()['wheel_on'], 'open' => StoreWheel::show() !== null]]);
    }

    /** Thêm hoặc sửa mã giảm giá. Đơn đã dùng mã giữ nguyên như lúc đặt. */
    public function saveCoupon(Request $request, ?int $coupon = null): JsonResponse
    {
        $request->merge(['code' => StoreCoupon::clean((string) $request->input('code'))]);
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^[A-Z0-9]{3,20}$/', Rule::unique('store_coupons')->ignore($coupon)], 'name' => 'required|string|max:100',
            'discount' => 'required|integer|min:1000|max:1000000000', 'min_goods' => 'required|integer|gt:discount|max:1000000000', 'ends_on' => 'nullable|date_format:Y-m-d',
            'total_limit' => 'nullable|integer|min:1|max:1000000', 'buyer_limit' => 'required|integer|min:1|max:1000', 'listed' => 'required|boolean', 'active' => 'required|boolean'],
            ['code.regex' => 'Mã gồm 3 đến 20 chữ không dấu và số, ví dụ TET2027.', 'code.unique' => 'Đã có mã này. Đặt mã khác hoặc sửa mã cũ.', 'min_goods.gt' => 'Đơn tối thiểu phải lớn hơn số tiền giảm.'],
            ['code' => 'mã', 'name' => 'tên', 'discount' => 'số tiền giảm', 'min_goods' => 'đơn tối thiểu', 'ends_on' => 'ngày hết hạn', 'total_limit' => 'tổng số lượt', 'buyer_limit' => 'số lượt mỗi khách']);
        $row = $coupon ? StoreCoupon::query()->whereNull('buyer')->find($coupon) ?? throw ApiException::notFound('Mã này đã bị xóa. Tải lại trang để xem danh sách mới.') : new StoreCoupon;
        $row->fill(array_diff_key($data, ['ends_on' => 0]) + ['ends_at' => isset($data['ends_on']) ? $data['ends_on'].' 23:59:59' : null, 'total_limit' => null])->save();

        return $this->coupons();
    }

    public function deleteCoupon(int $coupon): JsonResponse
    {
        StoreCoupon::query()->whereNull('buyer')->where('id', $coupon)->delete();

        return $this->coupons();
    }

    /** Danh mục sản phẩm trên Mini App. products: số sản phẩm đã xếp vào, visible: trong đó khách đang thấy. */
    public function categories(): JsonResponse
    {
        $count = fn ($query) => $query->whereNotNull('store_products.category_id')->groupBy('store_products.category_id')
            ->selectRaw('store_products.category_id, count(*) as n')->pluck('n', 'category_id');
        $all = $count(DB::table('store_products'));
        $visible = $count(Product::query()->retail()->toBase());

        return response()->json(['items' => DB::table('store_categories')->orderBy('position')->orderBy('id')->get()
            ->map(fn ($c) => (array) $c + ['slug' => StoreSlug::of(StoreSlug::CATEGORY, $c->id), 'products' => (int) ($all[$c->id] ?? 0), 'visible' => (int) ($visible[$c->id] ?? 0)])]);
    }

    public function saveCategory(Request $request, ?int $category = null): JsonResponse
    {
        $order = 'Thứ tự là số từ 1.';
        $data = $request->validate(['name' => 'required|string|max:40', 'position' => 'required|integer|min:1|max:1000000', 'slug' => 'sometimes|nullable|string|max:120',
            'web_title' => 'sometimes|nullable|string|max:60', 'web_description' => 'sometimes|nullable|string|max:200', 'web_intro' => 'sometimes|nullable|string|max:5000'],
            ['position.required' => $order, 'position.integer' => $order, 'position.min' => $order],
            ['name' => 'tên danh mục', 'position' => 'thứ tự', 'slug' => 'đường dẫn', 'web_title' => 'tiêu đề trên Google', 'web_description' => 'mô tả trên Google', 'web_intro' => 'đoạn giới thiệu']);
        foreach (array_intersect(['web_title', 'web_description'], array_keys($data)) as $key) {
            $data[$key] = (string) $data[$key];
        }
        if (isset($data['web_intro'])) {
            try {
                $data['web_intro'] = StoreArticle::cleanBody($data['web_intro']);
            } catch (ApiException $e) {
                throw ValidationException::withMessages(['web_intro' => $e->getMessage()]);
            }
        }
        $slug = array_key_exists('slug', $data) ? (string) $data['slug'] : null;
        unset($data['slug']);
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
        DB::transaction(function () use ($category, $data, $slug) {
            $others = DB::table('store_categories')->where('id', '<>', $category ?? 0);
            if ($others->clone()->where('position', $data['position'])->exists()) {
                $others->where('position', '>=', $data['position'])->increment('position');      // nhường chỗ, để điền 1 là đứng đầu thật
            }
            if ($category) {
                DB::table('store_categories')->where('id', $category)->update($data);
            } else {
                $category = DB::table('store_categories')->insertGetId($data);
            }
            StoreSlug::save(StoreSlug::CATEGORY, $category, $slug, $data['name']);
        });

        return $this->categories();
    }

    /** Sản phẩm trong danh mục vẫn bán, chỉ thành chưa xếp. Banner đang mở danh mục này vẫn chạy nhưng không mở gì. */
    public function deleteCategory(int $category): JsonResponse
    {
        DB::transaction(function () use ($category) {
            DB::table('store_banners')->where(['link_type' => 'line', 'link_value' => (string) $category])->update(['link_type' => 'none', 'link_value' => '']);
            DB::table('store_categories')->where('id', $category)->delete();
            StoreSlug::forget(StoreSlug::CATEGORY, $category);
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

    /** Một đơn kèm lịch sử xử lý. */
    public function order(int $order): JsonResponse
    {
        return response()->json($this->detail(StoreOrder::query()->findOrFail($order)));
    }

    /**
     * Nhân viên đổi trạng thái, xác nhận tiền, sửa thông tin giao hàng. status = canceled ở đơn đã giao là khách trả hàng.
     * restock = false khi hàng hỏng, không nhập lại kho.
     */
    public function updateOrder(Request $request, int $order): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', Rule::in(array_keys(StoreOrder::STATUSES))], 'payment' => ['sometimes', Rule::in(['paid', 'refunded'])],
            'reason' => 'nullable|string|max:200', 'restock' => 'boolean', 'carrier' => 'sometimes|nullable|string|max:60', 'tracking_code' => 'sometimes|nullable|string|max:60',
            'staff_note' => 'sometimes|nullable|string|max:1000', 'receiver' => 'sometimes|array', 'receiver.name' => 'required_with:receiver|string|max:100',
            'receiver.phone' => ['required_with:receiver', 'string', 'regex:/^0\d{9}$/'], 'receiver.address' => 'required_with:receiver|string|max:300'],
            ['receiver.phone.regex' => 'Số điện thoại cần đủ 10 chữ số, bắt đầu bằng 0.'],
            ['reason' => 'lý do', 'carrier' => 'đơn vị giao', 'tracking_code' => 'mã vận đơn', 'staff_note' => 'ghi chú nội bộ',
                'receiver.name' => 'tên người nhận', 'receiver.phone' => 'số điện thoại', 'receiver.address' => 'địa chỉ']);
        $by = (string) $request->attributes->get('account')->username;
        [$order, $tell, $moved] = DB::transaction(function () use ($order, $data, $by) {
            $order = StoreOrder::query()->lockForUpdate()->findOrFail($order);
            $tell = null;
            $before = $order->status;
            $this->editDelivery($order, $data, $by);
            if (isset($data['payment']) && $data['payment'] !== $order->payment) {
                if ($order->payment !== ($data['payment'] === 'paid' ? 'unpaid' : 'paid') || ($data['payment'] === 'paid' && $order->status === 'canceled')) {
                    throw ApiException::invalid('Đơn này vừa được người khác xử lý. Đóng cửa sổ rồi mở lại đơn để xem.');
                }
                $order->payment = $data['payment'];
                if ($data['payment'] === 'paid') {
                    $order->paid_at = now();
                } else {
                    StoreCoupon::takeBack($order);
                }
                $order->log($by, $data['payment'] === 'paid' ? 'Đã nhận tiền' : 'Đã hoàn tiền');
                $tell = $data['payment'] === 'paid' ? 1 : 2;
            }
            if (isset($data['status']) && $data['status'] !== $order->status) {
                if ($data['status'] === 'canceled') {
                    $order->cancel($by, (string) ($data['reason'] ?? ''), (bool) ($data['restock'] ?? true));
                    $tell ??= $order->payment === 'unpaid' ? -1 : null;
                } else {
                    $order->moveTo($data['status'], $by);
                }
            }
            $order->save();

            return [$order, $tell, $order->status !== $before];
        }, 3);
        if ($moved) {
            defer(fn () => ZaloMessage::send($order))->always();
        }

        return response()->json($this->detail($order) + ['warning' => $tell === null ? '' : Store::tellZalo($order, $tell)]);
    }

    /** Xác nhận nhiều đơn một lúc. Đơn nào vừa bị hủy hoặc đã xử lý thì bỏ qua và nói lý do, các đơn khác vẫn được xác nhận. */
    public function confirmOrders(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => 'required|list|max:'.self::PER_PAGE, 'ids.*' => 'required|integer|distinct'], [], ['ids' => 'các đơn']);
        $by = (string) $request->attributes->get('account')->username;
        $done = $skipped = [];
        foreach ($data['ids'] as $id) {
            [$order, $problem] = DB::transaction(function () use ($id, $by) {
                $order = StoreOrder::query()->lockForUpdate()->find($id);
                $problem = match (true) {
                    ! $order => 'không còn đơn này',
                    $order->status !== 'new' => 'đang ở trạng thái '.StoreOrder::STATUSES[$order->status],
                    $order->payment === 'refunded' => 'đã hoàn tiền cho khách',
                    default => '',
                };
                if ($problem === '') {
                    $order->moveTo('confirmed', $by);
                    $order->save();
                }

                return [$order, $problem];
            }, 3);
            $problem === '' ? $done[] = $order : $skipped[] = ['code' => $order->code ?? "số $id", 'reason' => $problem];
        }
        defer(fn () => array_map(ZaloMessage::send(...), $done))->always();

        return response()->json(['confirmed' => count($done), 'skipped' => $skipped]);
    }

    /** Vận đơn, ghi chú nội bộ, và người nhận khi hàng chưa gửi. Lịch sử chỉ ghi đã sửa gì, không ghi thông tin khách. */
    private function editDelivery(StoreOrder $order, array $data, string $by): void
    {
        $names = ['carrier' => 'đơn vị giao', 'tracking_code' => 'mã vận đơn', 'staff_note' => 'ghi chú nội bộ', 'name' => 'tên người nhận', 'phone' => 'số điện thoại', 'address' => 'địa chỉ'];
        $new = array_map(strval(...), array_intersect_key($data, array_flip(['carrier', 'tracking_code', 'staff_note'])) + ($data['receiver'] ?? []));
        $changed = array_filter($new, fn ($value, $key) => $value !== (string) $order->$key, ARRAY_FILTER_USE_BOTH);
        if (array_intersect_key($changed, ['name' => 1, 'phone' => 1, 'address' => 1]) && ! in_array($order->status, ['new', 'confirmed'], true)) {
            throw ApiException::invalid('Đơn đã gửi đi hoặc đã hủy nên không sửa được người nhận. Báo đơn vị giao hàng để đổi địa chỉ.');
        }
        if ($changed) {
            $order->fill($changed);
            $order->log($by, 'Sửa '.implode(', ', array_intersect_key($names, $changed)));
        }
    }

    private function detail(StoreOrder $order): array
    {
        return $this->row($order) + ['staff_note' => (string) $order->staff_note,
            'events' => DB::table('store_order_events')->where('order_id', $order->id)->orderByDesc('id')->limit(100)->get()
                ->map(fn ($e) => ['at' => Carbon::parse($e->created_at)->toIso8601String(), 'by' => $e->by, 'text' => $e->text])];
    }

    /** Số việc đang chờ, hiện ở menu và Tổng quan. Trang quản trị hỏi mỗi phút. */
    public function waiting(Request $request): JsonResponse
    {
        defer(ZaloMessage::keepAlive(...))->always();
        defer(Store::expireOrders(...))->always();
        defer(StoreErasure::runDue(...))->always();
        $level = Store::config()['low_stock'];
        $selling = fn () => Product::query()->retail()->where('store_products.stock', '>', 0);

        $latest = StoreOrder::query()->latest('id')->first(['id', 'code']);

        return response()->json(['new' => StoreOrder::query()->where('status', 'new')->count(), 'owed' => StoreOrder::query()->owed()->count(), 'latest' => $latest->id ?? 0, 'latest_code' => $latest->code ?? '',
            'low' => $selling()->where(fn ($query) => $query->where('store_products.stock', '<=', $level)->orWhereHas('variants', fn ($v) => $v->where('stock', '<=', $level)))->count(),
            'out' => Product::query()->retail()->where('store_products.stock', 0)->count(),
            // Tiền về chưa khớp: chỉ chủ mở được mục Doanh thu
            'unmatched' => $request->attributes->get('account')->isStaff() ? 0 : DB::table('payments')->where('status', 'unmatched')->count()]);
    }

    /** Hỏi Zalo các mẫu tin đã điền dùng được chưa, giá bao nhiêu. */
    public function zaloMessages(): JsonResponse
    {
        return response()->json(['items' => ZaloMessage::check()]);
    }

    /** Tìm Chat ID và gửi tin thử. */
    public function telegram(): JsonResponse
    {
        return response()->json(['telegram_chat' => Telegram::test()]);
    }

    private function row(StoreOrder $order): array
    {
        return ['id' => $order->id, 'buyer' => $order->buyer, 'zalo_done' => $order->zalo_order_id !== '',
            'erase_at' => $order->erase_at?->toIso8601String(), 'erased' => $order->erased_at !== null] + $order->toApi();
    }

    /** Mọi sản phẩm trong kho kèm giá, tồn kho bán lẻ. state: selling đang bán, out hết hàng, blocked có giá nhưng khách chưa thấy, none không bán. */
    public function products(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));
        $like = '%'.addcslashes($q, '%_\\').'%';
        $status = (string) $request->query('status');
        $retail = DB::table('store_products')->get()->keyBy('product_id');
        $variants = StoreVariant::query()->orderBy('position')->get()->groupBy('product_id');
        $articles = DB::table('store_product_articles')->orderBy('position')->get()->groupBy('product_id');
        $web = DB::table('store_product_web')->get()->keyBy('product_id');
        $categories = DB::table('store_categories')->pluck('name', 'id');
        $low = Store::config()['low_stock'];
        $all = Product::query()->withCurrentContents()
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->whereAny(['id', 'sku'], 'like', $like)
                ->orWhereHas('contents', fn ($c) => $c->where('name', 'like', $like))))
            ->orderBy('id')->get()->map(function (Product $p) use ($retail, $variants, $articles, $web, $categories, $low) {
                $name = $p->currentContents()->first()?->name;
                $sale = $retail[$p->id] ?? null;
                $kinds = $variants[$p->id] ?? collect();
                // Cùng điều kiện với Product::scopeListed, là thứ quyết định người mua có thấy sản phẩm
                $problem = match (true) {
                    ! $p->active => 'Sản phẩm đang ẩn. Mở sản phẩm, tab Cơ bản, tích Đang bán.',
                    $name === null => 'Chưa có tên và mô tả trong đợt đang dùng. Mở sản phẩm, tab Tên và mô tả để viết.',
                    default => '',
                };

                return ['id' => $p->id, 'name' => Product::firstVariant((string) $name), 'problem' => $problem,
                    'product_line' => (string) $p->product_line, 'category' => $categories[$sale?->category_id] ?? '',
                    'retail_only' => $p->retail_only,
                    'retail' => $sale ? self::retail($sale, $kinds, $articles[$p->id] ?? collect()) : null,
                    'web' => StoreProductWeb::form($web[$p->id] ?? null),
                    'low' => $sale && $problem === '' && $sale->stock > 0 && ($sale->stock <= $low || $kinds->contains('stock', '<=', $low)),
                    'state' => match (true) {
                        ! $sale => 'none',
                        $problem !== '' => 'blocked',
                        default => $sale->stock > 0 ? 'selling' : 'out',
                    }];
            });
        $found = match ($status) {
            '' => $all,
            'low' => $all->where('low', true),
            default => $all->where('state', $status),
        };
        $pages = max(1, (int) ceil($found->count() / self::PER_PAGE));
        $page = min($pages, max(1, $request->integer('page', 1)));

        return response()->json(['page' => $page, 'total_pages' => $pages, 'total' => $found->count(),
            'counts' => ['total' => $all->count(), 'low' => $all->where('low', true)->count()] + array_merge(['selling' => 0, 'out' => 0, 'blocked' => 0, 'none' => 0], $all->countBy('state')->all()),
            'items' => $found->forPage($page, self::PER_PAGE)->values()]);
    }

    /**
     * Giá, tồn kho và danh mục bán lẻ. Giá trống là thôi bán lẻ. Không gửi category_id, sale_price thì giữ như cũ.
     * variants: phân loại hàng (combo), khi đó giá và tồn kho nằm ở từng loại, price và stock bên ngoài bỏ qua; mảng trống là thôi chia loại.
     * article_ids: các bài Cỏ cây ở mục Thảo mộc của trang sản phẩm, theo thứ tự hiện; không gửi thì giữ như cũ.
     * stock_was: tồn kho lúc mở cửa sổ. Có gửi thì chỉ cộng trừ phần chênh, để đơn đặt trong lúc đang sửa không bị mất.
     */
    public function product(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate(['price' => 'nullable|integer|min:1000|max:1000000000', 'stock' => 'required_with:price|nullable|integer|min:0|max:1000000',
            'stock_was' => 'nullable|integer|min:0', 'category_id' => 'sometimes|nullable|integer|exists:store_categories,id',
            'sale_price' => 'sometimes|nullable|integer|min:1000|lt:price', 'sale_until' => 'sometimes|nullable|date_format:Y-m-d|after_or_equal:today',
            'slug' => 'sometimes|nullable|string|max:120', 'article_ids' => 'sometimes|list|max:'.StoreArticle::MAX_PLANTS, 'article_ids.*' => 'integer|distinct',
            'variant_name' => 'nullable|string|max:30', 'variants' => 'sometimes|list|max:'.StoreVariant::MAX, 'variants.*.id' => 'nullable|integer|distinct',
            'variants.*.name' => 'required|string|max:40|distinct:ignore_case', 'variants.*.price' => 'required|integer|min:1000|max:1000000000',
            'variants.*.sale_price' => 'nullable|integer|min:1000|lt:variants.*.price', 'variants.*.stock' => 'required|integer|min:0|max:1000000', 'variants.*.stock_was' => 'nullable|integer|min:0'] + StoreProductWeb::RULES,
            ['category_id' => 'Danh mục này đã bị xóa. Đóng cửa sổ rồi mở lại để chọn danh mục khác.', 'sale_price.lt' => 'Giá khuyến mãi phải thấp hơn giá bán lẻ.',
                'variants.*.name.distinct' => 'Có hai phân loại trùng tên. Đặt tên khác nhau.', 'variants.*.sale_price.lt' => 'Giá khuyến mãi của phân loại phải thấp hơn giá bán của loại đó.',
                'article_ids.max' => 'Mỗi sản phẩm gắn tối đa '.StoreArticle::MAX_PLANTS.' bài về thảo mộc. Bỏ tích bớt rồi lưu lại.',
                'sale_until' => 'Ngày hết khuyến mãi phải từ hôm nay trở đi. Bỏ trống nếu chưa định ngày.',
                'faqs.max' => 'Mỗi sản phẩm có tối đa '.StoreProductWeb::MAX_FAQS.' câu hỏi. Xóa bớt rồi lưu lại.'],
            ['slug' => 'đường dẫn', 'price' => 'giá bán lẻ', 'stock' => 'tồn kho', 'sale_price' => 'giá khuyến mãi', 'variant_name' => 'tên nhóm phân loại', 'variants' => 'phân loại', 'variants.*.name' => 'tên phân loại',
                'variants.*.price' => 'giá của phân loại', 'variants.*.sale_price' => 'giá khuyến mãi của phân loại', 'variants.*.stock' => 'tồn kho của phân loại',
                'web_description' => 'mô tả riêng cho website', 'faqs' => 'câu hỏi thường gặp', 'faqs.*.q' => 'câu hỏi', 'faqs.*.a' => 'câu trả lời']);
        $web = StoreProductWeb::clean($data);
        $variants = $data['variants'] ?? null;
        $articles = $data['article_ids'] ?? null;
        $slug = array_key_exists('slug', $data) ? (string) $data['slug'] : null;
        unset($data['variants'], $data['article_ids'], $data['slug'], $data['web_description'], $data['faqs']);
        $data['variant_name'] = $variants ? (string) ($data['variant_name'] ?? '') : '';
        if ($variants || ($data['price'] ?? null) !== null) {
            DB::transaction(fn () => StoreSlug::save(StoreSlug::PRODUCT, $product->id, $slug, $product->id));       // sai đường dẫn thì dừng trước khi đổi giá, kho
        }
        StoreProductWeb::save($product->id, $web);
        if ($variants) {
            $this->saveVariants($product, $data, $variants);
        } elseif (($data['price'] ?? null) === null) {
            DB::table('store_products')->where('product_id', $product->id)->delete();
        } else {
            if (array_key_exists('sale_price', $data)) {
                $data['sale_until'] = $data['sale_price'] && isset($data['sale_until']) ? $data['sale_until'].' 23:59:59' : null;
            } else {
                unset($data['sale_until']);
            }
            DB::transaction(function () use ($product, $data, $variants) {
                $now = DB::table('store_products')->where('product_id', $product->id)->lockForUpdate()->first();
                $kinds = DB::table('store_variants')->where('product_id', $product->id);
                if ($variants === null && $kinds->exists()) {
                    throw ApiException::invalid('Sản phẩm này đang bán theo phân loại. Tải lại trang rồi sửa giá ở từng loại.');
                }
                $kinds->delete();
                if ($now && isset($data['stock_was'])) {
                    $data['stock'] = max(0, $now->stock + $data['stock'] - $data['stock_was']);
                }
                if ($now?->sale_price && ! array_key_exists('sale_price', $data) && $now->sale_price >= $data['price']) {
                    $data += ['sale_price' => null, 'sale_until' => null];        // giá mới đã thấp hơn giá khuyến mãi cũ
                }
                unset($data['stock_was']);
                DB::table('store_products')->updateOrInsert(['product_id' => $product->id], $data);
            }, 3);
        }
        $sale = DB::table('store_products')->where('product_id', $product->id)->first();
        if ($sale && $articles !== null) {
            StoreArticle::attach($product->id, $articles);
        }

        return response()->json(['retail' => $sale ? self::retail($sale) : null]);
    }

    /** Lưu từng loại, rồi ghi tổng tồn kho và giá loại rẻ nhất vào store_products. Loại có id thì giữ id để đơn cũ và giỏ của khách còn đúng. */
    private function saveVariants(Product $product, array $data, array $variants): void
    {
        DB::transaction(function () use ($product, $data, $variants) {
            DB::table('store_products')->where('product_id', $product->id)->lockForUpdate()->first();
            $now = StoreVariant::query()->where('product_id', $product->id)->lockForUpdate()->get()->keyBy('id');
            $rows = [];
            foreach ($variants as $i => $v) {
                $old = isset($v['id']) ? $now[$v['id']] ?? throw ApiException::invalid('Phân loại này vừa được người khác xóa. Đóng cửa sổ rồi mở lại để xem.') : null;
                $rows[] = ['id' => $old?->id, 'product_id' => $product->id, 'name' => $v['name'], 'price' => (int) $v['price'], 'sale_price' => $v['sale_price'] ?? null, 'position' => $i + 1,
                    'stock' => $old && isset($v['stock_was']) ? max(0, $old->stock + $v['stock'] - $v['stock_was']) : (int) $v['stock']];
            }
            $first = collect($rows)->sortBy(fn ($r) => $r['sale_price'] ?? $r['price'])->first();
            $onSale = array_filter(array_column($rows, 'sale_price'));
            DB::table('store_products')->updateOrInsert(['product_id' => $product->id], array_intersect_key($data, ['category_id' => 0]) + ['variant_name' => $data['variant_name'],
                'price' => $first['price'], 'sale_price' => $first['sale_price'], 'sale_until' => $onSale && isset($data['sale_until']) ? $data['sale_until'].' 23:59:59' : null,
                'stock' => array_sum(array_column($rows, 'stock'))]);
            StoreVariant::query()->where('product_id', $product->id)->whereNotIn('id', array_filter(array_column($rows, 'id')))->delete();
            foreach ($rows as $row) {
                DB::table('store_variants')->updateOrInsert(['id' => $row['id']], array_diff_key($row, ['id' => 0]));
            }
        }, 3);
    }

    /** Phần bán lẻ của một sản phẩm. sale_until: ngày cuối còn giảm; on_sale: đang giảm. */
    public static function retail(object $sale, ?Collection $variants = null, ?Collection $articles = null): array
    {
        $variants ??= StoreVariant::query()->where('product_id', $sale->product_id)->orderBy('position')->get();
        $articles ??= DB::table('store_product_articles')->where('product_id', $sale->product_id)->orderBy('position')->get();
        $discounted = $sale->sale_price !== null || $variants->whereNotNull('sale_price')->isNotEmpty();

        return ['slug' => StoreSlug::of(StoreSlug::PRODUCT, $sale->product_id), 'price' => (int) $sale->price, 'stock' => (int) $sale->stock, 'category_id' => $sale->category_id,
            'sale_price' => $sale->sale_price === null ? null : (int) $sale->sale_price, 'sale_until' => $sale->sale_until ? substr($sale->sale_until, 0, 10) : null,
            'variant_name' => $sale->variant_name, 'variants' => $variants->map->only(['id', 'name', 'price', 'sale_price', 'stock'])->values()->all(),
            'article_ids' => $articles->pluck('article_id')->all(), 'on_sale' => $discounted && ($sale->sale_until === null || Carbon::parse($sale->sale_until)->isFuture())];
    }

    public function settings(): JsonResponse
    {
        $config = Store::config();
        foreach (Store::SECRETS as $key) {
            $config["has_$key"] = $config[$key] !== '';
            unset($config[$key]);
        }

        unset($config['test_login']);

        return response()->json($config + ['has_zalo_refresh_token' => ZaloMessage::connected(), 'zalo_params' => ZaloMessage::PARAMS, 'logo_preview' => MediaLink::imageUrl($config['logo'], PublicStore::LOGO_WIDTH), 'dev_machine' => Store::onDevMachine(), 'banks' => Payment::BANKS, 'provinces' => config('provinces'), 'notify_url' => url('v1/store/zalo/notify'),
            'webhook_url' => url('v1/pay/sepay'), 'webhook_key' => Payment::config()['webhook_key']]);
    }

    /** Access token thử để đăng nhập Mini App khi chạy trên máy, chưa cần Zalo. */
    public function testToken(): JsonResponse
    {
        return response()->json(['access_token' => Store::createTestToken()]);
    }

    public function update(Request $request): JsonResponse
    {
        $names = ['name' => 'tên cửa hàng', 'logo' => 'link logo', 'phone' => 'số điện thoại', 'shipping_fee' => 'phí giao hàng', 'point_spend' => 'số tiền được 1 điểm', 'bank_bin' => 'ngân hàng', 'account_no' => 'số tài khoản',
            'account_name' => 'tên chủ tài khoản', 'app_id' => 'Mini App ID', 'app_secret' => 'App Secret', 'private_key' => 'Private Key',
            'free_ship_from' => 'mức miễn phí giao', 'first_discount' => 'số tiền giảm cho đơn đầu tiên', 'first_min' => 'đơn tối thiểu', 'thanks_discount' => 'số tiền giảm của quà cảm ơn', 'thanks_min' => 'đơn tối thiểu của quà cảm ơn', 'thanks_days' => 'hạn dùng quà cảm ơn', 'wheel_days' => 'hạn dùng mã vòng quay', 'wheel_budget' => 'mức chi mỗi tháng của vòng quay', 'wheel_prizes' => 'các giải của vòng quay',
            'wheel_prizes.*.discount' => 'số tiền giảm của giải', 'wheel_prizes.*.min_goods' => 'đơn tối thiểu của giải', 'wheel_prizes.*.rate' => 'tỉ lệ trúng', 'referral_points' => 'điểm giới thiệu', 'referral_min' => 'đơn tối thiểu của bạn được giới thiệu',
            'silver_from' => 'mức hạng Bạc', 'silver_bonus' => 'điểm cộng thêm hạng Bạc', 'gold_from' => 'mức hạng Vàng', 'gold_bonus' => 'điểm cộng thêm hạng Vàng', 'hold_hours' => 'số giờ giữ hàng', 'low_stock' => 'mức sắp hết hàng', 'telegram_token' => 'Bot token', 'telegram_chat' => 'Chat ID',
            'zalo_app_id' => 'ID ứng dụng Zalo', 'zalo_refresh_token' => 'refresh token', 'zalo_confirmed_id' => 'mã mẫu tin đơn đã xác nhận', 'zalo_shipping_id' => 'mã mẫu tin đơn đã gửi', 'web_url' => 'địa chỉ website', 'google_client_id' => 'Client ID của Google',
            'shipping_zones.*.name' => 'tên khu vực', 'shipping_zones.*.fee' => 'phí giao của khu vực', 'shipping_zones.*.provinces' => 'tỉnh thành của khu vực', 'shipping_zones.*.provinces.*' => 'tỉnh thành'];
        $data = $request->validate(['enabled' => 'sometimes|required|boolean', 'sandbox' => 'sometimes|required|boolean', 'name' => 'nullable|string|max:100', 'logo' => 'nullable|string|max:500',
            'phone' => ['nullable', 'string', 'regex:/^0\d{8,10}$/'], 'shipping_fee' => 'nullable|integer|min:0|max:10000000',
            'point_spend' => 'nullable|integer|min:0|max:1000000000',
            'bank_bin' => ['nullable', Rule::in(array_keys(Payment::BANKS))], 'account_no' => ['nullable', 'string', 'regex:/^[0-9]{4,20}$/'],
            'account_name' => 'nullable|string|max:60', 'app_id' => ['nullable', 'string', 'regex:/^\d{5,30}$/'],
            'app_secret' => 'nullable|string|max:200', 'private_key' => 'nullable|string|max:200',
            'free_ship_from' => 'sometimes|nullable|integer|min:0|max:1000000000', 'hold_hours' => 'sometimes|nullable|integer|min:0|max:720', 'low_stock' => 'sometimes|nullable|integer|min:0|max:100000',
            'first_discount' => 'sometimes|nullable|integer|min:0|max:1000000000', 'first_min' => 'sometimes|nullable|integer|min:0|max:1000000000',
            'thanks_discount' => 'sometimes|nullable|integer|min:0|max:1000000000', 'thanks_min' => 'sometimes|nullable|integer|min:0|max:1000000000', 'thanks_days' => 'sometimes|nullable|integer|min:1|max:365',
            'wheel_on' => 'sometimes|boolean', 'wheel_days' => 'sometimes|nullable|integer|min:1|max:365', 'wheel_budget' => 'sometimes|nullable|integer|min:0|max:1000000000',
            'wheel_prizes' => 'sometimes|nullable|list|max:8', 'wheel_prizes.*.discount' => 'required|integer|min:1000|max:1000000000|distinct', 'wheel_prizes.*.min_goods' => 'required|integer|gt:wheel_prizes.*.discount|max:1000000000', 'wheel_prizes.*.rate' => 'required|integer|min:1|max:99',
            'referral_points' => 'sometimes|nullable|integer|min:0|max:1000000', 'referral_min' => 'sometimes|nullable|integer|min:0|max:1000000000',
            'silver_from' => 'sometimes|nullable|integer|min:0|max:1000000000', 'silver_bonus' => 'sometimes|nullable|integer|min:0|max:1000',
            'gold_from' => 'sometimes|nullable|integer|min:0|max:1000000000', 'gold_bonus' => 'sometimes|nullable|integer|min:0|max:1000',
            'shipping_zones' => 'sometimes|nullable|list|max:34', 'shipping_zones.*.name' => 'required|string|max:60|distinct:ignore_case', 'shipping_zones.*.fee' => 'required|integer|min:0|max:10000000',
            'shipping_zones.*.provinces' => 'required|list', 'shipping_zones.*.provinces.*' => ['string', 'distinct:strict', Rule::in(array_column(array_merge(...array_values(config('provinces'))), 0))],
            'auto_confirm' => 'sometimes|boolean', 'telegram_token' => ['nullable', 'string', 'max:200', 'regex:/^\d+:[A-Za-z0-9_-]{20,}$/'], 'telegram_chat' => ['sometimes', 'nullable', 'string', 'regex:/^-?\d{1,20}$/'],
            'zalo_on' => 'sometimes|boolean', 'zalo_app_id' => ['sometimes', 'nullable', 'string', 'regex:/^\d{5,30}$/'], 'zalo_refresh_token' => 'nullable|string|max:2000',
            'zalo_confirmed_id' => ['sometimes', 'nullable', 'string', 'regex:/^\d{1,20}$/'], 'zalo_shipping_id' => ['sometimes', 'nullable', 'string', 'regex:/^\d{1,20}$/'],
            'web_url' => ['sometimes', 'nullable', 'string', 'max:200', 'regex:#^(https://[a-z0-9.-]+\.[a-z]{2,}|http://(localhost|127\.0\.0\.1))(:\d{1,5})?/?$#i'],
            'google_client_id' => ['sometimes', 'nullable', 'string', 'max:200', 'regex:/^[a-z0-9-]+\.apps\.googleusercontent\.com$/i']],
            ['web_url.regex' => 'Địa chỉ website chỉ gồm https và tên miền, ví dụ https://tramoctam.vn.', 'google_client_id.regex' => 'Client ID có đuôi .apps.googleusercontent.com. Chép nguyên dòng ở Google Cloud, mục Credentials.',
                'telegram_token.regex' => 'Bot token không đúng dạng. Chép nguyên dòng token @BotFather gửi, ví dụ 123456:ABC...', 'shipping_zones.*.name.distinct' => 'Có hai khu vực trùng tên. Đặt tên khác nhau.',
                'wheel_prizes.*.discount.distinct' => 'Có hai giải vòng quay giảm số tiền bằng nhau. Gộp lại thành một giải.', 'wheel_prizes.*.min_goods.gt' => 'Đơn tối thiểu của mỗi giải vòng quay phải lớn hơn số tiền giảm.',
                'shipping_zones.*.provinces.required' => 'Có khu vực chưa chọn tỉnh thành. Chọn ít nhất một tỉnh thành, hoặc xóa khu vực đó.',
                'shipping_zones.*.provinces.*.distinct' => 'Có tỉnh thành nằm ở hai khu vực. Bỏ tỉnh thành đó ở một khu vực.'], $names);
        $refresh = trim((string) ($data['zalo_refresh_token'] ?? ''));
        unset($data['zalo_refresh_token']);
        // Ô khóa để trống là giữ khóa cũ
        $data = array_filter($data, fn ($v, $k) => $v !== null || ! in_array($k, Store::SECRETS, true), ARRAY_FILTER_USE_BOTH);
        if (isset($data['logo'])) {
            try {
                $data['logo'] = MediaLink::parse($data['logo'])->url;
            } catch (ApiException $e) {
                throw ValidationException::withMessages(['logo' => $e->getMessage()]);
            }
        }
        if (isset($data['web_url'])) {
            $data['web_url'] = strtolower(rtrim($data['web_url'], '/'));       // trình duyệt gửi Origin viết thường, không có dấu / cuối
        }
        // Trang Bán lẻ, Website, Zalo Mini App mỗi nơi lưu một phần: mục không gửi thì giữ nguyên
        if (array_key_exists('account_name', $data)) {
            $data['account_name'] = strtoupper(Str::ascii((string) $data['account_name']));
        }
        if (array_key_exists('thanks_days', $data)) {
            $data['thanks_days'] ??= Store::DEFAULTS['thanks_days'];
        }
        if (array_key_exists('wheel_days', $data)) {
            $data['wheel_days'] ??= Store::DEFAULTS['wheel_days'];
        }
        foreach (['shipping_fee', 'point_spend', 'wheel_days', 'wheel_budget', 'free_ship_from', 'first_discount', 'first_min', 'thanks_discount', 'thanks_min', 'thanks_days', 'referral_points', 'referral_min', 'silver_from', 'silver_bonus', 'gold_from', 'gold_bonus', 'hold_hours', 'low_stock'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = (int) $data[$key];
            }
        }
        if (array_key_exists('wheel_prizes', $data)) {
            $data['wheel_prizes'] = array_map(fn ($p) => array_map(intval(...), ['discount' => $p['discount'], 'min_goods' => $p['min_goods'], 'rate' => $p['rate']]), $data['wheel_prizes'] ?? []);
        }
        if (array_key_exists('shipping_zones', $data)) {
            $data['shipping_zones'] = array_map(fn ($z) => ['name' => $z['name'], 'fee' => (int) $z['fee'], 'provinces' => $z['provinces']], $data['shipping_zones'] ?? []);
        }
        $data = array_map(fn ($v) => $v ?? '', $data);
        $missing = array_diff_key(array_filter(array_merge(Store::config(), $data), fn ($v) => $v === ''), ['enabled' => 0, 'logo' => 0, 'telegram_token' => 0, 'telegram_chat' => 0, 'zalo_app_id' => 0, 'zalo_confirmed_id' => 0, 'zalo_shipping_id' => 0, 'web_url' => 0, 'google_client_id' => 0, 'test_login' => 0]);
        $config = array_merge(Store::config(), $data);
        $missing = isset($data['enabled']) ? $missing : array_intersect_key($missing, $data);
        if ($config['enabled'] && $missing) {
            $zalo = array_intersect_key($missing, ['app_id' => 0, 'app_secret' => 0, 'private_key' => 0]);
            throw ApiException::invalid((isset($data['enabled']) ? 'Muốn mở cửa hàng thì điền thêm: ' : 'Cửa hàng đang mở nên không bỏ trống được: ').implode(', ', array_intersect_key($names, $missing)).'.'
                .($zalo && isset($data['enabled']) ? ' '.implode(', ', array_intersect_key($names, $zalo)).' điền ở menu Zalo Mini App.' : ''));
        }
        if ($config['first_discount'] > 0 && $config['first_min'] <= $config['first_discount']) {
            throw ValidationException::withMessages(['first_min' => 'Đơn tối thiểu phải lớn hơn số tiền giảm. Tăng đơn tối thiểu, hoặc bỏ trống số tiền giảm để tắt ưu đãi.']);
        }
        if ($config['thanks_discount'] > 0 && $config['thanks_min'] <= $config['thanks_discount']) {
            throw ValidationException::withMessages(['thanks_min' => 'Đơn tối thiểu phải lớn hơn số tiền giảm. Tăng đơn tối thiểu, hoặc bỏ trống số tiền giảm để thôi tặng quà cảm ơn.']);
        }
        if ($config['wheel_on']) {
            $prizes = $config['wheel_prizes'];
            if (count($prizes) < 2 || ($sum = array_sum(array_column($prizes, 'rate'))) !== 100) {
                throw ValidationException::withMessages(['wheel_on' => count($prizes) < 2 ? 'Vòng quay cần ít nhất 2 giải.' : "Tổng tỉ lệ trúng của các giải phải là 100%, đang là $sum%."]);
            }
            if ($config['wheel_budget'] < max(array_column($prizes, 'discount'))) {
                throw ValidationException::withMessages(['wheel_budget' => 'Mức chi mỗi tháng phải từ bằng giải lớn nhất trở lên, không thì vòng quay không mở.']);
            }
        }
        foreach (['silver' => 'Bạc', 'gold' => 'Vàng'] as $key => $name) {
            if (($config["{$key}_from"] > 0) !== ($config["{$key}_bonus"] > 0)) {
                throw ValidationException::withMessages([$config["{$key}_from"] > 0 ? "{$key}_bonus" : "{$key}_from" => "Hạng $name cần cả mức tiền và phần trăm điểm cộng thêm. Bỏ trống cả hai để tắt hạng này."]);
            }
        }
        if ($config['silver_from'] > 0 && $config['gold_from'] > 0 && ($config['gold_from'] <= $config['silver_from'] || $config['gold_bonus'] <= $config['silver_bonus'])) {
            throw ValidationException::withMessages(['gold_from' => 'Hạng Vàng phải có mức tiền và phần trăm điểm cao hơn hạng Bạc.']);
        }
        if ($config['zalo_on']) {
            $need = match (true) {
                $config['zalo_app_id'] === '' => ['zalo_app_id', 'Điền ID ứng dụng Zalo rồi mới bật nhắn tin cho khách.'],
                $refresh === '' && ! ZaloMessage::connected() => ['zalo_refresh_token', 'Dán refresh token của Zalo OA rồi mới bật nhắn tin cho khách.'],
                $config['zalo_confirmed_id'] === '' && $config['zalo_shipping_id'] === '' => ['zalo_confirmed_id', 'Điền ít nhất một mã mẫu tin đã được Zalo duyệt.'],
                default => null,
            };
            if ($need) {
                throw ValidationException::withMessages([$need[0] => $need[1]]);
            }
        }
        if ($config['auto_confirm']) {
            if ($config['account_no'] === '') {
                throw ValidationException::withMessages(['account_no' => 'Điền tài khoản nhận tiền rồi mới bật tự xác nhận chuyển khoản.']);
            }
            if (Payment::config()['webhook_key'] === '') {
                Payment::save(['webhook_key' => bin2hex(random_bytes(24))]);
            }
        }
        Store::save($data);
        if ($refresh !== '') {
            ZaloMessage::connect($refresh);
        }

        return $this->settings();
    }
}
