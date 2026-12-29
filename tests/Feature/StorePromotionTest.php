<?php

namespace Tests\Feature;

use App\Models\StoreOrder;
use App\Services\Store;
use App\Services\StoreErasure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Mã giảm giá, quà cảm ơn, giới thiệu bạn bè, hạng thành viên, số đã bán và số còn lại trên Mini App. */
class StorePromotionTest extends TestCase
{
    private const ITEM = 'tra-hoa-cuc';

    private array $admin;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->adminHeaders();
        $this->shop()->assertOk();
        $this->product(self::ITEM);
        $this->putJson('/v1/admin/products/'.self::ITEM.'/retail', ['price' => 150000, 'stock' => 100], $this->admin)->assertOk();
        Http::fake(['graph.zalo.me/*' => fn ($r) => Http::response(['id' => $r->header('access_token')[0], 'error' => 0]), '*' => Http::response(['err' => 0])]);
    }

    private function shop(array $with = [])
    {
        return $this->putJson('/v1/admin/store/settings', $with + ['enabled' => true, 'sandbox' => false, 'name' => 'Trà Mộc Tâm', 'phone' => '0900000001', 'shipping_fee' => 20000, 'point_spend' => 10000,
            'bank_bin' => '970436', 'account_no' => '99887766', 'account_name' => 'NGUYEN VAN TRA', 'app_id' => '123456789', 'app_secret' => 'bi-mat-app', 'private_key' => 'khoa-rieng'], $this->admin);
    }

    private function buyer(string $id): array
    {
        return ['Authorization' => 'Bearer '.$this->postJson('/v1/store/login', ['access_token' => $id])->assertOk()->json('token')];
    }

    /** Mỗi khách một số điện thoại, đơn 300.000đ tiền hàng. */
    private function order(string $buyer, array $with = [])
    {
        return $this->postJson('/v1/store/orders', $with + ['ref' => 'don-so-'.++$this->n, 'method' => 'cod', 'items' => [['product_id' => self::ITEM, 'quantity' => 2]],
            'receiver' => ['name' => 'Chị Lan', 'phone' => '0912345'.str_pad($buyer, 3, '0', STR_PAD_LEFT), 'address' => '1 Phố Huế']], $this->buyer($buyer));
    }

    private function set(string $code, array $change): void
    {
        $this->patchJson('/v1/admin/store/orders/'.StoreOrder::query()->where('code', $code)->value('id'), $change, $this->admin)->assertOk();
    }

    /** Đặt một đơn, giao xong và thu tiền. */
    private function bought(string $buyer, array $with = []): string
    {
        $code = $this->order($buyer, $with)->assertOk()->json('code');
        $this->set($code, ['status' => 'done']);
        $this->set($code, ['payment' => 'paid']);

        return $code;
    }

    private function coupon(array $with = [])
    {
        return $this->postJson('/v1/admin/store/coupons', $with + ['code' => 'tet 2027', 'name' => 'Mừng Tết', 'discount' => 30000, 'min_goods' => 200000, 'buyer_limit' => 1, 'listed' => true, 'active' => true], $this->admin);
    }

    private function points(string $buyer): array
    {
        return $this->getJson('/v1/store/points', $this->buyer($buyer))->assertOk()->json();
    }

    public function test_ma_giam_gia_tru_dung_va_het_luot(): void
    {
        $id = $this->coupon(['total_limit' => 2])->assertOk()->assertJson(['items' => [['code' => 'TET2027', 'state' => 'running', 'used' => 0]]])->json('items.0.id');
        $this->assertApiError($this->coupon(), 422, 'INVALID_INPUT');
        $this->assertApiError($this->coupon(['code' => 'KHAC', 'min_goods' => 30000]), 422, 'INVALID_INPUT');
        $this->getJson('/v1/store/coupons')->assertExactJson(['items' => [['code' => 'TET2027', 'name' => 'Mừng Tết', 'discount' => 30000, 'min_goods' => 200000, 'ends_at' => null, 'mine' => false]]]);

        $this->assertApiError($this->order('1', ['coupon' => 'TET2027', 'items' => [['product_id' => self::ITEM, 'quantity' => 1]]]), 409, 'COUPON_UNAVAILABLE');
        $this->assertApiError($this->order('1', ['coupon' => 'TET2027', 'coupon_discount' => 50000]), 409, 'COUPON_UNAVAILABLE');
        $this->assertApiError($this->order('1', ['coupon' => 'KHONGCO']), 409, 'COUPON_UNAVAILABLE');
        $this->assertApiError($this->order('1', ['coupon' => 'TET2027', 'reward_id' => 1]), 422, 'INVALID_INPUT');
        $this->assertSame(100, (int) DB::table('store_products')->value('stock'), 'Không nhận đơn thì không trừ kho');

        $first = $this->order('1', ['coupon' => 'tet2027', 'coupon_discount' => 30000])->assertOk()
            ->assertJson(['total' => 290000, 'points' => 27, 'points_used' => 0, 'coupon' => 'TET2027', 'reward' => ['id' => 0, 'name' => 'Mã TET2027', 'discount' => 30000], 'checkout' => ['amount' => 290000]])->json('code');
        $this->assertApiError($this->order('1', ['coupon' => 'TET2027']), 409, 'COUPON_UNAVAILABLE');
        $this->getJson('/v1/store/coupons', $this->buyer('1'))->assertJsonCount(0, 'items');
        $this->order('2', ['coupon' => 'TET2027'])->assertOk();
        $this->assertApiError($this->order('3', ['coupon' => 'TET2027']), 409, 'COUPON_UNAVAILABLE');
        $this->getJson('/v1/admin/store/coupons', $this->admin)->assertJson(['items' => [['state' => 'out', 'used' => 2]]]);

        // Hủy đơn thì trả lại lượt
        $this->set($first, ['status' => 'canceled']);
        $this->order('1', ['coupon' => 'TET2027'])->assertOk();
        $this->deleteJson("/v1/admin/store/coupons/$id", [], $this->admin)->assertJsonCount(0, 'items');
        $this->assertSame(2, StoreOrder::query()->where('status', 'new')->where('total', 290000)->count(), 'Đơn đã dùng mã giữ nguyên');
    }

    /** Hai đơn cùng lúc: phải khóa mã trước mọi câu đọc, không thì đơn sau đếm lượt trên dữ liệu cũ. */
    public function test_dat_don_khoa_ma_giam_gia_truoc_tien(): void
    {
        $this->coupon(['total_limit' => 1])->assertOk();
        $headers = $this->buyer('1');
        $first = null;
        DB::connection()->beforeStartingTransaction(function () use (&$first) { $first = ''; });
        DB::listen(function ($q) use (&$first) { $first = $first === '' ? $q->sql : $first; });
        $this->postJson('/v1/store/orders', ['ref' => 'don-khoa-ma', 'method' => 'cod', 'items' => [['product_id' => self::ITEM, 'quantity' => 2]], 'coupon' => 'tet2027',
            'receiver' => ['name' => 'Lan', 'phone' => '0912345001', 'address' => '1 Phố Huế']], $headers)->assertOk();
        $this->assertStringContainsString('store_coupons', $first);
        $this->assertStringContainsString('for update', $first);
    }

    public function test_hoan_tien_thi_thu_lai_qua_cam_on(): void
    {
        $this->shop(['thanks_discount' => 20000, 'thanks_min' => 100000])->assertOk();
        $code = $this->bought('1');
        $this->getJson('/v1/store/coupons', $this->buyer('1'))->assertJsonCount(1, 'items');
        $this->set($code, ['payment' => 'refunded']);
        $this->getJson('/v1/store/coupons', $this->buyer('1'))->assertJsonCount(0, 'items');
        $this->assertSame('done', StoreOrder::query()->where('code', $code)->value('status'));
    }

    public function test_ma_an_het_han_va_dang_tat(): void
    {
        $this->coupon(['code' => 'BIMAT', 'listed' => false, 'ends_on' => now()->format('Y-m-d')])->assertOk();
        $this->getJson('/v1/store/coupons')->assertExactJson(['items' => []]);
        $this->getJson('/v1/store/coupons/bimat')->assertOk()->assertJson(['code' => 'BIMAT', 'discount' => 30000]);
        $this->travel(1)->days();
        $this->assertApiError($this->getJson('/v1/store/coupons/BIMAT'), 404, 'COUPON_UNAVAILABLE');
        $this->travelBack();
        $this->coupon(['code' => 'TAT', 'active' => false])->assertOk();
        $this->assertApiError($this->getJson('/v1/store/coupons/TAT'), 404, 'COUPON_UNAVAILABLE');
        $this->getJson('/v1/store/coupons')->assertExactJson(['items' => []]);
        $this->travelBack();
    }

    public function test_ma_thay_cho_uu_dai_don_dau(): void
    {
        $this->shop(['first_discount' => 20000, 'first_min' => 100000])->assertOk();
        $this->coupon()->assertOk();
        $this->order('1', ['coupon' => 'TET2027'])->assertOk()->assertJsonPath('reward.discount', 30000)->assertJsonPath('total', 290000);
        $this->order('2')->assertOk()->assertJsonPath('reward.name', 'Ưu đãi đơn đầu tiên')->assertJsonPath('coupon', '');
    }

    public function test_qua_cam_on_chi_nguoi_do_dung_va_thu_lai_khi_tra_hang(): void
    {
        $this->assertApiError($this->shop(['thanks_discount' => 20000, 'thanks_min' => 20000]), 422, 'INVALID_INPUT');
        $this->shop(['thanks_discount' => 20000, 'thanks_min' => 100000, 'thanks_days' => null])->assertOk()->assertJsonPath('thanks_days', 30);
        $code = $this->order('1')->json('code');
        $this->getJson("/v1/store/orders/$code", $this->buyer('1'))->assertJsonPath('thanks', null);
        $this->set($code, ['status' => 'done']);
        $gift = $this->getJson("/v1/store/orders/$code", $this->buyer('1'))->assertJsonPath('thanks.discount', 20000)->assertJsonPath('thanks.mine', true)->json('thanks.code');
        $this->getJson('/v1/store/coupons', $this->buyer('1'))->assertJsonPath('items.0.code', $gift);
        $this->getJson('/v1/store/coupons', $this->buyer('2'))->assertJsonCount(0, 'items');
        $this->assertApiError($this->order('2', ['coupon' => $gift]), 409, 'COUPON_UNAVAILABLE');
        $this->getJson('/v1/admin/store/coupons', $this->admin)->assertJsonCount(0, 'items')->assertJsonPath('thanks', ['given' => 1, 'used' => 0]);

        $this->order('1', ['coupon' => $gift])->assertOk()->assertJsonPath('total', 300000);
        $this->getJson("/v1/store/orders/$code", $this->buyer('1'))->assertJsonPath('thanks', null);

        $other = $this->bought('3');
        $this->set($other, ['status' => 'canceled']);
        $this->getJson('/v1/store/coupons', $this->buyer('3'))->assertJsonCount(0, 'items');

        $late = $this->bought('4');
        $this->travel(31)->days();
        $this->getJson("/v1/store/orders/$late", $this->buyer('4'))->assertJsonPath('thanks', null);
    }

    private const WHEEL = ['wheel_on' => true, 'wheel_budget' => 1000000, 'wheel_days' => 10, 'wheel_prizes' => [['discount' => 10000, 'min_goods' => 100000, 'rate' => 70], ['discount' => 50000, 'min_goods' => 200000, 'rate' => 30]]];

    private function spin(string $buyer, string $code)
    {
        return $this->postJson("/v1/store/orders/$code/spin", [], $this->buyer($buyer));
    }

    public function test_vong_quay_cai_dat_phai_dung(): void
    {
        $this->getJson('/v1/store')->assertJsonPath('wheel', null);
        $prizes = self::WHEEL['wheel_prizes'];
        foreach ([['wheel_prizes' => [$prizes[0]]], ['wheel_prizes' => [$prizes[0], ['rate' => 20] + $prizes[1]]], ['wheel_prizes' => [$prizes[0], ['min_goods' => 50000] + $prizes[1]]],
            ['wheel_prizes' => [$prizes[0], ['discount' => 10000] + $prizes[1]]], ['wheel_budget' => 40000], ['wheel_budget' => null]] as $wrong) {
            $this->assertApiError($this->shop($wrong + self::WHEEL), 422, 'INVALID_INPUT');
        }
        $this->shop(self::WHEEL)->assertOk();
        $this->getJson('/v1/store')->assertJsonPath('wheel', ['prizes' => $prizes, 'days' => 10]);
        $this->shop(['wheel_on' => false])->assertOk()->assertJsonPath('wheel_prizes', $prizes);
        $this->getJson('/v1/store')->assertJsonPath('wheel', null);
    }

    public function test_vong_quay_moi_don_mot_luot_va_thay_qua_cam_on(): void
    {
        $this->shop(self::WHEEL + ['thanks_discount' => 20000, 'thanks_min' => 100000])->assertOk();
        $code = $this->order('1')->json('code');
        $this->assertApiError($this->spin('1', $code), 409, 'WHEEL_UNAVAILABLE');
        $this->set($code, ['status' => 'done']);
        $this->getJson('/v1/store/wheel', $this->buyer('1'))->assertExactJson(['orders' => [$code]]);
        $this->getJson("/v1/store/orders/$code", $this->buyer('1'))->assertJson(['spin' => true, 'thanks' => null]);
        $this->assertApiError($this->spin('2', $code), 404, 'NOT_FOUND');
        $this->getJson('/v1/store/wheel', $this->buyer('2'))->assertExactJson(['orders' => []]);

        $won = $this->spin('1', $code)->assertOk()->assertJson(['name' => 'Quà vòng quay', 'mine' => true])->json();
        $this->assertContains($won['discount'], [10000, 50000]);
        $this->spin('1', $code)->assertOk()->assertExactJson($won);     // mất mạng gửi lại: đúng mã đó
        $this->assertSame([1, 1], [DB::table('store_spins')->count(), DB::table('store_coupons')->count()]);
        $this->getJson('/v1/store/wheel', $this->buyer('1'))->assertExactJson(['orders' => []]);
        $this->getJson("/v1/store/orders/$code", $this->buyer('1'))->assertJson(['spin' => false, 'thanks' => ['code' => $won['code']]]);
        $this->order('1', ['coupon' => $won['code']])->assertOk()->assertJsonPath('reward.discount', $won['discount']);
        $this->getJson('/v1/admin/store/coupons', $this->admin)->assertJsonPath('thanks', ['given' => 0, 'used' => 0])
            ->assertJsonPath('wheel', ['given' => 1, 'used' => 1, 'spent' => $won['discount'], 'budget' => 1000000, 'on' => true, 'open' => true]);

        // Trả hàng thì thu lại mã và không quay lại được. Quá hạn cũng không quay được
        $back = $this->bought('3');
        $this->spin('3', $back)->assertOk();
        $this->set($back, ['status' => 'canceled']);
        $this->getJson('/v1/store/coupons', $this->buyer('3'))->assertJsonCount(0, 'items');
        $this->assertApiError($this->spin('3', $back), 409, 'WHEEL_UNAVAILABLE');
        $late = $this->bought('4');
        $this->travel(15)->days();
        $this->assertApiError($this->spin('4', $late), 409, 'WHEEL_UNAVAILABLE');
    }

    public function test_vong_quay_het_muc_chi_thi_dong(): void
    {
        $this->shop(['wheel_budget' => 100000] + self::WHEEL + ['thanks_discount' => 20000, 'thanks_min' => 100000])->assertOk();
        $codes = [$this->bought('1'), $this->bought('2')];
        DB::table('store_spins')->insert(['order_id' => 9999, 'discount' => 60000, 'created_at' => now()]);
        $this->getJson('/v1/store')->assertJsonPath('wheel', null);
        $this->getJson('/v1/store/wheel', $this->buyer('1'))->assertExactJson(['orders' => []]);
        $this->spin('1', $codes[0])->assertOk()->assertJson(['name' => 'Quà cảm ơn mua lại', 'discount' => 20000]);     // vẫn có quà cảm ơn
        $this->shop(['wheel_budget' => 100000] + self::WHEEL)->assertOk();
        $this->shop(['thanks_discount' => null])->assertOk();
        $this->assertApiError($this->spin('2', $codes[1]), 409, 'WHEEL_UNAVAILABLE');
        DB::table('store_spins')->where('order_id', 9999)->update(['created_at' => now()->subMonth()->startOfMonth()]);
        $this->spin('2', $codes[1])->assertOk()->assertJson(['name' => 'Quà vòng quay']);
    }

    public function test_vong_quay_dung_ti_le(): void
    {
        $draw = new \ReflectionMethod(\App\Services\StoreWheel::class, 'draw');
        $won = array_count_values(array_map(fn () => $draw->invoke(null, self::WHEEL['wheel_prizes'])['discount'], range(1, 5000)));
        $this->assertEqualsWithDelta(3500, $won[10000], 250);      // lệch quá 7 lần độ lệch chuẩn thì chắc chắn sai
        $this->assertSame(5000, array_sum($won));
    }

    public function test_gioi_thieu_ban_be_cong_diem_ca_hai(): void
    {
        $this->shop(['referral_points' => 50, 'referral_min' => 200000])->assertOk();
        $this->getJson('/v1/store')->assertJsonPath('referral', ['points' => 50, 'min_goods' => 200000]);
        $this->getJson('/v1/store/referral', $this->buyer('1'))->assertExactJson(['code' => '', 'joined' => 0, 'waiting' => 0, 'earned' => 0]);
        $this->bought('1');
        $code = $this->getJson('/v1/store/referral', $this->buyer('1'))->json('code');
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{8}$/', $code);
        $this->getJson('/v1/store/referral', $this->buyer('1'))->assertJsonPath('code', $code);

        // Không tính: tự giới thiệu, cùng số điện thoại, đơn nhỏ, mã sai. Đơn vẫn đặt được
        $same = ['name' => 'Lan', 'phone' => '0912345001', 'address' => 'HN'];
        foreach ([['1', []], ['2', ['receiver' => $same]], ['3', ['items' => [['product_id' => self::ITEM, 'quantity' => 1]]]], ['4', ['referral' => 'SAIMA']]] as [$who, $with]) {
            $this->order($who, $with + ['referral' => $code])->assertOk()->assertJsonPath('referral_points', 0);
        }

        $friend = $this->order('5', ['referral' => strtolower($code)])->assertOk()->assertJson(['referral_points' => 50, 'points' => 80])->json('code');
        $this->getJson('/v1/store/referral', $this->buyer('1'))->assertJson(['joined' => 0, 'waiting' => 1, 'earned' => 0]);
        $this->assertSame([30, 0], [$this->points('1')['points'], $this->points('5')['points']]);
        $this->set($friend, ['status' => 'done']);
        $this->set($friend, ['payment' => 'paid']);
        $this->assertSame([80, 80], [$this->points('1')['points'], $this->points('5')['points']]);
        $this->getJson('/v1/store/referral', $this->buyer('1'))->assertJson(['joined' => 1, 'waiting' => 0, 'earned' => 50]);
        $customers = $this->getJson('/v1/admin/store/customers', $this->admin)->json('items');
        $this->assertSame(80, collect($customers)->firstWhere('buyer', '1')['points']);
        $this->order('5', ['referral' => $code])->assertOk()->assertJsonPath('referral_points', 0);     // chỉ đơn đầu tiên

        // Bạn trả hàng thì cả hai mất điểm này
        $this->set($friend, ['status' => 'canceled']);
        $this->assertSame([30, 0], [$this->points('1')['points'], $this->points('5')['points']]);
        $this->assertStringNotContainsString('0912', (string) DB::table('store_order_events')->pluck('text')->implode(' '));
    }

    public function test_hang_thanh_vien_cong_them_diem(): void
    {
        $this->assertNull($this->points('1')['tier']);
        $this->assertApiError($this->shop(['silver_from' => 300000]), 422, 'INVALID_INPUT');
        $this->assertApiError($this->shop(['silver_from' => 300000, 'silver_bonus' => 20, 'gold_from' => 200000, 'gold_bonus' => 50]), 422, 'INVALID_INPUT');
        $this->shop(['silver_from' => 300000, 'silver_bonus' => 20, 'gold_from' => 600000, 'gold_bonus' => 50])->assertOk();
        $this->assertSame(['spent' => 0, 'current' => '', 'levels' => [['name' => 'Bạc', 'from' => 300000, 'bonus' => 20], ['name' => 'Vàng', 'from' => 600000, 'bonus' => 50]]], $this->points('1')['tier']);
        $first = $this->bought('1');
        $this->assertSame(['300000', 'Bạc'], [(string) $this->points('1')['tier']['spent'], $this->points('1')['tier']['current']]);
        $this->order('1')->assertJsonPath('points', 36);
        $this->bought('1');
        $this->order('1')->assertJsonPath('points', 45);
        $this->set($first, ['status' => 'canceled']);
        $this->assertSame('Bạc', $this->points('1')['tier']['current'], 'Trả hàng thì tiền đơn đó không tính nữa');
    }

    public function test_so_da_ban_va_so_con_lai(): void
    {
        $this->order('1')->assertOk();
        $this->bought('2');
        $this->set($this->bought('3'), ['status' => 'canceled']);
        $this->getJson('/v1/store/products/'.self::ITEM)->assertJson(['sold' => 2, 'left' => null]);
        $this->putJson('/v1/admin/products/'.self::ITEM.'/retail', ['price' => 150000, 'stock' => 3], $this->admin)->assertOk();
        $this->getJson('/v1/store/products')->assertJsonPath('items.0.left', 3);
        $this->shop(['low_stock' => 2])->assertOk();
        $this->getJson('/v1/store/products')->assertJsonPath('items.0.left', null);
    }

    public function test_xoa_du_lieu_khach_xoa_ca_ma_va_gioi_thieu(): void
    {
        $this->shop(['referral_points' => 50, 'thanks_discount' => 20000, 'thanks_min' => 100000])->assertOk();
        $this->bought('1');
        $code = $this->getJson('/v1/store/referral', $this->buyer('1'))->json('code');
        $this->bought('2', ['referral' => $code]);
        StoreErasure::request('1', 'chu');
        $this->assertSame(0, DB::table('store_referrals')->count());
        $this->assertSame(['2'], DB::table('store_coupons')->pluck('buyer')->all());
        $this->assertSame(0, StoreOrder::query()->where('referrer', '1')->orWhere('buyer', '1')->count());
        $this->assertSame(80, $this->points('2')['points'], 'Bạn được giới thiệu vẫn giữ điểm');
        $this->order('3', ['referral' => $code])->assertOk()->assertJsonPath('referral_points', 0);
    }
}
