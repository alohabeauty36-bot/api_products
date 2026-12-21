<?php

namespace Tests\Feature;

use App\Models\Account;
use Tests\TestCase;

/** Khai shop theo gói và báo lượt đăng. */
class ShopPostTest extends TestCase
{
    private function shop(string $key, string $name = ''): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/v1/shops', ['key' => $key, 'name' => $name]);
    }

    public function test_goi_thuong_chi_dang_duoc_so_shop_cua_goi(): void
    {
        $this->account();
        $this->withToken($this->login()->json('token'));
        foreach (['111', '222', '333'] as $i => $key) {
            $this->shop($key, "Shop $key")->assertOk()->assertJson(['used' => $i + 1, 'max_shops' => 3, 'shop' => ['key' => $key, 'name' => "Shop $key"]]);
        }
        $this->shop('111')->assertOk()->assertJsonPath('shop.name', 'Shop 111');      // khai lại shop cũ: được, giữ tên
        $res = $this->shop('444', 'Shop mới');
        $this->assertApiError($res, 409, 'SHOP_LIMIT');
        $this->assertStringContainsString('Shop 111, Shop 222, Shop 333', $res->json('error.message'));
        $this->assertDatabaseMissing('shops', ['shop_key' => '444']);
        $this->assertDatabaseMissing('shops', ['name' => 'Shop 111']);                 // tên shop lưu dạng mã hóa
    }

    public function test_shop_tinh_chung_moi_may_va_ha_goi_thi_chan_shop_dung_sau(): void
    {
        $account = $this->account(with: ['max_devices' => 2]);
        $first = $this->login(device: 'may-1')->json('token');
        $second = $this->login(device: 'may-2')->json('token');
        $this->withToken($first);
        $this->shop('111')->assertOk();
        $this->shop('222')->assertOk();
        $this->withToken($second);
        $this->shop('333')->assertOk();
        $this->assertApiError($this->shop('444'), 409, 'SHOP_LIMIT');

        $account->update(['max_shops' => 2]);
        $this->shop('111')->assertOk();
        $this->assertApiError($this->shop('333'), 409, 'SHOP_LIMIT');

        $account->update(['plan' => 'vip', 'max_shops' => null]);
        $this->shop('444')->assertOk()->assertJson(['used' => 4, 'max_shops' => null]);
    }

    public function test_quan_tri_xoa_shop_de_khach_doi_shop(): void
    {
        $account = $this->account(with: ['max_shops' => 1]);
        $token = $this->login()->json('token');
        $this->withToken($token);
        $this->shop('111', 'Shop cũ')->assertOk();
        $this->assertApiError($this->shop('222'), 409, 'SHOP_LIMIT');

        $detail = $this->withHeaders($this->adminHeaders())->getJson("/v1/admin/accounts/$account->id")->assertOk();
        $this->assertSame([['key' => '111', 'name' => 'Shop cũ', 'allowed' => true]], array_map(fn ($s) => array_intersect_key($s, array_flip(['key', 'name', 'allowed'])), $detail->json('shops')));
        $this->assertSame('MAY--1', $detail->json('shops.0.device'));
        $this->assertSame(0, $detail->json('shops.0.posted'));
        $this->deleteJson("/v1/admin/accounts/$account->id/shops/".$detail->json('shops.0.id'))->assertNoContent();

        $this->withToken($token)->withHeaders(['Authorization' => "Bearer $token"]);
        $this->shop('222')->assertOk();
    }

    public function test_khai_shop_can_chu_ky_va_ma_hop_le(): void
    {
        $this->account();
        $token = $this->login()->json('token');
        $this->assertApiError($this->withToken($token)->postJson('/v1/shops', ['key' => 'có dấu']), 422, 'INVALID_INPUT');
        $this->sign = false;
        $this->withToken($token)->postJson('/v1/shops', ['key' => '111'])->assertStatus(426);
    }

    public function test_bao_luot_dang_khong_trung_va_doc_chung_moi_may(): void
    {
        $this->account(with: ['max_devices' => 2]);
        $first = $this->login(device: 'may-1')->json('token');
        $post = fn (string $ref, string $status = 'posted', ?string $product = 'tra-hoa-cuc') => ['ref' => $ref, 'shop' => '111',
            'product_id' => $product, 'name' => 'Trà hoa cúc', 'status' => $status, 'message' => '', 'ago' => 60];
        $this->withToken($first)->postJson('/v1/posts', ['posts' => [$post('1'), $post('2', 'exists'), $post('3', 'failed'), $post('4', 'posted', null)]])
            ->assertOk()->assertJson(['saved' => 4]);
        $this->withToken($first)->postJson('/v1/posts', ['posts' => [$post('1'), $post('5')]])->assertOk()->assertJson(['saved' => 1]);

        $second = $this->login(device: 'may-2')->json('token');
        $this->withToken($second)->postJson('/v1/posts', ['posts' => [$post('1')]])->assertOk()->assertJson(['saved' => 1]);   // máy khác, cùng mã lượt
        $res = $this->withToken($second)->getJson('/v1/posts?since=0')->assertOk();
        $this->assertSame(['posted', 'exists', 'posted', 'posted', 'posted'], array_column($res->json('items'), 'status'));
        $this->assertFalse($res->json('more'));
        $next = $res->json('next');
        $this->assertSame([], $this->withToken($second)->getJson("/v1/posts?since=$next")->json('items'));

        // Khách khác không thấy
        $this->account('khac');
        $this->assertSame([], $this->withToken($this->login('khac', 'may-3')->json('token'))->getJson('/v1/posts?since=0')->json('items'));
    }

    public function test_bao_luot_dang_sai_du_lieu(): void
    {
        $this->account();
        $this->withToken($this->login()->json('token'));
        $this->assertApiError($this->postJson('/v1/posts', ['posts' => [['ref' => '1', 'status' => 'xong', 'ago' => 0]]]), 422, 'INVALID_INPUT');
        $this->assertApiError($this->postJson('/v1/posts', ['posts' => array_fill(0, 51, ['ref' => '1', 'status' => 'posted', 'ago' => 0])]), 422, 'INVALID_INPUT');
    }

    public function test_tong_hop_luot_dang_cho_quan_tri(): void
    {
        $this->product();
        $an = $this->account('an');
        $this->account('binh');       // còn hạn mà không đăng
        $this->account('cu', with: ['expires_at' => now()->subDay()]);
        $this->withToken($this->login('an')->json('token'))->postJson('/v1/posts', ['posts' => [
            ['ref' => '1', 'shop' => '111', 'product_id' => 'tra-hoa-cuc', 'name' => 'Trà', 'status' => 'posted', 'ago' => 10],
            ['ref' => '2', 'shop' => '222', 'product_id' => 'tra-hoa-cuc', 'name' => 'Trà', 'status' => 'posted', 'ago' => 10],
            ['ref' => '3', 'shop' => '222', 'product_id' => null, 'name' => 'Riêng', 'status' => 'failed', 'message' => 'Lỗi ảnh', 'ago' => 10]]])->assertOk();

        $admin = $this->adminHeaders();
        $s = $this->withHeaders($admin)->getJson('/v1/admin/posts/summary?days=7')->assertOk();
        $s->assertJson(['counts' => ['posted' => 2, 'failed' => 1, 'accounts' => 1, 'shops' => 2],
            'products' => [['product_id' => 'tra-hoa-cuc', 'name' => 'Trà hoa cúc số 0', 'posted' => 2, 'accounts' => 1, 'shops' => 2]],
            'accounts' => [['username' => 'an', 'posted' => 2, 'shops' => 2]]]);
        $this->assertSame(['binh'], array_column($s->json('idle'), 'username'));

        $list = $this->withHeaders($admin)->getJson("/v1/admin/posts?account=$an->id&status=failed")->assertOk();
        $list->assertJson(['total' => 1, 'counts' => ['total' => 3, 'posted' => 2, 'failed' => 1], 'items' => [['name' => 'Riêng', 'message' => 'Lỗi ảnh', 'username' => 'an']]]);
        $this->assertSame(1, $this->withHeaders($admin)->getJson('/v1/admin/posts?q=riêng')->json('total'));
        $this->assertSame(3, $this->withHeaders($admin)->getJson('/v1/admin/posts?q=an')->json('total'));
    }

    public function test_anh_kho_chi_dua_cho_shop_duoc_dang(): void
    {
        $this->product();
        $account = $this->account(with: ['max_shops' => 1]);
        $this->withToken($this->login()->json('token'));
        $this->getJson('/v1/products/tra-hoa-cuc/media')->assertOk();                  // chưa bật: app cũ vẫn lấy được
        $this->assertApiError($this->getJson('/v1/products/tra-hoa-cuc/media?shop=111'), 409, 'SHOP_UNKNOWN');
        $this->shop('111')->assertOk();
        $this->getJson('/v1/products/tra-hoa-cuc/media?shop=111')->assertOk()->assertJsonCount(8, 'images');
        $account->shops()->create(['shop_key' => '222', 'first_seen' => now()->addMinute(), 'last_seen' => now()]);
        $this->assertApiError($this->getJson('/v1/products/tra-hoa-cuc/media?shop=222'), 409, 'SHOP_LIMIT');

        $this->withHeaders($this->adminHeaders())->putJson('/v1/admin/security', ['require_shop' => true])->assertOk()
            ->assertJsonPath('settings.require_shop', true);
        $this->withHeaders(['Authorization' => 'Bearer '.$this->login()->json('token')]);
        $this->assertApiError($this->getJson('/v1/products/tra-hoa-cuc/media'), 409, 'SHOP_REQUIRED');
        $this->getJson('/v1/products/tra-hoa-cuc/media?shop=111')->assertOk();
    }

    public function test_quan_tri_thay_luot_dang_theo_san_pham(): void
    {
        $this->product();
        $this->product('tra-gung');
        $this->account();
        $this->withToken($this->login()->json('token'))->postJson('/v1/posts', ['posts' => [
            ['ref' => '1', 'shop' => '111', 'product_id' => 'tra-hoa-cuc', 'name' => 'Trà', 'status' => 'posted', 'ago' => 10],
            ['ref' => '2', 'shop' => '222', 'product_id' => 'tra-hoa-cuc', 'name' => 'Trà', 'status' => 'posted', 'ago' => 10],
            ['ref' => '3', 'shop' => '222', 'product_id' => 'tra-gung', 'name' => 'Gừng', 'status' => 'failed', 'ago' => 10]]])->assertOk();
        $admin = $this->adminHeaders();
        $items = collect($this->withHeaders($admin)->getJson('/v1/admin/products')->assertOk()->json('items'))->pluck('posted_30d', 'id')->all();
        $this->assertSame(['tra-gung' => 0, 'tra-hoa-cuc' => 2], $items);
        $account = \App\Models\Account::query()->firstWhere('username', 'thuong');
        $account->shops()->create(['shop_key' => '222', 'first_seen' => now(), 'last_seen' => now()]);
        $account->shops()->create(['shop_key' => '111', 'first_seen' => now()->addSecond(), 'last_seen' => now()]);
        $this->assertSame(['222' => 1, '111' => 1], collect($this->getJson("/v1/admin/accounts/$account->id")->json('shops'))->pluck('posted', 'key')->all());
        $this->getJson('/v1/admin/posts?product=tra-gung')->assertJson(['total' => 1, 'counts' => ['total' => 1, 'failed' => 1, 'posted' => 0]]);
    }
}
