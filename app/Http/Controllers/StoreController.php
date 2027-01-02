<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\Product;
use App\Models\StoreArticle;
use App\Models\StoreCoupon;
use App\Models\StoreOrder;
use App\Models\StoreReview;
use App\Models\StoreVariant;
use App\Services\IpGuard;
use App\Services\MediaLink;
use App\Services\Store;
use App\Services\StoreProductWeb;
use App\Services\StoreSlug;
use App\Services\StoreCare;
use App\Services\StoreLoyalty;
use App\Services\StoreErasure;
use App\Services\StoreWeb;
use App\Services\StoreSite;
use App\Services\StoreWheel;
use App\Services\Telegram;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

use function Illuminate\Support\defer;

/** Cửa hàng bán lẻ, dùng chung cho Zalo Mini App (docs/ZALO_MINI_APP.md) và website (docs/WEBSITE.md). */
class StoreController
{
    private const PER_PAGE = 20;

    /** Số đơn chờ xác nhận mỗi người mua, để không ai đặt ảo làm hết tồn kho. */
    private const MAX_WAITING = 5;

    /** Số lần đặt đơn không tài khoản mỗi giờ từ một địa chỉ IP: đổi số điện thoại là qua được MAX_WAITING nên phải đếm thêm theo IP. */
    private const GUEST_PER_HOUR = 20;

    /** Lý do khách chọn khi tự hủy đơn. Không cho gõ tự do vì lý do được ghi vào lịch sử đơn và tin Telegram. */
    private const CANCEL_REASONS = ['change_items' => 'Muốn đổi combo hoặc số lượng', 'change_address' => 'Muốn đổi địa chỉ nhận',
        'mistake' => 'Đặt nhầm', 'not_needed' => 'Không còn nhu cầu'];

    /** Số banner chạy ở trang chủ. */
    public const MAX_BANNERS = 10;

    /** Còn từ số này trở xuống thì mới báo khách "Chỉ còn", cửa hàng đặt mức sắp hết thấp hơn thì theo cửa hàng. */
    private const FEW = 10;

    /** Kệ Bán chạy: số món nhiều nhất, và số ngày gần đây được tính. */
    private const BEST_SELLERS = 10;

    public const BEST_SELLER_DAYS = 90;

    /** Giá đang bán: giá khuyến mãi nếu còn hạn. */
    private const PRICE = 'case when store_products.sale_price is not null and (store_products.sale_until is null or store_products.sale_until > ?) then store_products.sale_price else store_products.price end';

    private const BANNER_WIDTH = 1200;

    public const LOGO_WIDTH = 400;

    /** Giữ lại trong một lượt gọi, để danh sách sản phẩm không đọc bộ nhớ đệm từng món một. */
    private ?array $soldAll = null;

    public function show(): JsonResponse
    {
        $config = Store::open();

        return response()->json(['logo' => MediaLink::imageUrl($config['logo'], self::LOGO_WIDTH)] + array_intersect_key($config, array_flip(['name', 'phone', 'shipping_fee', 'free_ship_from', 'shipping_zones']))
            + ['first_order' => Store::firstOrder(), 'referral' => StoreLoyalty::referral(), 'wheel' => StoreWheel::show(), 'offers' => true, 'point_spend' => $config['point_spend'], 'web' => StoreSite::show($config)]);
    }

    /** Banner đang bật. Trỏ tới sản phẩm đã thôi bán lẻ hoặc danh mục đã xóa thì vẫn hiện ảnh nhưng không mở gì. */
    public function banners(): JsonResponse
    {
        Store::open();
        $banners = DB::table('store_banners')->where('active', true)->orderBy('position')->orderBy('id')->limit(self::MAX_BANNERS)->get();
        $selling = Product::query()->retail()->whereIn('products.id', $banners->where('link_type', 'product')->pluck('link_value'))->pluck('products.id')->all();
        $categories = DB::table('store_categories')->pluck('name', 'id');

        $link = function (object $b) use ($selling, $categories): array {
            $value = match ($b->link_type) {
                'product' => in_array($b->link_value, $selling, true) ? $b->link_value : null,
                'line' => $categories[$b->link_value] ?? null,
                default => '',
            };

            return $value === null ? ['type' => 'none', 'value' => ''] : ['type' => $b->link_type, 'value' => $value];
        };

        return response()->json(['items' => $banners->map(fn ($b) => ['id' => $b->id, 'image' => MediaLink::imageUrl($b->image, self::BANNER_WIDTH), 'alt' => $b->alt, 'link' => $link($b)])]);
    }

    /** Menu chọn loại hàng. Danh mục chưa có sản phẩm nào khách thấy thì không gửi, để khách không mở ra trang trống. */
    public function categories(): JsonResponse
    {
        Store::open();

        return response()->json(['items' => DB::table('store_categories')->whereIn('id', Product::query()->retail()->select('store_products.category_id'))
            ->orderBy('position')->orderBy('id')->get()
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'slug' => StoreSlug::of(StoreSlug::CATEGORY, $c->id),
                'web' => ['title' => $c->web_title, 'description' => $c->web_description, 'blocks' => StoreArticle::blocks((string) $c->web_intro)]])]);
    }

    public function products(): JsonResponse
    {
        Store::open();
        $page = $this->onSale()->orderBy('products.id')->paginate(self::PER_PAGE);

        return response()->json(['page' => $page->currentPage(), 'total_pages' => $page->lastPage(),
            'items' => collect($page->items())->map($this->card(...))->all()]);
    }

    /** Món bán nhiều nhất gần đây, còn hàng. Chỉ tính đơn cửa hàng đã xác nhận để đơn đặt ảo không đẩy món lên. */
    public function bestSellers(): JsonResponse
    {
        Store::open();
        $sold = $this->sold(self::BEST_SELLER_DAYS);
        $ids = array_map(strval(...), array_keys($sold));
        $selling = Product::query()->retail()->whereIn('products.id', $ids)->where('store_products.stock', '>', 0)->pluck('products.id')->all();
        $top = array_slice(array_values(array_intersect($ids, $selling)), 0, self::BEST_SELLERS);
        $products = $this->onSale()->whereIn('products.id', $top)->get()->keyBy('id');

        return response()->json(['items' => collect($top)->map(fn ($id) => $products[$id] ?? null)->filter()->map($this->card(...))->values()]);
    }

    /** Số lượng đã bán của từng món, nhiều nhất trước, chỉ tính đơn cửa hàng đã xác nhận. days trống là từ trước tới nay. */
    private function sold(?int $days = null): array
    {
        return Cache::remember('store-sold-'.($days ?? 'all'), 600, function () use ($days) {
            $sold = [];
            $orders = StoreOrder::query()->whereIn('status', ['confirmed', 'shipping', 'done'])->where('payment', '<>', 'refunded')
                ->when($days, fn ($query) => $query->where('created_at', '>', now()->subDays($days)))->select(['id', 'items']);
            foreach ($orders->lazyById(500) as $order) {
                foreach ($order->items as $i) {
                    $sold[$i['product_id']] = ($sold[$i['product_id']] ?? 0) + $i['quantity'];
                }
            }
            arsort($sold);

            return $sold;
        });
    }

    public function product(string $id): JsonResponse
    {
        Store::open();
        $p = $this->onSale()->find($id) ?? throw ApiException::notFound('Sản phẩm này không còn bán. Bạn xem sản phẩm khác nhé.');

        return response()->json($this->card($p) + ['description' => Product::firstVariant($p->currentContents()->first()->description),
            'images' => $this->photos($p), 'plants' => StoreArticle::query()->ofProduct($p->id)->where('active', true)->get()->map->plantCard()->all(),
            'web' => StoreProductWeb::toApi($p->id)]
            + array_map(strval(...), $p->only(['ingredients', 'pack_spec', 'weight', 'brand', 'origin', 'shelf_life', 'maker_name', 'maker_address'])));
    }

    /** Đánh giá của một sản phẩm, mới nhất trước. stars: các mức sao cần lọc, cách nhau dấu phẩy. */
    public function reviews(Request $request, string $id): JsonResponse
    {
        Store::open();
        if (! Product::query()->retail()->where('products.id', $id)->exists()) {
            throw ApiException::notFound('Sản phẩm này không còn bán. Bạn xem sản phẩm khác nhé.');
        }
        $stars = $request->query('stars');
        $stars = array_intersect(explode(',', is_string($stars) ? $stars : ''), ['1', '2', '3', '4', '5']);     // bỏ giá trị lạ
        $page = StoreReview::query()->visible()->where('product_id', $id)->when($stars, fn ($query) => $query->whereIn('stars', $stars))->orderByDesc('id')->paginate(self::PER_PAGE);

        return response()->json(['page' => $page->currentPage(), 'total_pages' => $page->lastPage(), 'items' => collect($page->items())->map->toApi()->all(),
            'summary' => StoreReview::summary($id)]);
    }

    /** Bài ở trang Tin tức, mới đăng nhất trước. topics: các mục đang có bài, để Mini App vẽ thanh chọn. */
    public function articles(Request $request): JsonResponse
    {
        Store::open();
        $topic = $request->query('topic');
        $page = StoreArticle::query()->visible()->when(is_string($topic) && isset(StoreArticle::TOPICS[$topic]), fn ($query) => $query->where('topic', $topic))->paginate(self::PER_PAGE);
        $used = StoreArticle::query()->where('active', true)->distinct()->pluck('topic')->all();
        $topics = array_intersect_key(StoreArticle::TOPICS, array_flip($used));

        return response()->json(['page' => $page->currentPage(), 'total_pages' => $page->lastPage(), 'items' => collect($page->items())->map->card()->all(),
            'topics' => array_map(fn ($id, $name) => ['id' => $id, 'name' => $name], array_keys($topics), $topics)]);
    }

    public function article(int $id): JsonResponse
    {
        Store::open();
        $a = StoreArticle::query()->visible()->find($id) ?? throw ApiException::notFound('Bài viết này không còn nữa. Bạn xem bài khác nhé.');

        return response()->json($a->card() + ['blocks' => StoreArticle::blocks($a->body), 'source' => $a->source]);
    }

    /** Món người mua đã nhận và còn bán, kèm đánh giá đã viết. Món chưa đánh giá đứng trước. */
    public function myReviews(Request $request): JsonResponse
    {
        $buyer = Store::buyer($request->bearerToken());
        $received = StoreReview::received($buyer);
        $ids = array_map(strval(...), array_keys($received));
        $products = $this->onSale()->whereIn('products.id', $ids)->get()->keyBy('id');
        $written = StoreReview::query()->where('buyer', $buyer)->whereIn('product_id', $ids)->get()->keyBy('product_id');

        return response()->json(['items' => collect($ids)->filter(fn ($id) => isset($products[$id]))->map(fn ($id) => ['product_id' => $id, 'name' => $this->name($products[$id]),
            'image' => $this->photos($products[$id])[0] ?? '', 'variant' => $written[$id]->variant ?? $this->variantName($received[$id]['item']),
            'review' => isset($written[$id]) ? $this->myReview($written[$id]) : null])->sortBy(fn ($i) => $i['review'] ? 1 : 0)->values()]);
    }

    /** Chấm sao và bình luận, gửi lại thì sửa đánh giá cũ. Chỉ khách có đơn đã giao chứa món này. */
    public function saveReview(Request $request): JsonResponse
    {
        Store::open();
        $buyer = Store::buyer($request->bearerToken());
        $data = $request->validate(['product_id' => 'required|string|max:100', 'stars' => 'required|integer|between:1,5', 'comment' => 'nullable|string|max:500', 'hide_name' => 'nullable|boolean'],
            ['stars' => 'Chọn từ 1 đến 5 sao rồi gửi lại.', 'comment.max' => 'Bình luận dài quá 500 ký tự. Rút gọn rồi gửi lại.']);
        $bought = StoreReview::received($buyer)[$data['product_id']] ?? null;
        if (! $bought) {
            throw new ApiException(403, 'REVIEW_NOT_ALLOWED', 'Bạn đánh giá được sau khi đã nhận món này. Đã nhận hàng rồi thì nhắn cửa hàng cập nhật đơn giúp bạn.');
        }
        if (! Product::query()->retail()->where('products.id', $data['product_id'])->exists()) {
            throw ApiException::notFound('Sản phẩm này không còn bán nên không đánh giá được nữa.');
        }
        // Bấm hai lần gần như cùng lúc vẫn chỉ có một đánh giá, nhờ cặp product_id, buyer là duy nhất
        StoreReview::query()->upsert([['product_id' => $data['product_id'], 'buyer' => $buyer, 'order_id' => $bought['order_id'], 'variant' => $this->variantName($bought['item']),
            'stars' => (int) $data['stars'], 'comment' => trim((string) ($data['comment'] ?? '')), 'name' => ($data['hide_name'] ?? false) ? '' : StoreReview::mask($bought['name'])]],
            ['product_id', 'buyer'], ['stars', 'comment', 'name']);

        return response()->json($this->myReview(StoreReview::query()->where(['product_id' => $data['product_id'], 'buyer' => $buyer])->firstOrFail()));
    }

    private function myReview(StoreReview $review): array
    {
        return $review->toApi() + ['hide_name' => $review->name === '', 'hidden' => $review->hidden_at !== null, 'hidden_reason' => $review->hidden_reason];
    }

    /** Tên loại khách đã mua. Loại đã xóa hoặc sản phẩm không chia loại thì trống. */
    private function variantName(array $item): string
    {
        return isset($item['variant_id']) ? (string) StoreVariant::query()->whereKey($item['variant_id'])->value('name') : '';
    }

    public function login(Request $request): JsonResponse
    {
        return response()->json(['token' => Store::login($request->validate(['access_token' => 'required|string|max:2000'])['access_token'])]);
    }

    public function orders(Request $request): JsonResponse
    {
        $orders = StoreOrder::query()->where('buyer', Store::buyer($request->bearerToken()));
        $status = $request->query('status');
        $status = array_intersect(explode(',', is_string($status) ? $status : ''), array_keys(StoreOrder::STATUSES));     // bỏ giá trị lạ
        $page = $orders->clone()->when($status, fn ($query) => $query->whereIn('status', $status))->orderByDesc('id')->paginate(self::PER_PAGE);

        return response()->json(['page' => $page->currentPage(), 'total_pages' => $page->lastPage(), 'items' => collect($page->items())->map($this->order(...))->all(),
            'counts' => StoreOrder::counts($orders)]);
    }

    public function showOrder(Request $request, string $code): JsonResponse
    {
        $order = StoreOrder::query()->where('buyer', Store::buyer($request->bearerToken()))->firstWhere('code', $code)
            ?? throw ApiException::notFound('Không tìm thấy đơn này trong tài khoản của bạn.');

        return response()->json($this->order($order) + ['thanks' => $this->thanks($order), 'spin' => in_array($order->code, StoreWheel::codes($order->buyer), true)]);
    }

    /** Các đơn còn lượt quay của khách. */
    public function wheel(Request $request): JsonResponse
    {
        Store::open();

        return response()->json(['orders' => StoreWheel::codes(Store::buyer($request->bearerToken()))]);
    }

    /** Quay trúng mã giảm giá cho một đơn đã giao. */
    public function spin(Request $request, string $code): JsonResponse
    {
        Store::open();

        return response()->json(StoreWheel::spin(Store::buyer($request->bearerToken()), $code)->toApi());
    }

    /** Quà cảm ơn hoặc mã vòng quay khách được tặng từ đơn này, null là không có hoặc đã dùng. */
    private function thanks(StoreOrder $order): ?array
    {
        $coupon = StoreCoupon::query()->running()->where(['order_id' => $order->id, 'buyer' => $order->buyer])->first();

        return $coupon && $coupon->problem($order->buyer) === '' ? $coupon->toApi() : null;
    }

    /** Khách tự hủy khi đơn còn chờ xác nhận. Cửa hàng tạm nghỉ vẫn hủy được. Gửi lại khi đơn đã hủy thì nhận lại đơn đó. */
    public function cancelOrder(Request $request, string $code): JsonResponse
    {
        $buyer = Store::buyer($request->bearerToken());

        return $this->cancel($request, fn () => StoreOrder::query()->where('buyer', $buyer)->lockForUpdate()->firstWhere('code', $code)
            ?? throw ApiException::notFound('Không tìm thấy đơn này trong tài khoản của bạn.'));
    }

    /** Khách mua web không tài khoản xem đơn bằng mã đơn và số điện thoại. Gửi bằng POST để số điện thoại không nằm trên địa chỉ. */
    public function lookup(Request $request): JsonResponse
    {
        $order = StoreWeb::find(...$this->lookupKeys($request));

        return response()->json($this->order($order) + ['thanks' => $this->thanks($order), 'spin' => false]);
    }

    public function cancelWeb(Request $request): JsonResponse
    {
        ['code' => $code, 'phone' => $phone] = $this->lookupKeys($request);

        return $this->cancel($request, fn () => StoreWeb::find($code, $phone, true));
    }

    private function lookupKeys(Request $request): array
    {
        return $request->validate(['code' => 'required|string|max:20', 'phone' => 'required|string|max:20'], [], ['code' => 'mã đơn', 'phone' => 'số điện thoại']);
    }

    /** find: tìm và khóa dòng đơn, chạy trong transaction. */
    private function cancel(Request $request, callable $find): JsonResponse
    {
        ['reason' => $reason] = $request->validate(['reason' => ['required', 'string', Rule::in(array_keys(self::CANCEL_REASONS))]], ['reason' => 'Bạn chọn một lý do hủy đơn trong danh sách nhé.']);
        [$order, $fresh] = DB::transaction(function () use ($find, $reason) {
            // Khóa dòng: nhân viên bấm xác nhận hoặc tiền về cùng lúc thì bên sau thấy trạng thái mới
            $order = $find();
            if ($order->status === 'canceled') {
                return [$order, false];
            }
            if ($order->status !== 'new') {
                throw new ApiException(409, 'ORDER_LOCKED', 'Cửa hàng đã xác nhận đơn này nên bạn không tự hủy được nữa. Nhắn tin hoặc gọi cửa hàng để được hỗ trợ.');
            }
            $order->cancel('Khách', self::CANCEL_REASONS[$reason]);
            $order->save();

            return [$order, true];
        }, 3);
        if ($fresh) {
            defer(function () use ($order) {
                if ($order->payment === 'unpaid' && $order->zalo_order_id !== '') {
                    Store::tellZalo($order, -1);
                }
                Telegram::send("Khách đã hủy đơn {$order->code}. Lý do: {$order->cancel_reason}.".match (true) {
                    $order->payment === 'paid' => ' Đơn đã thu tiền, cần chuyển trả khách '.number_format($order->total, 0, ',', '.').'đ rồi bấm Đã hoàn tiền: '.Telegram::adminPage('store/don-hang', 'Bán lẻ, tab Đơn hàng'),
                    $order->method === 'bank' => ' Đơn chuyển khoản chưa ghi nhận tiền, kiểm tra app ngân hàng xem khách đã chuyển chưa.',
                    default => '',
                });
            })->always();
        }

        return response()->json($this->order($order));
    }

    /** Mã giảm giá khách chọn được. Chưa đăng nhập thì chỉ có mã công khai; phiên hết hạn thì báo lỗi để Mini App đăng nhập lại. */
    public function coupons(Request $request): JsonResponse
    {
        Store::open();

        return response()->json(['items' => StoreCoupon::forBuyer($this->maybeBuyer($request))->map->toApi()]);
    }

    /** Khách gõ mã. Đơn tối thiểu do Mini App và lúc đặt hàng kiểm tra. */
    public function coupon(Request $request, string $code): JsonResponse
    {
        Store::open();
        $coupon = StoreCoupon::query()->where('code', StoreCoupon::clean($code))->first();
        $problem = $coupon ? $coupon->problem($this->maybeBuyer($request)) : 'Không có mã này. Kiểm tra lại mã hoặc chọn mã khác.';

        return $problem === '' ? response()->json($coupon->toApi()) : throw new ApiException(404, 'COUPON_UNAVAILABLE', $problem);
    }

    private function maybeBuyer(Request $request): string
    {
        return $request->bearerToken() ? Store::buyer($request->bearerToken()) : '';
    }

    /** Mã giới thiệu của người mua, số bạn đã mua và điểm đã được cộng. */
    public function referral(Request $request): JsonResponse
    {
        return response()->json(StoreLoyalty::referralOf(Store::buyer($request->bearerToken())));
    }

    /** Khách có đang đồng ý nhận tin ưu đãi không, null là chưa có đơn nào. Cửa hàng tạm nghỉ vẫn xem và tắt được. */
    public function offers(Request $request): JsonResponse
    {
        return response()->json(['agreed' => StoreCare::agreed(Store::buyer($request->bearerToken()))]);
    }

    public function chooseOffers(Request $request): JsonResponse
    {
        $buyer = Store::buyer($request->bearerToken());
        StoreCare::choose($buyer, (bool) $request->validate(['agreed' => 'required|boolean'], [], ['agreed' => 'lựa chọn'])['agreed']);

        return $this->offers($request);
    }

    /** Điểm của người mua và những thứ đổi được. */
    public function points(Request $request): JsonResponse
    {
        $buyer = Store::buyer($request->bearerToken());

        return response()->json(['points' => StoreOrder::balance($buyer), 'point_spend' => Store::config()['point_spend'],
            'first_order' => Store::firstOrder() && StoreOrder::isFirst($buyer), 'tier' => StoreLoyalty::tier($buyer),
            'rewards' => DB::table('store_rewards')->orderBy('points')->get()->map(fn ($r) => ['id' => $r->id, 'name' => $r->name,
                'points' => $r->points, 'discount' => $r->discount, 'in_stock' => $r->stock !== 0])]);
    }

    /** Giá và phí giao do máy chủ tính. Gửi lại cùng ref thì nhận lại đơn cũ. */
    public function store(Request $request): JsonResponse
    {
        return $this->place($request, Store::buyer($request->bearerToken()), StoreWeb::isToken($request->bearerToken()) ? 'web' : 'zalo');
    }

    /** Đặt hàng trên website: có phiên web thì đơn vào tài khoản, không có thì là khách mua không tài khoản. */
    public function storeWeb(Request $request): JsonResponse
    {
        return $this->place($request, $request->bearerToken() ? StoreWeb::account($request->bearerToken())->buyer : null, 'web');
    }

    /** buyer trống: khách mua không tài khoản, mã khách tính từ số điện thoại. */
    private function place(Request $request, ?string $buyer, string $source): JsonResponse
    {
        Store::open();
        $data = $request->validate([
            'ref' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{8,64}$/'],
            'method' => 'required|in:cod,bank',
            'items' => 'required|list|max:50',
            'items.*.product_id' => 'required|string|max:100',
            'items.*.variant_id' => 'nullable|integer',
            'items.*.quantity' => 'required|integer|min:1|max:99',
            'receiver.name' => 'required|string|max:100',
            'receiver.phone' => ['required', 'string', 'regex:/^0\d{9}$/'],
            'receiver.address' => 'required|string|max:300',
            'note' => 'nullable|string|max:300',
            'reward_id' => 'nullable|integer',
            'coupon' => 'nullable|string|max:40|prohibits:reward_id',
            'coupon_discount' => 'nullable|integer|min:0',
            'referral' => 'nullable|string|max:20',
            'offers' => 'nullable|boolean',
            'first_discount' => 'nullable|integer|min:0',
            'province' => 'nullable|string|max:10',
            'zone' => ['nullable', 'string', Rule::in(array_column(Store::config()['shipping_zones'], 'name'))],
        ], ['coupon.prohibits' => 'Mỗi đơn chỉ dùng một mã giảm giá hoặc một quà đổi điểm. Bỏ bớt một thứ rồi đặt lại.', 'zone' => 'Cửa hàng vừa đổi khu vực giao hàng. Đóng ứng dụng, mở lại rồi chọn khu vực mới.', 'receiver.phone.regex' => 'Số điện thoại cần đủ 10 chữ số, bắt đầu bằng 0.'],
            ['receiver.name' => 'tên người nhận', 'receiver.phone' => 'số điện thoại', 'receiver.address' => 'địa chỉ', 'note' => 'ghi chú']);
        if ($guest = $buyer === null) {
            $buyer = StoreWeb::guest($data['receiver']['phone']);
            if (isset($data['reward_id'])) {
                throw new ApiException(401, 'TOKEN_INVALID', 'Đăng nhập rồi mới đổi điểm được.');      // ai cũng gõ được số điện thoại này
            }
        }
        $data['source'] = $source;
        $old = fn () => StoreOrder::query()->where(['buyer' => $buyer, 'ref' => $data['ref']])->first();
        $create = fn () => DB::transaction(fn () => $this->create($buyer, $data), 3);
        if (! $order = $old()) {
            self::checkProvince($data);
            if ($guest && ! RateLimiter::attempt('store-guest:'.IpGuard::key((string) $request->ip()), self::GUEST_PER_HOUR, fn () => true, 3600)) {
                throw new ApiException(429, 'RATE_LIMITED', 'Mạng này vừa đặt nhiều đơn không tài khoản. Đăng nhập rồi đặt tiếp, hoặc gọi cửa hàng.');
            }
            // Từng đơn một cho mỗi khách, không thì nhiều đơn gửi cùng lúc đều thấy chưa đủ số đơn chờ tối đa
            $order = StoreOrder::inTurn($buyer, function () use ($old, $create) {
                try {
                    return $old() ?? $create();         // khách bấm hai lần gần như cùng lúc
                } catch (UniqueConstraintViolationException) {
                    return $old() ?? $create();         // hai đơn trùng mã
                }
            });
        }

        if ($order->wasRecentlyCreated) {
            defer(fn () => Telegram::send($this->announcement($order)))->always();
        }
        defer(Store::expireOrders(...))->always();
        defer(StoreErasure::runDue(...))->always();

        return response()->json($this->order($order) + ($guest ? ['claim' => StoreWeb::claimKey($order)] : []));
    }

    /**
     * Cửa hàng tính phí theo tỉnh thành thì đơn phải có tỉnh thành, và đúng tỉnh thành ở cuối địa chỉ (Mini App tự ghép).
     * Không thì sửa lượt gửi là tự chọn được khu vực rẻ nhất.
     */
    private static function checkProvince(array $data): void
    {
        $config = Store::config();
        if (! $config['shipping_zones'] || Store::zoneOf($config, '') === null) {
            return;     // một mức phí chung, hoặc khu vực chưa xếp tỉnh thành nên khách tự chọn
        }
        $name = array_column(array_merge(...array_values(config('provinces'))), 1, 0)[$data['province'] ?? ''] ?? null;
        if ($name === null) {
            throw ValidationException::withMessages(['province' => 'Chưa có tỉnh thành nhận hàng nên chưa tính được phí giao. Đóng ứng dụng, mở lại rồi chọn tỉnh thành.']);
        }
        if (! str_ends_with(mb_strtolower(trim($data['receiver']['address'])), mb_strtolower($name))) {
            throw ValidationException::withMessages(['receiver.address' => "Địa chỉ không khớp tỉnh thành đã chọn ($name). Chọn lại tỉnh thành, xã phường rồi đặt lại."]);
        }
    }

    /** Tin báo đơn mới. Không gửi tên, số điện thoại, địa chỉ khách qua Telegram. */
    private function announcement(StoreOrder $order): string
    {
        $low = Store::config()['low_stock'];
        $products = DB::table('store_products')->whereIn('product_id', array_column($order->items, 'product_id'))->pluck('stock', 'product_id');
        $variants = DB::table('store_variants')->whereIn('id', array_column($order->items, 'variant_id'))->pluck('stock', 'id');
        $lines = ["Đơn mới {$order->code}".($order->source === 'web' ? ' từ Web' : '').': '.number_format($order->total, 0, ',', '.').'đ, '.($order->method === 'bank' ? 'chuyển khoản' : 'trả khi nhận hàng')];
        foreach ($order->items as $i) {
            $left = isset($i['variant_id']) ? $variants[$i['variant_id']] ?? null : $products[$i['product_id']] ?? null;
            $lines[] = "- {$i['name']} x {$i['quantity']}".($left !== null && $left <= $low ? " (kho còn $left)" : '');
        }

        return implode("\n", [...$lines, 'Xử lý: '.Telegram::adminPage('store/don-hang', 'Bán lẻ, tab Đơn hàng')]);
    }

    private function create(string $buyer, array $data): StoreOrder
    {
        // Phải là câu đầu tiên của transaction: MySQL chụp dữ liệu ở câu đọc đầu, chụp trước khi chờ khóa thì đơn sau không đếm thấy lượt đơn trước vừa dùng
        if (isset($data['coupon'])) {
            StoreCoupon::hold($data['coupon']);
        }
        if (StoreOrder::query()->where(['buyer' => $buyer, 'status' => 'new'])->count() >= self::MAX_WAITING) {
            throw new ApiException(409, 'TOO_MANY_ORDERS', 'Bạn đang có '.self::MAX_WAITING.' đơn chờ xác nhận. Chờ cửa hàng gọi xác nhận rồi đặt thêm nhé.');
        }
        $products = $this->onSale()->whereIn('products.id', array_column($data['items'], 'product_id'))->get()->keyBy('id');
        $items = [];
        foreach ($data['items'] as $i) {
            $p = $products[$i['product_id']] ?? null;
            $variants = $p ? $this->variants($p) : [];
            // Mini App bản cũ không gửi variant_id: bán đúng loại có giá đang hiện
            $v = isset($i['variant_id']) ? array_column($variants, null, 'id')[$i['variant_id']] ?? null : self::cheapest($variants);
            if (! $p || (isset($i['variant_id']) && ! $v)) {
                throw new ApiException(409, 'OUT_OF_STOCK', $p ? 'Loại bạn chọn của '.$this->name($p).' không còn bán. Bỏ khỏi giỏ rồi chọn loại khác.'
                    : 'Một sản phẩm trong giỏ không còn bán. Bỏ khỏi giỏ rồi đặt lại.', ['product_id' => $i['product_id']]);
            }
            $key = sprintf('%s|%020d', $p->id, $v['id'] ?? 0);
            $items[$key] ??= ['product_id' => $p->id] + ($v ? ['variant_id' => $v['id']] : []) + ['name' => $this->name($p).($v ? " ({$v['name']})" : ''),
                'image' => $this->photos($p)[0] ?? '', 'price' => $v['price'] ?? (int) $p->store_price, 'quantity' => 0];
            $items[$key]['quantity'] += (int) $i['quantity'];
        }
        ksort($items, SORT_STRING);     // cùng thứ tự để hai đơn không khóa chéo nhau
        $items = array_values($items);
        foreach ($items as $i) {
            if (! StoreVariant::take($i['product_id'], $i['variant_id'] ?? null, $i['quantity'])) {
                throw new ApiException(409, 'OUT_OF_STOCK', "{$i['name']} không còn đủ số lượng bạn chọn. Giảm số lượng hoặc bỏ khỏi giỏ.", ['product_id' => $i['product_id']]);
            }
        }
        $config = Store::config();
        $spend = $config['point_spend'];
        $goods = array_sum(array_map(fn ($i) => $i['price'] * $i['quantity'], $items));
        $coupon = isset($data['coupon']) ? StoreCoupon::redeem($data['coupon'], $buyer, $goods, (int) ($data['coupon_discount'] ?? 0)) : null;
        $reward = match (true) {
            $coupon !== null => (object) ['id' => 0, 'name' => "Mã {$coupon->code}", 'points' => 0, 'discount' => $coupon->discount],
            isset($data['reward_id']) => $this->redeem($buyer, (int) $data['reward_id'], $goods),
            default => $this->firstOrder($buyer, $goods),
        };
        if (($data['first_discount'] ?? 0) > ($first = $coupon || isset($data['reward_id']) ? 0 : $reward->discount ?? 0)) {
            throw new ApiException(409, 'FIRST_ORDER_CHANGED', $first ? 'Mức giảm cho đơn đầu tiên vừa thay đổi. Xem lại tổng tiền rồi bấm Đặt hàng lần nữa.'
                : 'Đơn này không dùng được ưu đãi đơn đầu tiên, vì tài khoản này đã từng đặt hàng hoặc ưu đãi vừa thay đổi. Xem lại tổng tiền rồi bấm Đặt hàng lần nữa.', ['first_discount' => $first]);
        }
        $referrer = StoreWeb::isGuest($buyer) ? null : StoreLoyalty::referrerFor($buyer, (string) ($data['referral'] ?? ''), $data['receiver']['phone'], $goods);
        $goods -= $reward->discount ?? 0;
        // Khu vực chưa xếp tỉnh thành thì theo khu vực khách tự chọn, xem checkProvince
        $zone = (isset($data['province']) ? Store::zoneOf($config, $data['province']) : null) ?? (string) ($data['zone'] ?? '');
        $fee = Store::shippingFee($config, $goods, $zone);

        $order = StoreOrder::query()->create(['buyer' => $buyer, 'source' => $data['source'], 'zone' => $zone, 'ref' => $data['ref'], 'method' => $data['method'], 'items' => $items, 'shipping_fee' => $fee,
            'total' => $fee + $goods, 'points' => $spend ? intdiv(intdiv($goods, $spend) * (100 + StoreLoyalty::bonus($buyer)), 100) : 0,
            'coupon_id' => $coupon?->id, 'referrer' => $referrer, 'referral_points' => $referrer === null ? 0 : $config['referral_points'], 'points_used' => $reward->points ?? 0,
            'reward' => $reward ? ['id' => $reward->id, 'name' => $reward->name, 'discount' => $reward->discount] + ($coupon ? ['coupon' => $coupon->code] : []) : null,
            'note' => (string) ($data['note'] ?? '')] + $data['receiver']);
        $order->log('Khách', 'Đặt đơn'.($referrer === null ? '' : ', được bạn bè giới thiệu. Mỗi bên thêm '.$config['referral_points'].' điểm khi đơn đã giao và đã thu tiền'));
        if ($data['offers'] ?? false) {
            StoreCare::choose($buyer, true);        // không tích thì giữ lựa chọn cũ, muốn tắt thì khách tắt ở mục Tài khoản
        }

        return $order;
    }

    /** Ưu đãi đơn đầu tiên, ghi vào đơn như một voucher 0 điểm. id 0 không trùng quà nào. */
    private function firstOrder(string $buyer, int $goods): ?object
    {
        $offer = Store::firstOrder();

        // Khách không tài khoản đổi số điện thoại là thành khách mới, nên phải đăng nhập mới có ưu đãi này
        return $offer && ! StoreWeb::isGuest($buyer) && $goods >= $offer['min_goods'] && $goods > $offer['discount'] && StoreOrder::isFirst($buyer, true)
            ? (object) ['id' => 0, 'name' => 'Ưu đãi đơn đầu tiên', 'points' => 0, 'discount' => $offer['discount']] : null;
    }

    /** Đổi điểm lấy một quà hoặc voucher cho đơn đang đặt. */
    private function redeem(string $buyer, int $id, int $goods): object
    {
        $reward = DB::table('store_rewards')->lockForUpdate()->find($id);
        $problem = match (true) {
            ! $reward || $reward->stock === 0 => 'Quà hoặc voucher này đã hết. Bạn chọn món khác nhé.',
            $reward->points > StoreOrder::balance($buyer, true) => 'Bạn chưa đủ điểm để đổi món này. Chọn món ít điểm hơn hoặc đặt hàng không đổi điểm.',
            $reward->discount >= $goods => 'Tiền hàng phải lớn hơn số tiền voucher giảm. Mua thêm hoặc bỏ voucher.',
            default => null,
        };
        if ($problem) {
            throw new ApiException(409, 'REWARD_UNAVAILABLE', $problem);
        }
        DB::table('store_rewards')->where('id', $id)->decrement('stock');       // trống trừ đi vẫn là trống

        return $reward;
    }

    private function onSale(): Builder
    {
        return Product::query()->retail()->leftJoin('store_categories', 'store_categories.id', '=', 'store_products.category_id')
            ->select('products.*', 'store_products.price as full_price', 'store_products.stock as store_stock', 'store_products.sale_until', 'store_products.variant_name', 'store_categories.name as store_category')
            ->selectRaw(self::PRICE.' as store_price', [now()])
            ->selectSub(StoreReview::query()->visible()->whereColumn('product_id', 'products.id')->selectRaw('count(*)'), 'review_total')
            ->selectSub(StoreReview::query()->visible()->whereColumn('product_id', 'products.id')->selectRaw('avg(stars)'), 'review_average')
            ->withCurrentContents()->with(['variants', 'media' => fn ($m) => $m->where('vip', false)->whereIn('kind', ['cover', 'image'])]);
    }

    private function card(Product $p): array
    {
        $variants = $this->variants($p);
        $shown = self::cheapest($variants) ?? $this->price($p, (int) $p->store_price, (int) $p->full_price, (int) $p->store_stock);

        return ['id' => $p->id, 'slug' => StoreSlug::of(StoreSlug::PRODUCT, $p->id), 'name' => $this->name($p), 'image' => $this->photos($p)[0] ?? ''] + array_diff_key($shown, ['name' => 0])
            + ['product_line' => (string) $p->store_category, 'variant_name' => $variants ? $p->variant_name : '', 'variants' => $variants,
                'sold' => ($this->soldAll ??= $this->sold())[$p->id] ?? 0, 'rating' => ['average' => round((float) $p->review_average, 1), 'total' => (int) $p->review_total]];
    }

    private function price(Product $p, int $price, int $full, int $stock): array
    {
        return ['price' => $price, 'old_price' => $price < $full ? $full : null,
            'sale_until' => $price < $full && $p->sale_until ? Carbon::parse($p->sale_until)->toIso8601String() : null, 'in_stock' => $stock > 0,
            'left' => $stock > 0 && $stock <= min(self::FEW, Store::config()['low_stock']) ? $stock : null];
    }

    /** Các phân loại kèm giá đang bán, đúng thứ tự cửa hàng đặt. */
    private function variants(Product $p): array
    {
        $sale = $p->sale_until === null || Carbon::parse($p->sale_until)->isFuture();

        return $p->variants->map(fn (StoreVariant $v) => ['id' => $v->id, 'name' => $v->name]
            + $this->price($p, $sale ? $v->sale_price ?? $v->price : $v->price, $v->price, $v->stock))->all();
    }

    /** Loại đại diện cho sản phẩm ở danh sách: rẻ nhất trong các loại còn hàng, hết sạch thì rẻ nhất. */
    private static function cheapest(array $variants): ?array
    {
        return collect($variants)->sortBy([['in_stock', 'desc'], ['price', 'asc']])->first();
    }

    private function name(Product $p): string
    {
        return Product::firstVariant($p->currentContents()->first()->name);
    }

    /** Ảnh đại diện trước, rồi ảnh sản phẩm. Không đưa ảnh kho VIP. */
    private function photos(Product $p): array
    {
        return $p->media->sortBy('kind')->map(fn ($m) => MediaLink::imageUrl($m->url))->values()->all();
    }

    /** can_cancel: Mini App chỉ hiện nút Hủy đơn khi có trường này, nên chạy với máy chủ bản cũ không ra nút bấm bị lỗi. checkout: khách chưa xong bước thanh toán của Zalo thì mở lại được. bank: chỉ khi còn chờ chuyển khoản. */
    private function order(StoreOrder $order): array
    {
        $open = $order->payment === 'unpaid' && $order->status !== 'canceled';

        return $order->toApi() + ['can_cancel' => $order->status === 'new', 'checkout' => $open && $order->source === 'zalo' && $order->zalo_order_id === '' ? Store::checkout($order) : null,
            'bank' => $open && $order->method === 'bank' ? Store::bank($order) : null];
    }

    /** Zalo gọi khi khách chọn cách thanh toán. Trả đúng dạng Checkout SDK cần. */
    public function notify(Request $request): JsonResponse
    {
        $data = $request->validate(['data.appId' => 'required', 'data.orderId' => 'required', 'data.method' => 'required', 'mac' => 'required|string']);
        $ok = Store::notify(array_filter($data['data'], is_scalar(...)) + ['appId' => '', 'orderId' => '', 'method' => ''], $data['mac']);

        return response()->json($ok ? ['returnCode' => 1, 'returnMessage' => 'Đã nhận'] : ['returnCode' => -1, 'returnMessage' => 'Sai mac']);
    }
}
