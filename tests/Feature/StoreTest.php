<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Services\Store;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Bán lẻ trên Zalo Mini App. */
class StoreTest extends TestCase
{
    private const PAY = 'https://payment-mini.zalo.me/api/transaction';

    private string $extra = '';

    private function shop(array $with = []): array
    {
        return $this->putJson('/v1/admin/store/settings', array_merge(['enabled' => true, 'sandbox' => false, 'name' => 'Trà Mộc Tâm', 'phone' => '0900000001',
            'shipping_fee' => 20000, 'bank_bin' => '970436', 'account_no' => '99887766', 'account_name' => 'Nguyễn Văn Trà', 'app_id' => '123456789',
            'app_secret' => 'bi-mat-app', 'private_key' => 'khoa-rieng'], $with), $this->adminHeaders())->assertOk()->json();
    }

    private function onSale(string $id = 'tra-hoa-cuc', int $stock = 10): Product
    {
        $p = $this->product($id);
        $p->contents()->where('position', 0)->update(['name' => 'Trà {hoa {cúc|lài}|sen} 30 gói', 'description' => "Dòng 1\n{Ngon|Thơm}"]);
        $this->putJson("/v1/admin/products/$id/retail", ['price' => 150000, 'stock' => $stock], $this->adminHeaders())->assertOk()->assertJsonPath('retail.stock', $stock);

        return $p;
    }

    private function buyer(string $zalo = '111'): array
    {
        Http::fake(['graph.zalo.me/*' => fn (Request $r) => Http::response($r->hasHeader('appsecret_proof', hash_hmac('sha256', $r->header('access_token')[0], 'bi-mat-app'))
            ? ['id' => $r->header('access_token')[0], 'error' => 0] : ['error' => 452]),
            self::PAY.'/get-status*' => fn () => Http::response(['err' => 0, 'data' => ['amount' => 320000, 'extradata' => rawurlencode($this->extra)]]),
            self::PAY.'/*' => Http::response(['err' => 0])]);

        return ['Authorization' => 'Bearer '.$this->postJson('/v1/store/login', ['access_token' => $zalo])->assertOk()->json('token')];
    }

    private function order(array $headers, array $with = [])
    {
        return $this->postJson('/v1/store/orders', array_merge(['ref' => 'don-so-001', 'method' => 'bank', 'items' => [['product_id' => 'tra-hoa-cuc', 'quantity' => 2, 'price' => 1]],
            'receiver' => ['name' => 'Chị Lan', 'phone' => '0912345678', 'address' => '1 Phố Huế, Hà Nội'], 'note' => ''], $with), $headers);
    }

    private function stock(): int
    {
        return (int) DB::table('store_products')->value('stock');
    }

    public function test_cai_dat_cua_hang_khong_lo_khoa_va_du_thong_tin_moi_mo_duoc(): void
    {
        $this->assertApiError($this->getJson('/v1/store'), 503, 'STORE_CLOSED');
        $bad = $this->putJson('/v1/admin/store/settings', ['enabled' => true, 'sandbox' => false, 'name' => 'Trà'], $this->adminHeaders());
        $this->assertApiError($bad, 422, 'INVALID_INPUT');
        $this->assertStringContainsString('Private Key', $bad->json('error.message'));
        $s = $this->shop();
        $this->assertTrue($s['has_app_secret'] && $s['has_private_key']);
        $this->assertStringNotContainsString('khoa-rieng', json_encode($s).DB::table('settings')->where('name', 'store_json')->value('value'));
        $this->shop(['app_secret' => null, 'private_key' => null]);
        $this->assertSame('khoa-rieng', Store::config()['private_key'], 'Bỏ trống ô khóa là giữ khóa cũ');
        $this->getJson('/v1/store')->assertExactJson(['name' => 'Trà Mộc Tâm', 'phone' => '0900000001', 'shipping_fee' => 20000]);
    }

    public function test_xem_san_pham_khong_can_dang_nhap(): void
    {
        $this->shop();
        $this->onSale();
        $this->product('khong-ban-le');
        $version = Product::libraryVersion();
        $list = $this->getJson('/v1/store/products')->assertOk()->json('items');
        $this->assertCount(1, $list);
        $this->assertSame(['Trà hoa cúc 30 gói', 150000, true], [$list[0]['name'], $list[0]['price'], $list[0]['in_stock']]);
        $detail = $this->getJson('/v1/store/products/tra-hoa-cuc')->assertOk()->assertJsonPath('description', "Dòng 1\nNgon")->assertJsonPath('ingredients', '');
        $this->assertCount(28, $detail->json('images'));
        $this->assertApiError($this->getJson('/v1/store/products/khong-ban-le'), 404, 'NOT_FOUND');
        $this->order($this->buyer())->assertOk();
        $this->assertSame($version, Product::libraryVersion(), 'Bán lẻ không làm app báo kho có sản phẩm mới');
        $this->assertSame('https://drive.google.com/thumbnail?id=1AbCdEfGhIjK&sz=w800', \App\Services\MediaLink::imageUrl('https://drive.google.com/file/d/1AbCdEfGhIjK/view'));
    }

    public function test_dat_hang_may_chu_tinh_tien_va_gui_lai_khong_thanh_hai_don(): void
    {
        $this->shop();
        $this->onSale();
        $me = $this->buyer();
        $this->assertApiError($this->order([]), 401, 'TOKEN_INVALID');
        $o = $this->order($me)->assertOk()->assertJson(['status' => 'new', 'payment' => 'unpaid', 'method' => 'bank', 'total' => 320000])->json();
        $this->assertSame($o['code'], $this->order($me)->json('code'));
        $this->assertSame(8, $this->stock());
        $this->assertSame(['Vietcombank', '99887766', 'NGUYEN VAN TRA', $o['code']], [$o['bank']['bank'], $o['bank']['account_no'], $o['bank']['account_name'], $o['bank']['content']]);
        $c = $o['checkout'];
        $line = "amount=320000&desc=Đơn hàng {$o['code']}&extradata={\"order\":\"{$o['code']}\"}&item=[{\"id\":\"tra-hoa-cuc\",\"quantity\":2,\"amount\":300000}]&method={\"id\":\"BANK\",\"isCustom\":false}";
        $this->assertSame(hash_hmac('sha256', $line, 'khoa-rieng'), $c['mac']);
        $this->assertStringNotContainsString('Lan', DB::table('store_orders')->value('name'));
        // Đơn chỉ chủ đơn xem được
        $this->getJson("/v1/store/orders/{$o['code']}", $me)->assertOk();
        $this->assertCount(1, $this->getJson('/v1/store/orders', $me)->json('items'));
        $other = $this->buyer('222');
        $this->assertApiError($this->getJson("/v1/store/orders/{$o['code']}", $other), 404, 'NOT_FOUND');
        $this->assertSame([], $this->getJson('/v1/store/orders', $other)->json('items'));
        // Phiên người mua không vào được API của app và trang quản trị
        $this->assertApiError($this->getJson('/v1/me', $me), 401, 'TOKEN_INVALID');
        $this->assertApiError($this->getJson('/v1/admin/accounts', $me), 401, 'TOKEN_INVALID');
        $this->travel(8)->days();
        $this->assertApiError($this->getJson('/v1/store/orders', $me), 401, 'TOKEN_INVALID');
    }

    public function test_het_hang_va_dat_qua_nhieu_don(): void
    {
        $this->shop();
        $this->onSale('tra-hoa-cuc', 5);
        $me = $this->buyer();
        $this->assertApiError($this->order($me, ['items' => [['product_id' => 'tra-hoa-cuc', 'quantity' => 6]]])->assertJsonPath('error.product_id', 'tra-hoa-cuc'), 409, 'OUT_OF_STOCK');
        $this->assertApiError($this->order($me, ['items' => [['product_id' => 'khong-co', 'quantity' => 1]]]), 409, 'OUT_OF_STOCK');
        // Một sản phẩm hết thì sản phẩm khác trong đơn không bị trừ kho
        $this->assertApiError($this->order($me, ['items' => [['product_id' => 'tra-hoa-cuc', 'quantity' => 1], ['product_id' => 'z', 'quantity' => 1]]]), 409, 'OUT_OF_STOCK');
        $this->assertSame(5, $this->stock());
        $this->assertApiError($this->order($me, ['receiver' => ['name' => 'Lan', 'phone' => '123', 'address' => 'HN']]), 422, 'INVALID_INPUT');
        foreach (range(1, 5) as $i) {
            $this->order($me, ['ref' => "don-so-10$i", 'items' => [['product_id' => 'tra-hoa-cuc', 'quantity' => 1]]])->assertOk();
        }
        $this->assertSame(0, $this->stock());
        $this->assertApiError($this->order($me, ['ref' => 'don-so-200']), 409, 'TOO_MANY_ORDERS');
    }

    public function test_zalo_bao_va_nhan_vien_xac_nhan_tien(): void
    {
        $this->shop();
        $this->onSale();
        $me = $this->buyer();
        $code = $this->order($me)->json('code');
        $id = (int) substr($code, 2);
        $this->extra = json_encode(['order' => $code]);
        $data = ['appId' => '123456789', 'orderId' => 'z-77', 'method' => 'BANK'];
        $this->postJson('/v1/store/zalo/notify', ['data' => $data, 'mac' => 'sai'])->assertOk()->assertJsonPath('returnCode', -1);
        $this->assertNotNull($this->getJson("/v1/store/orders/$code", $me)->json('checkout'));
        $mac = hash_hmac('sha256', 'appId=123456789&orderId=z-77&method=BANK', 'khoa-rieng');
        $this->postJson('/v1/store/zalo/notify', ['data' => $data, 'mac' => $mac])->assertOk()->assertJsonPath('returnCode', 1);
        $o = $this->getJson("/v1/store/orders/$code", $me)->json();
        $this->assertNull($o['checkout']);
        $this->assertNotNull($o['bank']);

        $admin = $this->adminHeaders();
        $this->getJson('/v1/admin/store/orders?status=new', $admin)->assertJsonPath('counts.new', 1)->assertJsonPath('items.0.receiver.name', 'Chị Lan')->assertJsonPath('items.0.zalo_done', true);
        $this->assertCount(1, $this->getJson("/v1/admin/store/orders?q=$code", $admin)->json('items'));
        $this->patchJson("/v1/admin/store/orders/$id", ['payment' => 'paid'], $admin)->assertOk()->assertJson(['payment' => 'paid', 'warning' => '']);
        Http::assertSent(fn (Request $r) => $r->url() === self::PAY.'/123456789/bank-callback-payment' && $r['orderId'] === 'z-77' && $r['resultCode'] === 1
            && $r['mac'] === hash_hmac('sha256', 'appId=123456789&orderId=z-77&resultCode=1&privateKey=khoa-rieng', 'khoa-rieng'));
        $this->getJson("/v1/store/orders/$code", $me)->assertJson(['payment' => 'paid', 'bank' => null]);
        $this->patchJson("/v1/admin/store/orders/$id", ['status' => 'confirmed'], $admin)->assertJsonPath('status', 'confirmed');
    }

    public function test_huy_don_tra_hang_ve_kho_mot_lan(): void
    {
        $this->shop();
        $this->onSale();
        $id = (int) substr($this->order($this->buyer(), ['method' => 'cod'])->assertJsonPath('bank', null)->json('code'), 2);
        $admin = $this->adminHeaders();
        $this->assertStringContainsString('chưa báo được cho Zalo', $this->patchJson("/v1/admin/store/orders/$id", ['status' => 'canceled'], $admin)->json('warning'));
        $this->assertSame(10, $this->stock());
        $this->patchJson("/v1/admin/store/orders/$id", ['status' => 'canceled'], $admin)->assertOk();
        $this->assertSame(10, $this->stock());
        $this->assertApiError($this->patchJson("/v1/admin/store/orders/$id", ['status' => 'new'], $admin), 422, 'INVALID_INPUT');
        $this->assertApiError($this->patchJson("/v1/admin/store/orders/$id", ['payment' => 'paid'], $admin), 422, 'INVALID_INPUT');
        $this->assertApiError($this->patchJson("/v1/admin/store/orders/$id", ['payment' => 'refunded'], $admin), 422, 'INVALID_INPUT');
    }

    public function test_chi_mini_app_goi_duoc_phan_ban_le_tu_trinh_duyet(): void
    {
        $ask = fn (string $uri, string $origin) => $this->call('OPTIONS', $uri, server: ['HTTP_ORIGIN' => $origin, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST'])->headers->get('Access-Control-Allow-Origin');
        $this->assertSame('https://h5.zdn.vn', $ask('/v1/store/orders', 'https://h5.zdn.vn'));
        $this->assertNull($ask('/v1/store/orders', 'https://la.vn'));
        $this->assertNull($ask('/v1/admin/accounts', 'https://h5.zdn.vn'));
    }
}
