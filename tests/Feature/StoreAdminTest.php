<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\StoreOrder;
use App\Models\StoreReview;
use App\Models\Token;
use App\Services\Store;
use App\Services\StoreErasure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Bán lẻ phía quản trị: xử lý đơn, tự xác nhận chuyển khoản, khuyến mãi, phí giao, báo cáo, quyền nhân viên. */
class StoreAdminTest extends TestCase
{
    private array $admin;

    private array $me;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->adminHeaders();
        $this->shop();
        $this->product();
        $this->retail(['price' => 150000, 'stock' => 10])->assertOk();
        Http::fake(['graph.zalo.me/*' => Http::response(['id' => '111']), 'api.telegram.org/*/getUpdates' => Http::response(['ok' => true, 'result' => [['message' => ['chat' => ['id' => -100123]]]]]),
            'api.telegram.org/*' => Http::response(['ok' => true]), '*' => Http::response(['err' => 0])]);
        $this->me = ['Authorization' => 'Bearer '.$this->postJson('/v1/store/login', ['access_token' => 'x'])->json('token')];
    }

    private function shop(array $with = []): TestResponse
    {
        return $this->putJson('/v1/admin/store/settings', array_merge(['enabled' => true, 'sandbox' => false, 'name' => 'Trà Mộc Tâm', 'phone' => '0900000001', 'shipping_fee' => 20000,
            'bank_bin' => '970436', 'account_no' => '99887766', 'account_name' => 'A', 'app_id' => '123456789', 'app_secret' => 's', 'private_key' => 'k'], $with), $this->admin);
    }

    private function retail(array $data): TestResponse
    {
        return $this->putJson('/v1/admin/products/tra-hoa-cuc/retail', $data, $this->admin);
    }

    private function place(array $with = []): TestResponse
    {
        return $this->postJson('/v1/store/orders', array_merge(['ref' => 'don-so-'.++$this->n, 'method' => 'bank', 'items' => [['product_id' => 'tra-hoa-cuc', 'quantity' => 2]],
            'receiver' => ['name' => 'Chị Lan', 'phone' => '0912345678', 'address' => '1 Phố Huế']], $with), $this->me);
    }

    private function order(array $with = []): int
    {
        return (int) StoreOrder::query()->where('code', $this->place($with)->assertOk()->json('code'))->value('id');
    }

    private function code(int $id): string
    {
        return DB::table('store_orders')->where('id', $id)->value('code');
    }

    private function change(int $id, array $data, ?array $as = null): TestResponse
    {
        return $this->patchJson("/v1/admin/store/orders/$id", $data, $as ?? $this->admin);
    }

    private function stock(): int
    {
        return (int) DB::table('store_products')->value('stock');
    }

    public function test_sua_gia_khong_de_mat_don_vua_tru_kho(): void
    {
        $this->order();
        $this->retail(['price' => 160000, 'stock' => 10, 'stock_was' => 10])->assertJsonPath('retail.stock', 8)->assertJsonPath('retail.price', 160000);
        $this->retail(['price' => 160000, 'stock' => 15, 'stock_was' => 10])->assertJsonPath('retail.stock', 13);
        $this->retail(['price' => 160000, 'stock' => 0, 'stock_was' => 20])->assertJsonPath('retail.stock', 0);
        $this->retail(['price' => 160000, 'stock' => 7])->assertJsonPath('retail.stock', 7);
    }

    public function test_don_khong_lui_va_khach_tra_hang(): void
    {
        $id = $this->order();
        $this->change($id, ['status' => 'shipping'])->assertOk();
        $this->assertApiError($this->change($id, ['status' => 'confirmed']), 422, 'INVALID_INPUT');
        $this->change($id, ['status' => 'done', 'payment' => 'paid'])->assertOk();
        $this->change($id, ['payment' => 'refunded'])->assertOk();
        $this->assertSame(8, $this->stock());
        $this->change($id, ['status' => 'canceled', 'reason' => 'Khách trả hàng'])->assertOk()->assertJsonPath('cancel_reason', 'Khách trả hàng');
        $this->assertSame(10, $this->stock());

        $broken = $this->order();
        $this->change($broken, ['status' => 'done'])->assertOk();
        $this->change($broken, ['status' => 'canceled', 'restock' => false])->assertOk();
        $this->assertSame(8, $this->stock(), 'Hàng hỏng thì không về kho');

        $refunded = $this->order();
        $this->change($refunded, ['payment' => 'paid'])->assertOk();
        $this->change($refunded, ['payment' => 'refunded'])->assertOk();
        $this->assertApiError($this->change($refunded, ['status' => 'shipping']), 422, 'INVALID_INPUT');
        $this->change($refunded, ['status' => 'canceled'])->assertOk();
    }

    public function test_don_chuyen_khoan_qua_gio_tu_huy_khi_bat(): void
    {
        $bank = $this->order();
        $cod = $this->order(['method' => 'cod']);
        $paid = $this->order();
        $this->change($paid, ['payment' => 'paid'])->assertOk();
        $this->travel(49)->hours();
        $this->admin = $this->adminHeaders();
        Store::expireOrders();
        $this->assertSame(4, $this->stock(), 'Chưa bật thì không hủy');
        $this->getJson('/v1/admin/store/orders', $this->admin)->assertJsonPath('overdue', 1)->assertJsonPath('hold_hours', 0);
        $this->shop(['hold_hours' => 48])->assertOk();
        Store::expireOrders();
        $this->assertSame(['canceled', 'new', 'new'], DB::table('store_orders')->whereIn('id', [$bank, $cod, $paid])->orderBy('id')->pluck('status')->all());
        $this->assertSame(6, $this->stock());
        $this->getJson("/v1/admin/store/orders/$bank", $this->admin)->assertJsonPath('events.0.by', 'Tự động');
    }

    public function test_chuyen_sai_so_tien_thi_khong_tu_huy(): void
    {
        $this->shop(['hold_hours' => 24, 'auto_confirm' => true])->assertOk();
        $key = \App\Services\Payment::config()['webhook_key'];
        $id = $this->order(['method' => 'bank']);
        $order = StoreOrder::query()->find($id);
        $this->postJson('/v1/pay/sepay', ['id' => 77, 'transferType' => 'in', 'transferAmount' => $order->total - 1000, 'content' => 'ck dh '.substr($order->code, 2)],
            ['Authorization' => "Apikey $key"])->assertOk()->assertJsonPath('status', 'unmatched');
        $this->travel(25)->hours();
        $this->admin = $this->adminHeaders();
        Store::expireOrders();
        $this->assertSame('new', $order->refresh()->status);
        // Bỏ qua khoản đó, ví dụ đã trả lại khách, thì đơn quá giờ như thường
        $this->deleteJson('/v1/admin/payments/'.DB::table('payments')->value('id'), [], $this->admin)->assertNoContent();
        \Illuminate\Support\Facades\Cache::forget('store-expire');
        Store::expireOrders();
        $this->assertSame('canceled', $order->refresh()->status);
    }

    public function test_sua_don_van_don_ghi_chu_va_lich_su(): void
    {
        $id = $this->order();
        $this->change($id, ['receiver' => ['name' => 'Lan', 'phone' => '0912345679', 'address' => '2 Phố Huế'], 'staff_note' => 'Khách quen'])->assertOk()
            ->assertJsonPath('receiver.address', '2 Phố Huế')->assertJsonPath('staff_note', 'Khách quen');
        $this->assertApiError($this->change($id, ['receiver' => ['name' => 'Lan', 'phone' => '12', 'address' => 'x']]), 422, 'INVALID_INPUT');
        $this->change($id, ['status' => 'shipping', 'carrier' => 'GHTK', 'tracking_code' => 'S1.A2'])->assertOk();
        $this->assertApiError($this->change($id, ['receiver' => ['name' => 'Lan', 'phone' => '0912345679', 'address' => '3 Phố Huế']]), 422, 'INVALID_INPUT');
        $events = $this->getJson("/v1/admin/store/orders/$id", $this->admin)->assertOk()->json('events');
        $this->assertSame(['Chuyển sang Đang giao', 'Sửa đơn vị giao, mã vận đơn', 'Sửa ghi chú nội bộ, tên người nhận, số điện thoại, địa chỉ', 'Đặt đơn'], array_column($events, 'text'));
        $this->assertSame(['chu', 'chu', 'chu', 'Khách'], array_column($events, 'by'));
        // Khách thấy vận đơn, không thấy ghi chú nội bộ và lịch sử
        $this->getJson("/v1/store/orders/{$this->code($id)}", $this->me)->assertJsonPath('tracking_code', 'S1.A2')->assertJsonMissingPath('staff_note')->assertJsonMissingPath('events');
        $this->assertStringNotContainsString('Khách quen', (string) DB::table('store_orders')->where('id', $id)->value('staff_note'));
    }

    private function sepay(string $id, int $amount, string $content, string $account = '99887766'): TestResponse
    {
        return $this->postJson('/v1/pay/sepay', ['id' => $id, 'transferType' => 'in', 'transferAmount' => $amount, 'content' => $content, 'accountNumber' => $account],
            ['Authorization' => 'Apikey '.\App\Services\Payment::config()['webhook_key']]);
    }

    public function test_sepay_tu_xac_nhan_don_ban_le(): void
    {
        $id = $this->order();
        $key = $this->shop(['auto_confirm' => true])->assertOk()->json('webhook_key');
        $this->assertNotSame('', $key);
        $this->sepay('1', 300000, "MBVCB.123.{$this->code($id)}.CT tu 001")->assertOk()->assertJsonPath('status', 'unmatched');
        $this->sepay('2', 320000, "MBVCB.124.{$this->code($id)}.CT tu 001")->assertJsonPath('status', 'store');
        $this->sepay('2', 320000, "MBVCB.124.{$this->code($id)}.CT tu 001")->assertJsonPath('status', 'duplicate');
        $this->sepay('3', 320000, $this->code($id))->assertJsonPath('status', 'unmatched');
        $this->sepay('4', 320000, $this->code($id), '555')->assertJsonPath('status', 'skipped');
        $this->getJson("/v1/store/orders/{$this->code($id)}", $this->me)->assertJson(['payment' => 'paid', 'status' => 'new', 'bank' => null]);

        // Khách quên ghi mã: gắn tay vào đơn
        $other = $this->order();
        $this->sepay('5', 320000, 'Lan chuyen tien tra')->assertJsonPath('status', 'unmatched');
        $payment = DB::table('payments')->where('provider_ref', '5')->value('id');
        $this->assertApiError($this->postJson("/v1/admin/payments/$payment/order", ['order' => 'DH999'], $this->admin), 422, 'INVALID_INPUT');
        $this->postJson("/v1/admin/payments/$payment/order", ['order' => strtolower($this->code($other))], $this->admin)->assertNoContent();
        $this->assertSame('paid', DB::table('store_orders')->where('id', $other)->value('payment'));
        $this->assertApiError($this->postJson("/v1/admin/payments/$payment/apply", ['account_id' => $this->account()->id, 'months' => 1], $this->admin), 422, 'INVALID_INPUT');
        $this->getJson('/v1/admin/revenue', $this->admin)->assertJsonPath('months.0.amount', 0);
    }

    public function test_ma_don_theo_ngay_va_don_cu_giu_ma(): void
    {
        $this->travelTo('2026-12-28 10:00:00');
        $this->admin = $this->adminHeaders();
        $new = $this->order();
        $code = $this->code($new);
        $this->assertMatchesRegularExpression('/^DH261228\d{4}$/', $code);
        $old = $this->order();
        DB::table('store_orders')->where('id', $old)->update(['code' => 'DH12']);       // đơn đặt trước khi có mã mới
        $find = fn (string $q) => array_column($this->getJson('/v1/admin/store/orders?q='.urlencode($q), $this->admin)->assertOk()->json('items'), 'id');
        foreach ([$code, strtolower($code), substr($code, 2), substr($code, -4), 'DH 261228 '.substr($code, -4)] as $q) {
            $this->assertSame([$new], $find($q), $q);
        }
        $this->assertSame([[$old], [$old], [], []], [$find('DH12'), $find('12'), $find('DH'), $find('Lan')]);
        $this->shop(['auto_confirm' => true])->assertOk();
        $this->sepay('1', 320000, 'MBVCB.1.DH12.CT tu 001')->assertJsonPath('status', 'store');
        $this->sepay('2', 320000, strtolower($code).' chuyen tien')->assertJsonPath('status', 'store');
        // SePay đặt hậu tố tối đa 8 số nên trường code cụt: vẫn đọc mã đủ trong nội dung
        $cut = $this->code($this->order());
        $this->postJson('/v1/pay/sepay', ['id' => '3', 'transferType' => 'in', 'transferAmount' => 320000, 'content' => "MBVCB.3.$cut.CT tu 001", 'code' => substr($cut, 0, 10), 'accountNumber' => '99887766'],
            ['Authorization' => 'Apikey '.\App\Services\Payment::config()['webhook_key']])->assertJsonPath('status', 'store');
        $this->getJson('/v1/store/orders/DH12', $this->me)->assertOk()->assertJson(['code' => 'DH12', 'payment' => 'paid']);
    }

    public function test_ma_don_khong_trung(): void
    {
        $this->travelTo('2026-12-28 10:00:00');
        $this->admin = $this->adminHeaders();
        $first = $this->code($this->order());
        // Hai khách đặt cùng lúc lấy trúng một mã: lần lưu đầu bị database chặn, máy chủ tạo lại với mã khác, kho chỉ trừ một lần
        $clash = true;
        StoreOrder::creating(function (StoreOrder $order) use (&$clash, $first) {
            $order->code = $clash ? $first : $order->code;
            $clash = false;
        });
        $second = $this->code($this->order());
        $this->assertFalse($clash);
        $this->assertNotSame($first, $second);
        $this->assertSame([2, 6], [StoreOrder::query()->count(), $this->stock()]);
        // Hết sạch mã 4 số trong ngày: vẫn đặt được, mã dài hơn
        $row = (array) DB::table('store_orders')->first();
        $codes = array_diff(array_map(fn ($i) => sprintf('DH261228%04d', $i), range(0, 9999)), [$first, $second]);
        foreach (array_chunk($codes, 1000) as $some) {
            DB::table('store_orders')->insert(array_map(fn ($c) => ['id' => null, 'code' => $c, 'ref' => $c, 'buyer' => 'khac'] + $row, $some));
        }
        $this->assertMatchesRegularExpression('/^DH261228\d{8}$/', $this->code($this->order()));
    }

    public function test_chung_tai_khoan_ngan_hang_voi_phan_gia_han(): void
    {
        $pay = ['enabled' => true, 'prefix' => 'GH', 'bank_bin' => '970436', 'account_no' => '99887766', 'account_name' => 'A', 'prices' => ['standard' => ['1' => 320000]]];
        $this->putJson('/v1/admin/pay-settings', $pay, $this->admin)->assertOk();
        $this->assertApiError($this->putJson('/v1/admin/pay-settings', ['prefix' => 'dh'] + $pay, $this->admin), 422, 'INVALID_INPUT');
        $this->shop(['auto_confirm' => true])->assertOk();
        $a = $this->account();
        $this->sepay('1', 320000, "GH$a->id")->assertJsonPath('status', 'applied');
        $this->sepay('2', 320000, $this->code($this->order()))->assertJsonPath('status', 'store');
    }

    public function test_huy_gia_han_nham_va_khoi_phuc_khoan_bo_qua(): void
    {
        $a = $this->account();
        $before = $a->fresh()->expires_at;
        $renew = fn () => $this->postJson("/v1/admin/accounts/$a->id/renew", ['months' => 1, 'amount' => 100000], $this->admin)->assertOk();
        $renew();
        $renew();
        [$last, $first] = array_column($this->getJson("/v1/admin/accounts/$a->id", $this->admin)->json('renewals'), 'id');
        $this->assertApiError($this->deleteJson("/v1/admin/accounts/$a->id/renewals/$first", [], $this->admin), 422, 'INVALID_INPUT');
        $this->deleteJson("/v1/admin/accounts/$a->id/renewals/$last", [], $this->admin)->assertOk();
        $this->getJson('/v1/admin/revenue', $this->admin)->assertJsonPath('months.0.amount', 100000)->assertJsonCount(1, 'recent');
        $this->deleteJson("/v1/admin/accounts/$a->id/renewals/$first", [], $this->admin)->assertOk();
        $this->assertTrue($before->equalTo($a->fresh()->expires_at));
        $renew();
        $last = DB::table('renewals')->max('id');
        $a->fresh()->update(['expires_at' => now()->addYear()]);
        $this->assertApiError($this->deleteJson("/v1/admin/accounts/$a->id/renewals/$last", [], $this->admin), 422, 'INVALID_INPUT');

        $id = DB::table('payments')->insertGetId(['provider' => 'sepay', 'provider_ref' => '1', 'amount' => 1, 'status' => 'unmatched', 'paid_at' => now(), 'created_at' => now()]);
        $this->deleteJson("/v1/admin/payments/$id", [], $this->admin)->assertNoContent();
        $this->postJson("/v1/admin/payments/$id/restore", [], $this->admin)->assertNoContent();
        $this->assertSame('unmatched', DB::table('payments')->value('status'));
    }

    public function test_khuyen_mai_va_phi_giao(): void
    {
        $this->assertApiError($this->retail(['price' => 150000, 'stock' => 10, 'sale_price' => 150000]), 422, 'INVALID_INPUT');
        $this->retail(['price' => 150000, 'stock' => 20, 'sale_price' => 120000, 'sale_until' => now()->toDateString()])->assertJsonPath('retail.on_sale', true);
        $this->getJson('/v1/store/products')->assertJsonPath('items.0.price', 120000)->assertJsonPath('items.0.old_price', 150000);
        $zones = [['name' => 'Hà Nội', 'fee' => 15000, 'provinces' => ['01']], ['name' => 'Miền Nam', 'fee' => 40000, 'provinces' => ['79', '75']]];
        foreach ([['name' => 'hà nội'], ['provinces' => []], ['provinces' => ['01']], ['provinces' => ['99']]] as $wrong) {
            $this->assertApiError($this->shop(['shipping_zones' => [$zones[0], $wrong + $zones[1]]]), 422, 'INVALID_INPUT');
        }
        $this->shop(['shipping_zones' => $zones, 'free_ship_from' => 300000])->assertOk();
        $this->getJson('/v1/store')->assertJsonPath('shipping_zones', $zones)->assertJsonPath('free_ship_from', 300000);
        $to = fn (string $city) => ['receiver' => ['name' => 'Chị Lan', 'phone' => '0912345678', 'address' => "1 Phố Huế, Phường Thử, $city"]];
        $south = ['province' => '79'] + $to('Thành phố Hồ Chí Minh');
        $this->place($south)->assertOk()->assertJson(['shipping_fee' => 40000, 'total' => 280000, 'zone' => 'Miền Nam']);
        $this->place(['province' => '48', 'zone' => 'Miền Nam'] + $to('Thành phố Đà Nẵng'))->assertJson(['shipping_fee' => 20000, 'zone' => '']);
        StoreOrder::query()->update(['status' => 'done']);      // mỗi khách chỉ được có vài đơn chờ xác nhận
        // Không tự chọn được khu vực rẻ hơn: bỏ tỉnh thành, tỉnh thành lạ, hoặc tỉnh thành khác địa chỉ đều không nhận
        foreach ([['zone' => 'Hà Nội'], [], ['province' => '00'], ['province' => '01']] as $wrong) {
            $this->assertApiError($this->place($wrong + $to('Thành phố Hồ Chí Minh')), 422, 'INVALID_INPUT');
        }
        $this->place($south + ['items' => [['product_id' => 'tra-hoa-cuc', 'quantity' => 3]]])->assertJson(['shipping_fee' => 0, 'total' => 360000]);
        $this->assertApiError($this->place($south + ['zone' => 'Sao Hỏa']), 422, 'INVALID_INPUT');
        // Khu vực đặt từ trước, chưa xếp tỉnh thành: vẫn theo khu vực khách chọn
        Store::save(['shipping_zones' => [['name' => 'Nội thành', 'fee' => 10000]]]);
        $this->place(['province' => '01', 'zone' => 'Nội thành'])->assertJson(['shipping_fee' => 10000, 'zone' => 'Nội thành']);
        $this->travel(1)->days();
        $this->getJson('/v1/store/products')->assertJsonPath('items.0.price', 150000)->assertJsonPath('items.0.old_price', null);
    }

    public function test_hang_chi_ban_le_khong_gui_cho_app_shopee(): void
    {
        $this->patchJson('/v1/admin/products/tra-hoa-cuc', ['retail_only' => true], $this->admin)->assertOk()->assertJsonPath('state', 'retail');
        $this->account();
        $app = ['Authorization' => 'Bearer '.$this->login()->assertOk()->json('token')];
        $this->getJson('/v1/products', $app)->assertOk()->assertJsonCount(0, 'items');
        $this->assertApiError($this->getJson('/v1/products/tra-hoa-cuc/media', $app), 404, 'NOT_FOUND');
        $this->getJson('/v1/store/products')->assertJsonCount(1, 'items');
        $this->order();
        $this->getJson('/v1/admin/store/products', $this->admin)->assertJsonPath('items.0.state', 'selling')->assertJsonPath('items.0.retail_only', true);
    }

    public function test_telegram_va_so_viec_dang_cho(): void
    {
        $token = '123456:'.str_repeat('a', 35);
        $this->shop(['telegram_token' => $token, 'low_stock' => 8])->assertOk()->assertJsonPath('has_telegram_token', true)->assertJsonMissingPath('telegram_token');
        $this->postJson('/v1/admin/store/telegram', [], $this->admin)->assertOk()->assertJsonPath('telegram_chat', '-100123');
        $id = $this->order();
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'sendMessage') && str_contains((string) $r['text'], "Đơn mới {$this->code($id)}") && str_contains($r['text'], 'kho còn 8') && ! str_contains($r['text'], 'Lan'));
        $this->getJson('/v1/admin/store/waiting', $this->admin)->assertExactJson(['new' => 1, 'owed' => 0, 'latest' => $id, 'latest_code' => $this->code($id), 'low' => 1, 'out' => 0, 'unmatched' => 0]);
        $this->getJson('/v1/admin/store/products?status=low', $this->admin)->assertJsonCount(1, 'items');
    }

    public function test_bao_cao_doanh_thu(): void
    {
        $a = $this->order();
        $b = $this->order(['method' => 'cod']);
        $c = $this->order();
        $this->change($a, ['payment' => 'paid'])->assertOk();
        $this->change($b, ['status' => 'done'])->assertOk();
        $this->change($c, ['payment' => 'paid'])->assertOk();
        $this->change($c, ['payment' => 'refunded'])->assertOk();
        $day = now()->toDateString();
        $this->getJson("/v1/admin/store/report?from=$day&to=$day", $this->admin)->assertOk()->assertJson(['totals' => ['orders' => 1, 'goods' => 300000, 'shipping' => 20000, 'total' => 320000, 'placed' => 3],
            'debt' => ['orders' => 1, 'total' => 320000], 'products' => [['id' => 'tra-hoa-cuc', 'quantity' => 2, 'amount' => 300000]]])->assertJsonCount(1, 'periods');
        $from = now()->subYear()->toDateString();
        $this->getJson("/v1/admin/store/report?from=$from&to=$day", $this->admin)->assertJsonPath('monthly', true)->assertJsonCount(13, 'periods')->assertJsonPath('periods.0.total', 320000);
        $this->getJson("/v1/admin/store/report/orders?from=$day&to=$day", $this->admin)->assertJsonCount(3, 'items');
        $this->getJson('/v1/admin/store/orders?status=debt', $this->admin)->assertJsonCount(1, 'items')->assertJsonPath('counts.debt', 1);
    }

    public function test_danh_gia_chi_khach_da_nhan_hang(): void
    {
        $url = '/v1/store/products/tra-hoa-cuc/reviews';
        $send = fn (array $with = []) => $this->postJson('/v1/store/reviews', $with + ['product_id' => 'tra-hoa-cuc', 'stars' => 5, 'comment' => ' Thơm, mịn '], $this->me);
        $this->postJson('/v1/store/reviews', ['product_id' => 'tra-hoa-cuc', 'stars' => 5])->assertStatus(401);
        $this->assertApiError($send(), 403, 'REVIEW_NOT_ALLOWED');
        $id = $this->order(['receiver' => ['name' => 'Nguyễn Thị Lan', 'phone' => '0912345678', 'address' => '1 Phố Huế']]);
        $this->change($id, ['status' => 'shipping'])->assertOk();
        $this->assertApiError($send(), 403, 'REVIEW_NOT_ALLOWED');
        $this->getJson('/v1/store/reviews', $this->me)->assertOk()->assertExactJson(['items' => []]);
        $this->change($id, ['status' => 'done'])->assertOk();
        $this->getJson('/v1/store/reviews', $this->me)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.product_id', 'tra-hoa-cuc')->assertJsonPath('items.0.review', null);

        foreach ([['stars' => 0], ['stars' => 6], ['stars' => null], ['comment' => str_repeat('a', 501)]] as $bad) {
            $this->assertApiError($send($bad), 422, 'INVALID_INPUT');
        }
        $this->assertApiError($send(['product_id' => 'mon-chua-mua']), 403, 'REVIEW_NOT_ALLOWED');
        $review = $send()->assertOk()->assertJson(['name' => 'L***n', 'stars' => 5, 'comment' => 'Thơm, mịn', 'hide_name' => false, 'hidden' => false])->json('id');
        $shown = $this->getJson($url)->assertOk()->assertJsonPath('summary.average', 5)->assertJsonPath('summary.total', 1);
        $this->assertStringNotContainsString('Nguyễn', $shown->content());
        $this->assertSame(['id', 'name', 'stars', 'comment', 'variant', 'created_at'], array_keys($shown->json('items.0')), 'Không lộ mã Zalo, mã đơn');

        // Gửi lại là sửa, không thành hai đánh giá
        $send(['stars' => 2, 'comment' => null, 'hide_name' => true])->assertOk()->assertJson(['id' => $review, 'name' => '', 'comment' => '', 'hide_name' => true]);
        $this->getJson($url)->assertJsonCount(1, 'items')->assertJsonPath('summary.stars.2', 1)->assertJsonPath('summary.stars.5', 0);
        $this->getJson("$url?stars=5,4")->assertJsonCount(0, 'items')->assertJsonPath('summary.total', 1);
        $this->getJson("$url?stars=1,2,3")->assertJsonCount(1, 'items');
        $this->getJson('/v1/store/products/tra-hoa-cuc')->assertJsonPath('rating', ['average' => 2, 'total' => 1]);
        $this->getJson('/v1/store/products')->assertJsonPath('items.0.rating.total', 1);
        $this->assertApiError($this->getJson('/v1/store/products/khong-co/reviews'), 404, 'NOT_FOUND');

        // Khách khác chưa mua thì không đánh giá được, điểm trung bình tính cả hai khi đã mua
        $lan = $this->me;
        DB::table('store_orders')->insert(['buyer' => '222', 'ref' => 'don-khac-1', 'code' => 'DH9', 'status' => 'done', 'method' => 'cod', 'shipping_fee' => 0, 'total' => 0, 'done_at' => now(), 'created_at' => now(), 'updated_at' => now()]
            + array_intersect_key((array) DB::table('store_orders')->find($id), array_flip(['items', 'name', 'phone', 'address', 'note'])));
        DB::table('store_reviews')->insert(['product_id' => 'tra-hoa-cuc', 'buyer' => '222', 'order_id' => DB::table('store_orders')->where('code', 'DH9')->value('id'), 'stars' => 5, 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson($url)->assertJsonPath('summary.average', 3.5)->assertJsonPath('summary.total', 2);
        $this->getJson('/v1/store/reviews', $lan)->assertJsonPath('items.0.review.id', $review);

        // Trang quản trị: lọc, tìm, ẩn phải có lý do
        $admin = '/v1/admin/store/reviews';
        $this->getJson("$admin?status=low", $this->admin)->assertOk()->assertJson(['total' => 1, 'counts' => ['total' => 2, 'low' => 1, 'hidden' => 0], 'items' => [['id' => $review, 'order_code' => $this->code($id), 'product' => 'Trà hoa cúc số 0']]]);
        $this->getJson("$admin?q=".$this->code($id), $this->admin)->assertJsonPath('total', 1);
        $this->assertApiError($this->patchJson("$admin/$review", ['hidden' => true], $this->admin), 422, 'INVALID_INPUT');
        $this->patchJson("$admin/$review", ['hidden' => true, 'reason' => 'Quảng cáo, spam'], $this->admin)->assertOk()->assertJsonPath('hidden_by', 'chu');
        $this->getJson($url)->assertJsonCount(1, 'items')->assertJsonPath('summary.total', 1);
        $this->getJson('/v1/store/products/tra-hoa-cuc')->assertJsonPath('rating.average', 5);
        $this->getJson('/v1/store/reviews', $lan)->assertJsonPath('items.0.review.hidden_reason', 'Quảng cáo, spam');
        $send(['stars' => 4])->assertOk()->assertJsonPath('hidden', true);      // sửa không làm đánh giá đang ẩn hiện lại
        $this->patchJson("$admin/$review", ['hidden' => false], $this->admin)->assertOk()->assertJsonPath('hidden_reason', '');
        $this->getJson($url)->assertJsonPath('summary.average', 4.5);
        $this->assertApiError($this->patchJson("$admin/999999", ['hidden' => false], $this->admin), 404, 'NOT_FOUND');
    }

    public function test_danh_gia_ten_da_che_va_loai_da_mua(): void
    {
        $this->assertSame(['L***n', 'A***', '', 'Đ***c', 'M***ẹ'], array_map(StoreReview::mask(...), ['Nguyễn Thị Lan', 'A', '  ', 'đức', 'Chị  mẹ']));
        $kinds = $this->retail(['variant_name' => 'Combo', 'variants' => [['name' => '1 Hộp', 'price' => 50000, 'stock' => 5], ['name' => '2 Hộp', 'price' => 90000, 'stock' => 5]]])->assertOk()->json('retail.variants');
        $id = $this->order(['items' => [['product_id' => 'tra-hoa-cuc', 'variant_id' => $kinds[1]['id'], 'quantity' => 1]]]);
        $this->change($id, ['status' => 'done'])->assertOk();
        $this->getJson('/v1/store/reviews', $this->me)->assertJsonPath('items.0.variant', '2 Hộp');
        $this->postJson('/v1/store/reviews', ['product_id' => 'tra-hoa-cuc', 'stars' => 3], $this->me)->assertOk()->assertJsonPath('variant', '2 Hộp');
        // Thôi bán thì không hiện nữa
        $this->retail(['price' => null])->assertOk();
        $this->getJson('/v1/store/reviews', $this->me)->assertExactJson(['items' => []]);
        $this->assertApiError($this->postJson('/v1/store/reviews', ['product_id' => 'tra-hoa-cuc', 'stars' => 3], $this->me), 404, 'NOT_FOUND');
    }

    public function test_nhan_vien_chi_lam_duoc_viec_trong_quyen(): void
    {
        $new = ['username' => 'nv1', 'password' => 'mat-khau-dai', 'plan' => 'admin', 'confirm_password' => 'demo1234'];
        $this->assertApiError($this->postJson('/v1/admin/accounts', $new + ['permissions' => []], $this->admin), 422, 'INVALID_INPUT');
        $id = $this->postJson('/v1/admin/accounts', $new + ['permissions' => ['orders']], $this->admin)->assertCreated()->assertJsonPath('permissions', ['orders'])->json('id');
        $staff = ['Authorization' => 'Bearer '.$this->postJson('/v1/admin/login', ['username' => 'nv1', 'password' => 'mat-khau-dai'])->assertOk()->json('token')];
        $order = $this->order();
        $this->change($order, ['status' => 'confirmed'], $staff)->assertOk()->assertJsonPath('events.0.by', 'nv1');
        $settings = $this->getJson('/v1/admin/settings', $staff)->assertOk()->assertJsonPath('permissions', ['orders'])->json();
        $this->assertArrayNotHasKey('plans', $settings);
        // Mọi API quản trị khác đều bị chặn, kể cả API thêm sau này
        $allowed = array_merge(config('admin_access.any'), config('admin_access.permissions.orders.allow'));
        $checked = 0;
        foreach (app('router')->getRoutes() as $route) {
            $method = $route->methods()[0];
            $path = substr($route->uri(), strlen('v1/admin/'));
            if (! str_starts_with($route->uri(), 'v1/admin/') || $path === 'login' || in_array("$method $path", $allowed, true)) {
                continue;
            }
            $this->json($method, '/'.preg_replace('/\{\w+\}/', '1', $route->uri()), [], $staff)->assertStatus(403)->assertJsonPath('error.code', 'NO_PERMISSION');
            $checked++;
        }
        $this->assertGreaterThan(60, $checked);
        // Không dùng được cho app Windows, vì gói Quản trị không giới hạn
        $this->assertApiError($this->login('nv1', 'may-9', 'mat-khau-dai'), 403, 'ACCOUNT_LOCKED');
        // Đổi quyền có hiệu lực ngay; chủ không tự bớt quyền mình được
        $this->patchJson("/v1/admin/accounts/$id", ['permissions' => ['catalog'], 'confirm_password' => 'demo1234'], $this->admin)->assertOk();
        $this->assertApiError($this->getJson('/v1/admin/store/orders', $staff), 403, 'NO_PERMISSION');
        $this->getJson('/v1/admin/store/products', $staff)->assertOk();
        $this->assertApiError($this->patchJson('/v1/admin/accounts/'.Account::query()->firstWhere('username', 'chu')->id, ['permissions' => ['orders']], $this->admin), 422, 'INVALID_INPUT');
        $this->patchJson("/v1/admin/accounts/$id", ['plan' => 'standard'], $this->admin)->assertOk()->assertJsonPath('permissions', null);
        $this->assertSame(0, Token::query()->where('scope', Token::ADMIN)->whereNull('last_used_at')->count());
    }

    private function erase(string $buyer = '111', ?array $as = null): TestResponse
    {
        return $this->postJson('/v1/admin/store/customers/erase', ['buyer' => $buyer], $as ?? $this->admin);
    }

    public function test_xoa_du_lieu_khach_giu_don_da_ban_du_ba_nam(): void
    {
        $this->shop(['point_spend' => 10000]);
        $sold = $this->order(['note' => 'Nhà chị Lan']);
        DB::table('payments')->insert(['provider' => 'sepay', 'provider_ref' => '1', 'amount' => 1, 'content' => 'TRAN THI LAN CK', 'bank_ref' => '', 'store_order_id' => $sold, 'status' => 'store', 'note' => '', 'paid_at' => now(), 'created_at' => now()]);
        $dropped = $this->order();
        $this->change($sold, ['status' => 'done', 'payment' => 'paid', 'staff_note' => 'Chị Lan khó tính'])->assertOk();
        $this->change($dropped, ['status' => 'canceled', 'reason' => 'Chị Lan đổi ý'])->assertOk();
        $revenue = $this->getJson('/v1/admin/store/report', $this->admin)->json('totals');

        $this->erase()->assertOk()->assertJson(['orders' => 2, 'held' => 1])->assertJsonPath('held_until', StoreOrder::query()->find($sold)->created_at->addYears(3)->toIso8601String());

        // Khách không còn trong danh sách, đăng nhập lại như người mới
        $this->getJson('/v1/admin/store/customers', $this->admin)->assertJsonPath('total', 0);
        $this->getJson('/v1/store/orders', $this->me)->assertOk()->assertJsonCount(0, 'items');
        $this->getJson('/v1/store/points', $this->me)->assertJsonPath('points', 0);
        $this->assertSame(0, DB::table('store_orders')->where('buyer', '111')->count());
        $this->erase()->assertStatus(404);

        // Đơn hủy xóa ngay, kể cả lý do hủy trong lịch sử
        $row = StoreOrder::query()->find($dropped);
        $this->assertSame(['', '', '', ''], [$row->name, $row->phone, $row->address, $row->cancel_reason]);
        $this->assertNotNull($row->erased_at);
        $this->assertSame(0, DB::table('store_order_events')->where('text', 'like', '%Chị Lan%')->count());

        // Đơn đã bán: ẩn, chủ vẫn xem được và có ghi lại
        $held = $this->getJson("/v1/admin/store/orders/$sold", $this->admin)->assertJsonPath('receiver', ['name' => StoreOrder::ERASED, 'phone' => '', 'address' => ''])
            ->assertJsonPath('note', '')->assertJsonPath('staff_note', '')->assertJsonPath('erased', false);
        $this->assertStringNotContainsString('0912345678', $held->getContent().$this->getJson('/v1/admin/store/report/orders', $this->admin)->getContent().$this->getJson('/v1/admin/store/orders', $this->admin)->getContent());
        $this->postJson("/v1/admin/store/orders/$sold/receiver", [], $this->admin)->assertOk()->assertExactJson(['name' => 'Chị Lan', 'phone' => '0912345678', 'address' => '1 Phố Huế']);
        $this->getJson("/v1/admin/store/orders/$sold", $this->admin)->assertJsonPath('events.0.text', 'Xem người nhận đang giữ theo luật');
        $this->assertSame($revenue, $this->getJson('/v1/admin/store/report', $this->admin)->json('totals'));

        // Chưa đủ 3 năm thì chưa xóa, đủ thì tự xóa
        $this->travel(3 * 365 - 10)->days();
        StoreErasure::runDue();
        $this->assertSame('Chị Lan', StoreOrder::query()->find($sold)->name);
        $this->travel(12)->days();
        StoreErasure::runDue();
        $row = StoreOrder::query()->find($sold);
        $this->assertSame(['', '', '', 320000], [$row->name, $row->phone, $row->address, $row->total]);
        $this->assertSame($row->code, DB::table('payments')->value('content'));
        $this->postJson("/v1/admin/store/orders/$sold/receiver", [], $this->adminHeaders())->assertStatus(404);
    }

    public function test_xoa_khach_thi_xoa_danh_gia_va_tinh_lai_diem_sao(): void
    {
        $id = $this->order();
        $this->change($id, ['status' => 'done', 'payment' => 'paid'])->assertOk();
        $this->postJson('/v1/store/reviews', ['product_id' => 'tra-hoa-cuc', 'stars' => 1, 'comment' => 'Chị Lan chê'], $this->me)->assertOk();
        DB::table('store_reviews')->insert(['product_id' => 'tra-hoa-cuc', 'buyer' => '222', 'order_id' => $id, 'stars' => 5, 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson('/v1/store/products/tra-hoa-cuc')->assertJsonPath('rating', ['average' => 3, 'total' => 2]);

        $this->erase()->assertOk();

        $this->assertSame(['222'], DB::table('store_reviews')->pluck('buyer')->all());
        $this->getJson('/v1/store/products/tra-hoa-cuc')->assertJsonPath('rating', ['average' => 5, 'total' => 1]);
        $this->getJson('/v1/store/reviews', $this->me)->assertExactJson(['items' => []]);
    }

    public function test_chua_xoa_khach_khi_don_con_do_dang(): void
    {
        $id = $this->order();
        $blocked = fn () => $this->assertStringContainsString($this->code($id), $this->erase()->assertStatus(422)->json('error.message'));
        $blocked();                                                     // chờ xác nhận
        $this->change($id, ['status' => 'done'])->assertOk();
        $blocked();                                                     // giao rồi, chưa thu tiền
        $this->change($id, ['payment' => 'paid'])->assertOk();
        $this->change($id, ['status' => 'canceled'])->assertOk();
        $blocked();                                                     // hủy mà chưa hoàn tiền
        $this->assertSame('111', DB::table('store_orders')->value('buyer'));
        $this->change($id, ['payment' => 'refunded'])->assertOk();
        $this->erase()->assertOk()->assertJsonPath('held', 1);
    }

    public function test_nhan_vien_khong_xoa_duoc_khach(): void
    {
        $id = $this->order();
        $staff = ['Authorization' => 'Bearer '.Token::issue($this->account('nv', 'admin', ['permissions' => ['orders', 'report']]), Token::ADMIN)];
        $this->erase('111', $staff)->assertStatus(403);
        $this->postJson("/v1/admin/store/orders/$id/receiver", [], $staff)->assertStatus(403);
    }

    private function told(string $text): bool
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'sendMessage') && str_contains((string) $r['text'], $text))->isNotEmpty();
    }

    public function test_tien_ve_khong_khop_thi_bao_ngay(): void
    {
        $this->shop(['auto_confirm' => true, 'telegram_token' => '123456:'.str_repeat('a', 35), 'telegram_chat' => '-100123'])->assertOk();
        $code = $this->code($id = $this->order());
        $this->sepay('1', 300000, "$code TRAN THI LAN")->assertJsonPath('status', 'unmatched');
        $this->assertTrue($this->told("300.000đ cần xử lý. Đơn $code cần 320.000đ, khách chuyển 300.000đ"));
        $this->sepay('2', 90000, 'TRAN THI LAN chuyen tien')->assertJsonPath('status', 'unmatched');
        $this->assertTrue($this->told('90.000đ cần xử lý'));
        $this->assertFalse($this->told('TRAN THI LAN'), 'Không gửi nội dung chuyển khoản');
        $this->change($id, ['status' => 'canceled'])->assertOk();
        $this->sepay('3', 320000, $code)->assertJsonPath('status', 'unmatched');
        $this->assertTrue($this->told("Đơn $code đã hủy"));
        $this->sepay('3', 320000, $code)->assertJsonPath('status', 'duplicate');
        $this->assertCount(3, Http::recorded(fn (Request $r) => str_contains($r->url(), 'sendMessage') && str_contains((string) $r['text'], 'cần xử lý')));
        $this->getJson('/v1/admin/store/waiting', $this->admin)->assertJsonPath('unmatched', 3);
        $this->sepay('4', 320000, $this->code($this->order()))->assertJsonPath('status', 'store');
        $this->getJson('/v1/admin/store/waiting', $this->admin)->assertJsonPath('unmatched', 3);
        $this->getJson('/v1/admin/store/waiting', $this->staff())->assertJsonPath('unmatched', 0);
    }

    private function staff(array $permissions = ['orders']): array
    {
        return ['Authorization' => 'Bearer '.Token::issue($this->account('nv-'.++$this->n, 'admin', ['permissions' => $permissions]), Token::ADMIN)];
    }

    public function test_tim_don_va_khach_bang_so_dien_thoai(): void
    {
        $id = $this->order();
        $this->order(['receiver' => ['name' => 'Anh Ba', 'phone' => '0988777666', 'address' => 'x']]);
        $find = fn (string $q) => $this->getJson('/v1/admin/store/orders?'.http_build_query(['q' => $q]), $this->admin)->assertOk()->json('items.*.id');
        foreach (['0912345678', '0912 345 678', '+84912345678', '84 912.345.678'] as $q) {
            $this->assertSame([$id], $find($q), $q);
        }
        $this->assertSame([], $find('0912345679'));
        $this->assertSame([], $find('91234567'));
        $this->getJson('/v1/admin/store/customers?q=0988777666', $this->admin)->assertJsonPath('total', 1);
        $this->change($id, ['receiver' => ['name' => 'Lan', 'phone' => '0900111222', 'address' => 'y']])->assertOk();
        $this->assertSame([[], [$id]], [$find('0912345678'), $find('0900111222')]);
        $this->assertStringNotContainsString('0900111222', json_encode(DB::table('store_orders')->get()));
        $this->assertStringNotContainsString('phone_key', $this->getJson('/v1/store/orders', $this->me)->getContent().$this->getJson('/v1/admin/store/orders', $this->admin)->getContent());

        // Đơn có từ trước khi có cột này
        $migration = require database_path('migrations/2027_01_03_000000_add_store_phone_key.php');
        DB::table('store_orders')->update(['phone_key' => null]);
        $migration->fill();
        $this->assertSame([$id], $find('0900111222'));

        // Khách yêu cầu xóa: đơn đang giữ theo luật không tìm ra bằng số điện thoại nữa
        foreach (StoreOrder::query()->pluck('id') as $each) {
            $this->change($each, ['status' => 'done', 'payment' => 'paid'])->assertOk();
        }
        $this->erase()->assertOk()->assertJsonPath('held', 2);
        $this->assertSame([], $find('0900111222'));
        $migration->fill();
        $this->assertSame([], $find('0900111222'));
    }

    public function test_xac_nhan_nhieu_don(): void
    {
        [$a, $b, $gone, $sent] = [$this->order(), $this->order(['items' => [['product_id' => 'tra-hoa-cuc', 'quantity' => 1]]]), $this->order(['items' => [['product_id' => 'tra-hoa-cuc', 'quantity' => 1]]]), $this->order(['items' => [['product_id' => 'tra-hoa-cuc', 'quantity' => 1]]])];
        $this->change($gone, ['status' => 'canceled'])->assertOk();
        $this->change($sent, ['status' => 'shipping'])->assertOk();
        $as = $this->staff();
        $this->postJson('/v1/admin/store/orders/confirm', ['ids' => [$a, $b, $gone, $sent, 99999]], $as)->assertOk()->assertExactJson(['confirmed' => 2, 'skipped' => [
            ['code' => $this->code($gone), 'reason' => 'đang ở trạng thái Đã hủy'], ['code' => $this->code($sent), 'reason' => 'đang ở trạng thái Đang giao'], ['code' => 'số 99999', 'reason' => 'không còn đơn này']]]);
        $this->assertSame(['confirmed', 'confirmed', 'canceled', 'shipping'], StoreOrder::query()->orderBy('id')->pluck('status')->all());
        $this->assertStringStartsWith('nv-', $this->getJson("/v1/admin/store/orders/$a", $this->admin)->json('events.0.by'));
        $this->assertApiError($this->postJson('/v1/admin/store/orders/confirm', ['ids' => []], $as), 422, 'INVALID_INPUT');
        $this->assertApiError($this->postJson('/v1/admin/store/orders/confirm', ['ids' => [$a]], $this->staff(['catalog'])), 403, 'NO_PERMISSION');
    }
}
