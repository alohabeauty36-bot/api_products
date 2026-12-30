<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\StoreOrder;
use App\Models\Token;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Xóa đơn đặt thử và mọi thứ sinh ra từ đó, không đụng tới khách khác. */
class TestDataTest extends TestCase
{
    private const ITEM = 'tra-hoa-cuc';

    private array $admin;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->adminHeaders();
        $this->putJson('/v1/admin/store/settings', ['enabled' => true, 'sandbox' => false, 'name' => 'Trà Mộc Tâm', 'phone' => '0900000001', 'shipping_fee' => 20000, 'point_spend' => 10000,
            'bank_bin' => '970436', 'account_no' => '99887766', 'account_name' => 'NGUYEN VAN TRA', 'app_id' => '123456789', 'app_secret' => 's', 'private_key' => 'k'], $this->admin)->assertOk();
        $this->product(self::ITEM);
        $this->putJson('/v1/admin/products/'.self::ITEM.'/retail', ['price' => 150000, 'stock' => 100], $this->admin)->assertOk();
        Http::fake(['graph.zalo.me/*' => fn ($r) => Http::response(['id' => $r->header('access_token')[0], 'error' => 0]), '*' => Http::response(['err' => 0])]);
        Setting::put(['backup_at' => now()->toIso8601String()]);
    }

    private function buyer(string $id): array
    {
        return ['Authorization' => 'Bearer '.$this->postJson('/v1/store/login', ['access_token' => $id])->assertOk()->json('token')];
    }

    private function order(string $buyer, array $with = []): string
    {
        return $this->postJson('/v1/store/orders', $with + ['ref' => 'don-so-'.++$this->n, 'method' => 'cod', 'items' => [['product_id' => self::ITEM, 'quantity' => 2]],
            'receiver' => ['name' => "Khách $buyer", 'phone' => '0912345'.$buyer, 'address' => '1 Phố Huế']], $this->buyer($buyer))->assertOk()->json('code');
    }

    private function set(string $code, array $change): void
    {
        $this->patchJson('/v1/admin/store/orders/'.$this->id($code), $change, $this->admin)->assertOk();
    }

    private function id(string $code): int
    {
        return (int) StoreOrder::query()->where('code', $code)->value('id');
    }

    private function wipe(array $buyers, int $orders, array $with = [], ?array $as = null): TestResponse
    {
        return $this->postJson('/v1/admin/test-data/delete', $with + ['buyers' => $buyers, 'orders' => $orders, 'restock' => true, 'password' => 'demo1234'], $as ?? $this->admin);
    }

    private function stock(): int
    {
        return (int) DB::table('store_products')->value('stock');
    }

    private function payment(string $content, string $status, ?int $order = null): int
    {
        return DB::table('payments')->insertGetId(['provider' => 'sepay', 'provider_ref' => 'r'.++$this->n, 'amount' => 1, 'content' => $content, 'bank_ref' => '', 'store_order_id' => $order,
            'status' => $status, 'note' => '', 'paid_at' => now(), 'created_at' => now()]);
    }

    public function test_xoa_het_dau_vet_cua_nguoi_dat_thu_va_giu_nguyen_khach_that(): void
    {
        $done = $this->order('111');
        $this->set($done, ['status' => 'done']);
        $this->set($done, ['payment' => 'paid']);
        $canceled = $this->order('111');
        $this->set($canceled, ['status' => 'canceled', 'reason' => 'thử']);
        $real = $this->order('222');
        $this->set($real, ['status' => 'done']);
        $this->set($real, ['payment' => 'paid']);
        DB::table('store_orders')->where('id', $this->id($real))->update(['referrer' => '111', 'referral_points' => 5]);
        $this->assertSame(96, $this->stock());

        foreach (['111' => $done, '222' => $real] as $buyer => $code) {
            $this->postJson('/v1/store/reviews', ['product_id' => self::ITEM, 'stars' => 1, 'comment' => 'thử'], $this->buyer((string) $buyer))->assertSuccessful();
            DB::table('store_coupons')->insert(['code' => "QUA$buyer", 'name' => 'Quà', 'discount' => 1000, 'buyer' => $buyer]);
            DB::table('store_referrals')->insert(['buyer' => $buyer, 'code' => "GT$buyer"]);
            DB::table('store_contacts')->insert(['buyer' => $buyer, 'kind' => 'agree', 'by' => 'Khách', 'created_at' => now()]);
            DB::table('store_spins')->insert(['order_id' => $this->id($code), 'discount' => 1000, 'created_at' => now()]);
        }
        DB::table('store_coupons')->insert(['code' => 'TET', 'name' => 'Mã cửa hàng', 'discount' => 1000]);
        $this->payment("$done chuyen tien", 'store', $this->id($done));
        $this->payment("chuyen nham $canceled", 'unmatched');
        $keep = [$this->payment("$real tien hang", 'store', $this->id($real)), $this->payment('GH12 gia han', 'unmatched'), $this->payment("GH5 $done", 'applied')];

        $this->getJson('/v1/admin/test-data', $this->admin)->assertOk()->assertJsonPath('counts', ['total' => 2, 'bank' => 2])->assertJsonPath('backup_ready', true)
            ->assertJsonPath('items.0.buyer', '222')->assertJson(['items' => [1 => ['buyer' => '111', 'name' => 'Khách 111', 'orders' => 2, 'paid' => 320000, 'bank' => 1, 'last_code' => $canceled]]]);
        $this->getJson("/v1/admin/test-data?q=$done", $this->admin)->assertJsonCount(1, 'items');

        $this->wipe(['111'], 2)->assertOk()->assertExactJson(['buyers' => 1, 'orders' => 2, 'reviews' => 1, 'payments' => 2, 'missed' => []]);

        $this->assertSame(98, $this->stock(), 'Đơn đã giao về kho, đơn đã hủy không cộng lần nữa');
        $this->assertSame([$real], DB::table('store_orders')->pluck('code')->all());
        $this->assertSame([$this->id($real)], DB::table('store_order_events')->distinct()->pluck('order_id')->all());
        $this->assertSame([$this->id($real)], DB::table('store_spins')->pluck('order_id')->all());
        $this->assertSame(['QUA222', 'TET'], DB::table('store_coupons')->orderBy('code')->pluck('code')->all());
        foreach (['store_reviews', 'store_referrals', 'store_contacts'] as $table) {
            $this->assertSame(['222'], DB::table($table)->pluck('buyer')->all(), $table);
        }
        $this->assertSame($keep, DB::table('payments')->orderBy('id')->pluck('id')->all());
        $this->assertNull(DB::table('store_orders')->value('referrer'));
        $this->assertSame(5, (int) DB::table('store_orders')->value('referral_points'), 'Khách thật giữ điểm của mình');
        $this->getJson('/v1/admin/store/report?from='.now()->toDateString().'&to='.now()->toDateString(), $this->admin)->assertJsonPath('totals.orders', 1);
        $this->getJson('/v1/store/points', $this->buyer('111'))->assertJsonPath('points', 0);
    }

    public function test_ton_kho_theo_phan_loai_qua_va_lua_chon_khong_cong(): void
    {
        DB::table('store_products')->update(['stock' => 10, 'variant_name' => 'Combo']);
        $kind = DB::table('store_variants')->insertGetId(['product_id' => self::ITEM, 'name' => '1 hộp', 'price' => 150000, 'stock' => 10, 'position' => 1]);
        $gift = DB::table('store_rewards')->insertGetId(['name' => 'Túi', 'points' => 1, 'discount' => 0, 'stock' => 3]);
        $items = [['product_id' => self::ITEM, 'variant_id' => $kind, 'quantity' => 2]];
        $code = $this->order('111', ['items' => $items]);
        DB::table('store_orders')->where('code', $code)->update(['reward' => json_encode(['id' => $gift, 'name' => 'Túi', 'discount' => 0])]);
        $this->wipe(['111'], 1)->assertOk();
        $this->assertSame([10, 10, 4], [$this->stock(), (int) DB::table('store_variants')->value('stock'), (int) DB::table('store_rewards')->value('stock')]);

        $this->order('111', ['items' => $items]);
        $this->wipe(['111'], 1, ['restock' => false])->assertOk();
        $this->assertSame(8, $this->stock());

        $this->order('111', ['items' => $items]);
        DB::table('store_variants')->update(['id' => $kind + 50]);
        $this->assertStringEndsWith(' x 2', $this->wipe(['111'], 1)->assertOk()->json('missed.0'));
        $this->assertSame(6, $this->stock());
    }

    public function test_chan_xoa_nham(): void
    {
        $this->order('111');
        $this->assertApiError($this->wipe(['111'], 2), 409, 'ORDERS_CHANGED');
        $this->assertApiError($this->wipe(['111'], 1, ['password' => 'sai']), 401, 'INVALID_CREDENTIALS');
        $this->assertApiError($this->wipe([], 1), 422, 'INVALID_INPUT');
        Setting::put(['backup_at' => now()->subHours(25)->toIso8601String()]);
        $this->assertApiError($this->wipe(['111'], 1), 409, 'BACKUP_NEEDED');
        $this->getJson('/v1/admin/test-data', $this->admin)->assertJsonPath('backup_ready', false);

        $staff = $this->account('nhanvien', 'admin', ['permissions' => ['orders', 'catalog', 'report']]);
        $as = ['Authorization' => 'Bearer '.Token::issue($staff, Token::ADMIN)];
        $this->getJson('/v1/admin/test-data', $as)->assertForbidden();
        $this->wipe(['111'], 1, [], $as)->assertForbidden();
        $this->assertSame(1, StoreOrder::query()->count());
        $this->assertSame(98, $this->stock());
    }
}
