<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\StoreOrder;
use App\Models\Token;
use App\Services\StoreErasure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Khách thân thiết, khách lâu chưa quay lại, tin cảm ơn và voucher tặng riêng. */
class StoreCareTest extends TestCase
{
    private array $admin;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->adminHeaders();
        $this->putJson('/v1/admin/store/settings', ['enabled' => true, 'sandbox' => false, 'name' => 'Trà Mộc Tâm', 'phone' => '0900000001', 'shipping_fee' => 20000, 'bank_bin' => '970436',
            'account_no' => '99887766', 'account_name' => 'A', 'app_id' => '123456789', 'app_secret' => 's', 'private_key' => 'k', 'point_spend' => 10000, 'silver_from' => 500000, 'silver_bonus' => 20], $this->admin)->assertOk();
        Http::fake(['graph.zalo.me/*' => fn ($r) => Http::response(['id' => $r->header('access_token')[0], 'error' => 0]), '*' => Http::response(['err' => 0])]);
    }

    private function order(string $buyer, int $goods, int $daysAgo = 0, array $with = []): StoreOrder
    {
        $order = StoreOrder::query()->create($with + ['buyer' => $buyer, 'ref' => 'don-so-'.++$this->n, 'method' => 'cod', 'items' => [], 'shipping_fee' => 20000, 'total' => $goods + 20000, 'points' => 0,
            'name' => "Khách $buyer", 'phone' => '0912345'.$buyer, 'address' => '1 Phố Huế', 'note' => '', 'status' => 'done', 'payment' => 'paid']);
        $order->created_at = now()->subDays($daysAgo);
        $order->save();

        return $order;
    }

    private function buyers(string $status): array
    {
        return array_column($this->getJson("/v1/admin/store/customers?status=$status", $this->admin)->assertOk()->json('items'), 'buyer');
    }

    private function zalo(string $id): array
    {
        return ['Authorization' => 'Bearer '.$this->postJson('/v1/store/login', ['access_token' => $id])->json('token')];
    }

    private function agree(string $id, bool $on = true): TestResponse
    {
        return $this->postJson('/v1/store/offers', ['agreed' => $on], $this->zalo($id));
    }

    private function contact(array $data, ?array $as = null): TestResponse
    {
        return $this->postJson('/v1/admin/store/customers/contact', $data + ['buyer' => '111', 'kind' => 'voucher', 'discount' => 20000, 'min_goods' => 150000, 'days' => 30], $as ?? $this->admin);
    }

    public function test_khach_than_thiet_va_lau_chua_quay_lai(): void
    {
        $this->order('111', 200000);
        $this->order('111', 100000);
        $this->order('222', 300000, 90);
        $this->order('222', 300000, 61);
        $this->order('333', 900000);                                                        // mua nhiều tiền nhưng mới một đơn
        $this->order('444', 900000, 80);
        $this->order('444', 900000, 0, ['status' => 'canceled', 'payment' => 'unpaid']);    // đơn hủy không tính là quay lại
        $this->order('555', 100000, 80);
        $this->order('555', 100000, 0, ['status' => 'new', 'payment' => 'unpaid']);         // vừa đặt lại
        $this->order('666', 100000, 80, ['status' => 'canceled', 'payment' => 'refunded']);

        $this->assertSame(['222', '111'], $this->buyers('loyal'));
        $this->assertSame(['444', '222'], $this->buyers('away'));
        $this->assertCount(6, $this->buyers(''));
        $this->getJson('/v1/admin/store/customers?status=loyal', $this->admin)->assertJsonPath('counts', ['total' => 6, 'loyal' => 2, 'away' => 2, 'agreed' => 0])->assertJsonPath('total', 2)
            ->assertJson(['items' => [['name' => 'Khách 222', 'bought' => 2, 'goods' => 600000, 'tier' => 'Bạc', 'stopped' => false, 'contact' => null], ['tier' => '']]]);
        $this->getJson('/v1/admin/store/customers?q=0912345111', $this->admin)->assertJsonPath('counts', ['total' => 1, 'loyal' => 1, 'away' => 0, 'agreed' => 0]);
    }

    public function test_tang_voucher_chi_khach_do_dung_duoc(): void
    {
        $this->order('111', 200000);
        $this->agree('111')->assertOk();
        $code = $this->contact([])->assertOk()->assertJson(['coupon' => ['discount' => 20000, 'min_goods' => 150000, 'mine' => true]])->json('coupon.code');
        $this->assertStringStartsWith('TRIAN', $code);
        $login = $this->zalo(...);
        $this->getJson('/v1/store/coupons', $login('111'))->assertJsonPath('items.0.code', $code);
        $this->getJson('/v1/store/coupons', $login('222'))->assertJsonCount(0, 'items');
        $this->assertApiError($this->getJson("/v1/store/coupons/$code", $login('222')), 404, 'COUPON_UNAVAILABLE');

        $contact = fn () => $this->getJson('/v1/admin/store/customers', $this->admin)->json('items.0.contact');
        $this->assertSame(['voucher', $code, false], array_values(array_diff_key($contact(), ['at' => 0])));
        $this->product();
        $this->putJson('/v1/admin/products/tra-hoa-cuc/retail', ['price' => 200000, 'stock' => 5], $this->admin)->assertOk();
        $this->postJson('/v1/store/orders', ['ref' => 'don-dung-ma', 'method' => 'cod', 'items' => [['product_id' => 'tra-hoa-cuc', 'quantity' => 1]], 'coupon' => $code,
            'receiver' => ['name' => 'Lan', 'phone' => '0912345111', 'address' => 'HN']], $login('111'))->assertOk()->assertJsonPath('total', 200000);
        $this->assertTrue($contact()['used']);
        $this->getJson('/v1/admin/store/coupons', $this->admin)->assertJsonCount(0, 'items')->assertJsonPath('care', ['given' => 1, 'used' => 1])->assertJsonPath('thanks.given', 0);

        $this->contact(['kind' => 'thanks'])->assertOk()->assertJsonPath('coupon', null);
        $this->assertSame('thanks', $contact()['kind']);
        $this->assertSame(1, DB::table('store_coupons')->count());
    }

    public function test_sai_muc_giam_khach_la_va_nhan_vien_khong_tang_duoc(): void
    {
        $this->order('111', 200000);
        $this->assertApiError($this->contact(['min_goods' => 20000]), 422, 'INVALID_INPUT');
        $this->assertApiError($this->contact(['discount' => null]), 422, 'INVALID_INPUT');
        $this->contact(['buyer' => '999'])->assertNotFound();
        $staff = $this->account('nhanvien', 'admin', ['permissions' => ['orders', 'catalog']]);
        $as = ['Authorization' => 'Bearer '.Token::issue(Account::query()->findOrFail($staff->id), Token::ADMIN)];
        $this->getJson('/v1/admin/store/customers?status=loyal', $as)->assertOk();
        $this->contact([], $as)->assertForbidden();
        $this->assertSame(0, DB::table('store_coupons')->count());
        $this->assertSame(0, DB::table('store_contacts')->count());
    }

    public function test_khach_khong_nhan_tin_va_xoa_du_lieu(): void
    {
        $this->order('111', 200000);
        $this->agree('111')->assertOk();
        $this->contact([])->assertOk();
        $stop = fn (bool $on) => $this->postJson('/v1/admin/store/customers/stop', ['buyer' => '111', 'stopped' => $on], $this->admin)->assertOk();
        $stop(true);
        $stop(true);
        $this->getJson('/v1/admin/store/customers', $this->admin)->assertJsonPath('items.0.stopped', true)->assertJsonPath('items.0.contact.kind', 'voucher');
        $this->assertApiError($this->contact([]), 422, 'INVALID_INPUT');
        $stop(false);
        $this->contact(['kind' => 'thanks'])->assertOk();

        StoreErasure::request('111', 'chu');
        $this->assertSame(0, DB::table('store_contacts')->count());
        $this->assertSame(0, DB::table('store_coupons')->count());
        $this->contact(['kind' => 'thanks'])->assertNotFound();
        $this->assertSame([], $this->buyers('loyal'));
    }

    public function test_chi_tang_voucher_khach_da_dong_y(): void
    {
        $this->order('111', 200000);
        $this->order('222', 200000);
        $row = fn () => $this->getJson('/v1/admin/store/customers?q=0912345111', $this->admin)->json('items.0');
        $offers = fn (string $id) => $this->getJson('/v1/store/offers', $this->zalo($id))->assertOk()->json('agreed');

        $this->assertFalse($offers('111'));
        $this->assertApiError($this->contact([]), 422, 'INVALID_INPUT');
        $this->contact(['kind' => 'thanks'])->assertOk();                        // cảm ơn không kèm ưu đãi thì không cần tích
        $this->assertSame(0, DB::table('store_coupons')->count());

        $this->agree('111')->assertOk()->assertExactJson(['agreed' => true]);
        $this->agree('111')->assertOk();
        $this->assertSame(1, DB::table('store_contacts')->where('kind', 'agree')->count());
        $this->assertSame(['111'], $this->buyers('agreed'));
        $this->assertNotNull($row()['agreed_at']);
        $this->contact([])->assertOk();
        $this->contact([])->assertOk();
        $this->assertSame(0, $row()['offers_left']);
        $this->assertApiError($this->contact([]), 422, 'INVALID_INPUT');         // đủ 2 voucher trong tháng
        DB::table('store_contacts')->where('kind', 'voucher')->update(['created_at' => now()->startOfMonth()->subDay()]);
        $this->contact([])->assertOk();

        // Khách tự tắt thì cửa hàng không bật lại thay được
        $this->agree('111', false)->assertOk()->assertExactJson(['agreed' => false]);
        $this->assertSame([], $this->buyers('agreed'));
        $this->postJson('/v1/admin/store/customers/stop', ['buyer' => '111', 'stopped' => false], $this->admin)->assertOk();
        $this->assertSame([true, true], [$row()['stopped'], $row()['stopped_self']]);
        $this->assertApiError($this->contact(['kind' => 'thanks']), 422, 'INVALID_INPUT');

        // Cửa hàng đánh dấu nhầm rồi bỏ: lựa chọn trước của khách có hiệu lực lại
        $this->agree('111')->assertOk();
        $this->postJson('/v1/admin/store/customers/stop', ['buyer' => '111', 'stopped' => true], $this->admin)->assertOk();
        $this->assertFalse($offers('111'));
        $this->postJson('/v1/admin/store/customers/stop', ['buyer' => '111', 'stopped' => false], $this->admin)->assertOk();
        $this->assertTrue($offers('111'));

        $this->assertNull($offers('999'));                                       // chưa có đơn nào
        $this->agree('999')->assertNotFound();
        $this->getJson('/v1/store/offers')->assertUnauthorized();
    }

    public function test_tich_dong_y_khi_dat_hang(): void
    {
        $this->product();
        $this->putJson('/v1/admin/products/tra-hoa-cuc/retail', ['price' => 200000, 'stock' => 5], $this->admin)->assertOk();
        $this->getJson('/v1/store')->assertJsonPath('offers', true);
        $as = $this->zalo('111');
        $order = fn (string $ref, array $with = []) => $this->postJson('/v1/store/orders', $with + ['ref' => $ref, 'method' => 'cod', 'items' => [['product_id' => 'tra-hoa-cuc', 'quantity' => 1]],
            'receiver' => ['name' => 'Lan', 'phone' => '0912345111', 'address' => 'HN']], $as);
        $agreed = fn () => $this->getJson('/v1/store/offers', $as)->json('agreed');

        $order('don-khong-tich')->assertOk();
        $order('don-tich-khong', ['offers' => false])->assertOk();
        $this->assertFalse($agreed());
        $this->assertSame(0, DB::table('store_contacts')->count());
        $this->assertApiError($order('don-hong', ['offers' => true, 'coupon' => 'KHONGCO']), 409, 'COUPON_UNAVAILABLE');
        $this->assertFalse($agreed());                                           // đơn không thành thì không ghi
        $order('don-co-tich', ['offers' => true])->assertOk();
        $this->assertTrue($agreed());
        $order('don-sau-khong-tich')->assertOk();
        $this->assertTrue($agreed());
    }
}
