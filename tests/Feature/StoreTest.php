<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StoreOrder;
use App\Services\Store;
use App\Services\StoreSite;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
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

    private function id(string $code): int
    {
        return (int) DB::table('store_orders')->where('code', $code)->value('id');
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
        $this->getJson('/v1/admin/settings', $this->adminHeaders())->assertOk()->assertJsonMissingPath('store_json');
        $this->shop(['app_secret' => null, 'private_key' => null]);
        $this->assertSame('khoa-rieng', Store::config()['private_key'], 'Bỏ trống ô khóa là giữ khóa cũ');
        $this->getJson('/v1/store')->assertExactJson(['logo' => '', 'name' => 'Trà Mộc Tâm', 'phone' => '0900000001', 'shipping_fee' => 20000, 'free_ship_from' => 0, 'shipping_zones' => [], 'first_order' => null, 'referral' => null, 'wheel' => null, 'offers' => true, 'point_spend' => 0, 'web' => StoreSite::show(Store::config())]);
    }

    public function test_doi_logo_cua_hang(): void
    {
        $this->shop(['logo' => 'https://drive.google.com/open?id=1LogoMocTam']);
        $thumb = 'https://drive.google.com/thumbnail?id=1LogoMocTam&sz=w400';
        $this->getJson('/v1/store')->assertOk()->assertJsonPath('logo', $thumb);
        $this->assertSame($thumb, $this->shop()['logo_preview'], 'Lưu mà không gửi logo thì giữ logo cũ');
        $bad = $this->putJson('/v1/admin/store/settings', ['enabled' => true, 'sandbox' => false, 'logo' => 'http://a.vn/logo.png'], $this->adminHeaders());
        $this->assertApiError($bad, 422, 'INVALID_INPUT');
        $this->assertStringContainsString('https://', $bad->json('error.fields.logo.0'));
        $this->getJson('/v1/store')->assertJsonPath('logo', $thumb);
        $this->shop(['logo' => null]);
        $this->getJson('/v1/store')->assertOk()->assertJsonPath('logo', '');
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

    /** Combo như trên Shopee: 1 hộp 55.000đ, 2 hộp 99.000đ, 3 hộp 145.000đ. */
    private function combo(array $variants = [], array $with = [])
    {
        return $this->putJson('/v1/admin/products/tra-hoa-cuc/retail', $with + ['variant_name' => 'Combo', 'sale_until' => now()->addDays(2)->toDateString(), 'variants' => $variants ?: [
            ['name' => '1 Hộp', 'price' => 89000, 'sale_price' => 55000, 'stock' => 10], ['name' => '2 Hộp', 'price' => 178000, 'sale_price' => 99000, 'stock' => 4],
            ['name' => '3 Hộp', 'price' => 267000, 'sale_price' => null, 'stock' => 2]]], $this->adminHeaders());
    }

    public function test_combo_xem_gia_dat_hang_va_huy_don(): void
    {
        $this->shop(['low_stock' => 1]);
        $this->onSale();
        $admin = $this->adminHeaders();
        $retail = $this->combo()->assertOk()->assertJsonPath('retail.stock', 16)->assertJsonPath('retail.on_sale', true)->json('retail');
        [$one, $two, $three] = array_column($retail['variants'], 'id');
        $this->getJson('/v1/store/products')->assertJson(['items' => [['id' => 'tra-hoa-cuc', 'price' => 55000, 'old_price' => 89000, 'in_stock' => true, 'variant_name' => 'Combo']]]);
        $p = $this->getJson('/v1/store/products/tra-hoa-cuc')->assertOk()->json();
        $this->assertSame([[$one, '1 Hộp', 55000, 89000], [$two, '2 Hộp', 99000, 178000], [$three, '3 Hộp', 267000, null]],
            array_map(fn ($v) => [$v['id'], $v['name'], $v['price'], $v['old_price']], $p['variants']));

        $me = $this->buyer();
        $buy = fn (string $ref, array $items) => $this->order($me, ['ref' => $ref, 'method' => 'cod', 'items' => array_map(fn ($i) => ['product_id' => 'tra-hoa-cuc', 'variant_id' => $i[0], 'quantity' => $i[1]], $items)]);
        $left = fn () => [...array_map(intval(...), DB::table('store_variants')->orderBy('position')->pluck('stock')->all()), $this->stock()];
        $o = $buy('don-combo-1', [[$two, 1], [$one, 3]])->assertOk()->assertJsonPath('total', 3 * 55000 + 99000 + 20000)->json();
        $this->assertSame([['Trà hoa cúc 30 gói (1 Hộp)', $one, 3], ['Trà hoa cúc 30 gói (2 Hộp)', $two, 1]], array_map(fn ($i) => [$i['name'], $i['variant_id'], $i['quantity']], $o['items']));
        $this->assertSame(["tra-hoa-cuc-$one", "tra-hoa-cuc-$two"], array_column($o['checkout']['item'], 'id'));
        $this->assertSame([7, 3, 2, 12], $left());

        // Tổng kho còn nhiều nhưng loại khách chọn không đủ; loại đã xóa; trừ kho hỏng thì không trừ dở
        $this->assertApiError($buy('don-combo-2', [[$one, 1], [$three, 3]]), 409, 'OUT_OF_STOCK');
        $this->assertStringContainsString('chọn loại khác', $buy('don-combo-2', [[999999, 1]])->assertStatus(409)->json('error.message'));
        $this->assertSame([7, 3, 2, 12], $left());
        // Mini App bản cũ không biết phân loại: bán loại có giá đang hiện
        $this->order($me, ['ref' => 'don-combo-3', 'items' => [['product_id' => 'tra-hoa-cuc', 'quantity' => 2]]])->assertOk()->assertJsonPath('items.0.variant_id', $one)->assertJsonPath('items.0.price', 55000);
        $this->assertSame([5, 3, 2, 10], $left());

        $this->patchJson('/v1/admin/store/orders/'.$this->id($o['code']), ['status' => 'canceled'], $admin)->assertOk();
        $this->assertSame([8, 4, 2, 14], $left());

        // Hết loại rẻ nhất thì hiện giá loại còn hàng; hết khuyến mãi thì về giá gốc
        DB::table('store_variants')->where('id', $one)->update(['stock' => 0]);
        $this->getJson('/v1/store/products/tra-hoa-cuc')->assertJson(['price' => 99000, 'in_stock' => true, 'variants' => [['in_stock' => false], ['in_stock' => true]]]);
        $this->getJson('/v1/admin/store/products?status=low', $admin)->assertJsonPath('total', 1);
        $this->getJson('/v1/admin/store/waiting', $admin)->assertJson(['low' => 1, 'out' => 0]);
        $this->travel(3)->days();
        $this->getJson('/v1/store/products/tra-hoa-cuc')->assertJson(['price' => 178000, 'old_price' => null, 'sale_until' => null]);
    }

    public function test_combo_sua_xoa_loai_va_doi_ve_mot_gia(): void
    {
        $this->shop();
        $this->onSale();
        $admin = $this->adminHeaders();
        [$one, $two] = $this->combo()->json('retail.variants');
        $me = $this->buyer();
        $code = $this->order($me, ['items' => [['product_id' => 'tra-hoa-cuc', 'variant_id' => $two['id'], 'quantity' => 1]]])->assertOk()->json('code');

        // Có đơn trong lúc đang sửa: tồn kho chỉ cộng phần chênh. Đổi thứ tự, đổi tên giữ id
        $edit = fn (array $v, array $with) => $with + $v + ['stock_was' => $v['stock']];
        $saved = $this->combo([$edit($two, ['name' => 'Hai hộp', 'stock' => 10]), $edit($one, [])])->assertOk()->json('retail');
        $this->assertSame([[$two['id'], 'Hai hộp', 9], [$one['id'], '1 Hộp', 10]], array_map(fn ($v) => [$v['id'], $v['name'], $v['stock']], $saved['variants']));
        $this->assertSame(19, $saved['stock']);

        foreach ([[['name' => 'A', 'price' => 5000, 'stock' => 1], ['name' => 'a', 'price' => 6000, 'stock' => 1]], [['name' => 'A', 'price' => 5000, 'sale_price' => 5000, 'stock' => 1]],
            [['name' => 'A', 'price' => 5000]], [['id' => 999999, 'name' => 'A', 'price' => 5000, 'stock' => 1]]] as $bad) {
            $this->assertApiError($this->combo($bad), 422, 'INVALID_INPUT');
        }
        // Trang quản trị mở từ trước bản này không xóa nhầm các loại
        $this->assertApiError($this->putJson('/v1/admin/products/tra-hoa-cuc/retail', ['price' => 100000, 'stock' => 5], $admin), 422, 'INVALID_INPUT');

        // Xóa loại khách đã mua rồi hủy đơn: không cộng nhầm kho, lịch sử nhắc tự cộng
        $this->combo([$edit($one, [])])->assertOk()->assertJsonPath('retail.stock', 10);
        $events = $this->patchJson('/v1/admin/store/orders/'.$this->id($code), ['status' => 'canceled'], $admin)->assertOk()->json('events');
        $this->assertStringContainsString('tự cộng: Trà hoa cúc 30 gói (2 Hộp) x 1', $events[0]['text']);
        $this->assertSame(10, $this->stock());

        $this->putJson('/v1/admin/products/tra-hoa-cuc/retail', ['price' => 100000, 'stock' => 5, 'sale_price' => null, 'variants' => []], $admin)->assertOk()
            ->assertJson(['retail' => ['price' => 100000, 'stock' => 5, 'variants' => [], 'variant_name' => '']]);
        $this->getJson('/v1/store/products/tra-hoa-cuc')->assertJson(['price' => 100000, 'variants' => [], 'variant_name' => '']);
        $this->combo();
        $this->putJson('/v1/admin/products/tra-hoa-cuc/retail', ['price' => null, 'variants' => []], $admin)->assertOk()->assertJsonPath('retail', null);
        $this->assertSame(0, DB::table('store_variants')->count());
    }

    public function test_quan_tri_xem_san_pham_ban_le_va_ly_do_khach_chua_thay(): void
    {
        $this->shop();
        $this->onSale();
        $this->onSale('het-hang', 0);
        $this->onSale('dang-an')->update(['active' => false]);
        $this->onSale('chua-viet')->contents()->delete();
        $this->product('khong-ban');
        $list = fn (string $query = '') => $this->getJson("/v1/admin/store/products$query", $this->adminHeaders())->assertOk()->json();
        $all = $list();
        $this->assertSame(['total' => 5, 'low' => 0, 'selling' => 1, 'out' => 1, 'blocked' => 2, 'none' => 1], $all['counts']);
        $rows = array_column($all['items'], null, 'id');
        $this->assertSame(['Trà hoa cúc 30 gói', '', ['slug' => 'tra-hoa-cuc', 'price' => 150000, 'stock' => 10, 'category_id' => null, 'sale_price' => null, 'sale_until' => null, 'variant_name' => '', 'variants' => [], 'article_ids' => [], 'on_sale' => false]], [$rows['tra-hoa-cuc']['name'], $rows['tra-hoa-cuc']['problem'], $rows['tra-hoa-cuc']['retail']]);
        $this->assertStringContainsString('đang ẩn', $rows['dang-an']['problem']);
        $this->assertStringContainsString('Chưa có tên', $rows['chua-viet']['problem']);
        $this->assertNull($rows['khong-ban']['retail']);
        $this->assertSame(['dang-an'], array_column($list('?status=blocked&q=dang-an')['items'], 'id'));
        // Đúng những sản phẩm người mua thấy
        $this->assertEqualsCanonicalizing(['tra-hoa-cuc', 'het-hang'], array_column($this->getJson('/v1/store/products')->json('items'), 'id'));
        $this->assertApiError($this->getJson('/v1/admin/store/products'), 401, 'TOKEN_INVALID');
    }

    public function test_access_token_thu_chi_dung_duoc_tren_may(): void
    {
        $s = $this->shop();
        $this->assertTrue($s['dev_machine']);
        $this->assertArrayNotHasKey('test_login', $s);
        $this->onSale();
        $make = fn () => $this->postJson('/v1/admin/store/test-token', [], $this->adminHeaders())->assertOk()->json('access_token');
        $old = $make();
        $token = $make();
        $this->buyer();     // Zalo giả: token lạ thì vẫn hỏi Zalo như thường
        $login = fn (string $t, array $server = []) => $this->withServerVariables($server)->postJson('/v1/store/login', ['access_token' => $t]);
        $me = ['Authorization' => 'Bearer '.$login($token)->assertOk()->json('token')];
        Http::assertNotSent(fn (Request $r) => $r->hasHeader('access_token', $token));
        $this->getJson('/v1/store/points', $me)->assertOk()->assertJsonPath('points', 0);
        $this->order($me)->assertOk();
        $this->assertCount(1, $this->getJson('/v1/store/orders', $me)->json('items'));
        $this->assertStringNotContainsString($token, (string) DB::table('settings')->where('name', 'store_json')->value('value'));
        // Lưu cài đặt cửa hàng không làm mất token thử; token cũ hết dùng được
        $this->shop();
        $login($token)->assertOk();
        $this->assertApiError($login($old), 401, 'ZALO_LOGIN_FAILED');
        // Gọi từ nơi khác, bằng tên miền thật hoặc qua proxy thì không nhận
        foreach ([['REMOTE_ADDR' => '203.0.113.5'], ['HTTP_X_FORWARDED_FOR' => '127.0.0.1']] as $server) {
            $this->assertApiError($login($token, $server), 401, 'ZALO_LOGIN_FAILED');
        }
        $this->withServerVariables([]);
        $this->assertApiError($this->postJson('https://api.tenmien.vn/v1/store/login', ['access_token' => $token]), 401, 'ZALO_LOGIN_FAILED');
        $this->assertApiError($this->postJson('https://api.tenmien.vn/v1/admin/store/test-token', [], $this->adminHeaders()), 422, 'INVALID_INPUT');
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

    /** Nhiều đơn gửi cùng lúc phải xếp hàng, không thì đều thấy chưa đủ 5 đơn chờ và đều được nhận. */
    public function test_dat_don_cung_luc_phai_cho_nhau(): void
    {
        $this->shop();
        $this->onSale('tra-hoa-cuc', 5);
        config(['database.connections.khac' => config('database.connections.'.config('database.default'))]);
        $name = 'dat-don-'.substr(hash('sha256', DB::getDatabaseName().'|'.'111'), 0, 40);
        $free = fn () => (int) DB::connection('khac')->scalar('select is_free_lock(?)', [$name]);
        $during = null;
        StoreOrder::created(function () use (&$during, $free) {
            $during = $free();
        });
        $this->assertSame(1, $free());
        $this->order($this->buyer())->assertOk();
        $this->assertSame([0, 1], [$during, $free()]);      // giữ khóa trong lúc tạo đơn, xong thì trả
    }

    public function test_zalo_bao_va_nhan_vien_xac_nhan_tien(): void
    {
        $this->shop();
        $this->onSale();
        $me = $this->buyer();
        $code = $this->order($me)->json('code');
        $id = $this->id($code);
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
        $id = $this->id($this->order($this->buyer(), ['method' => 'cod'])->assertJsonPath('bank', null)->json('code'));
        $admin = $this->adminHeaders();
        $this->assertStringContainsString('chưa báo được cho Zalo', $this->patchJson("/v1/admin/store/orders/$id", ['status' => 'canceled'], $admin)->json('warning'));
        $this->assertSame(10, $this->stock());
        $this->patchJson("/v1/admin/store/orders/$id", ['status' => 'canceled'], $admin)->assertOk();
        $this->assertSame(10, $this->stock());
        $this->assertApiError($this->patchJson("/v1/admin/store/orders/$id", ['status' => 'new'], $admin), 422, 'INVALID_INPUT');
        $this->assertApiError($this->patchJson("/v1/admin/store/orders/$id", ['payment' => 'paid'], $admin), 422, 'INVALID_INPUT');
        $this->assertApiError($this->patchJson("/v1/admin/store/orders/$id", ['payment' => 'refunded'], $admin), 422, 'INVALID_INPUT');
    }

    public function test_khach_tu_huy_don_cho_xac_nhan(): void
    {
        $this->shop(['first_discount' => 20000, 'first_min' => 50000, 'telegram_token' => '123456:'.str_repeat('a', 35), 'telegram_chat' => '-100123']);
        $this->onSale();
        $two = $this->combo()->json('retail.variants.1.id');
        $me = $this->buyer();
        $other = $this->buyer('222');
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $admin = $this->adminHeaders();
        $cancel = fn (string $code, array $as, string $reason = 'mistake') => $this->postJson("/v1/store/orders/$code/cancel", ['reason' => $reason], $as);
        $left = fn () => [...array_map(intval(...), DB::table('store_variants')->orderBy('position')->pluck('stock')->all()), $this->stock()];
        $place = fn (string $ref, array $with = []) => $this->order($me, $with + ['ref' => $ref, 'items' => [['product_id' => 'tra-hoa-cuc', 'variant_id' => $two, 'quantity' => 3]]])->assertOk()->json('code');

        // Đúng người, đúng lý do; hàng về đúng combo, ưu đãi đơn đầu dùng lại được, gửi lại không cộng kho hai lần
        $code = $place('don-huy-01');
        $this->assertSame([10, 1, 2, 13], $left());
        $this->getJson("/v1/store/orders/$code", $me)->assertJsonPath('can_cancel', true);
        $this->assertApiError($this->postJson("/v1/store/orders/$code/cancel", ['reason' => 'mistake']), 401, 'TOKEN_INVALID');
        $this->assertApiError($cancel($code, $other), 404, 'NOT_FOUND');
        $this->assertApiError($cancel($code, $me, 'gọi 0912345678'), 422, 'INVALID_INPUT');
        $this->assertFalse($this->getJson('/v1/store/points', $me)->json('first_order'));
        DB::table('store_orders')->where('code', $code)->update(['zalo_order_id' => 'z-1']);
        foreach ([1, 2] as $_) {
            $cancel($code, $me)->assertOk()->assertJson(['status' => 'canceled', 'cancel_reason' => 'Đặt nhầm', 'bank' => null, 'checkout' => null]);
        }
        $this->assertSame([10, 4, 2, 16], $left());
        $this->assertTrue($this->getJson('/v1/store/points', $me)->json('first_order'));
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), 'bank-callback-payment') && $r['resultCode'] === -1));
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), 'sendMessage') && str_contains($r['text'], "Khách đã hủy đơn $code") && str_contains($r['text'], 'app ngân hàng')));
        $this->getJson('/v1/admin/store/orders/'.$this->id($code), $admin)->assertJsonPath('events.0.by', 'Khách')->assertJsonPath('events.0.text', 'Hủy đơn, hàng về kho. Lý do: Đặt nhầm');

        // Đã xác nhận thì không tự hủy được
        $locked = $place('don-huy-02');
        $this->patchJson('/v1/admin/store/orders/'.$this->id($locked), ['status' => 'confirmed'], $admin)->assertOk();
        $this->getJson("/v1/store/orders/$locked", $me)->assertJsonPath('can_cancel', false);
        $this->assertApiError($cancel($locked, $me), 409, 'ORDER_LOCKED');
        $this->assertSame([10, 1, 2, 13], $left());
        $this->patchJson('/v1/admin/store/orders/'.$this->id($locked), ['status' => 'canceled'], $admin)->assertOk();

        // Đã chuyển khoản, có đổi quà: trả điểm, trả quà, nhắc hoàn tiền. Cửa hàng tạm nghỉ vẫn hủy được
        $rich = $this->id($place('don-huy-03', ['method' => 'cod']));
        DB::table('store_orders')->where('id', $rich)->update(['status' => 'done', 'payment' => 'paid', 'points' => 30]);
        $gift = $this->postJson('/v1/admin/store/rewards', ['name' => 'Ly sứ', 'points' => 5, 'stock' => 1], $admin)->json('items.0.id');
        $paid = $this->order($me, ['ref' => 'don-huy-04', 'reward_id' => $gift, 'items' => [['product_id' => 'tra-hoa-cuc', 'quantity' => 1]]])->assertOk()->json('code');
        $this->patchJson('/v1/admin/store/orders/'.$this->id($paid), ['payment' => 'paid'], $admin)->assertOk();
        $this->shop(['enabled' => false]);
        $cancel($paid, $me, 'not_needed')->assertOk()->assertJson(['status' => 'canceled', 'payment' => 'paid']);
        $this->assertSame(30, $this->getJson('/v1/store/points', $me)->json('points'));
        $this->assertSame(1, (int) DB::table('store_rewards')->where('id', $gift)->value('stock'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'sendMessage') && str_contains($r['text'], $paid) && str_contains($r['text'], 'cần chuyển trả khách'));
        $this->getJson('/v1/admin/store/waiting', $admin)->assertJsonPath('owed', 1);
        $this->getJson('/v1/admin/store/orders?status=owed', $admin)->assertJsonPath('counts.owed', 1)->assertJsonPath('items.0.code', $paid)->assertJsonCount(1, 'items');
        $this->patchJson('/v1/admin/store/orders/'.$this->id($paid), ['payment' => 'refunded'], $admin)->assertOk();
        $this->getJson('/v1/admin/store/waiting', $admin)->assertJsonPath('owed', 0);
    }

    public function test_tich_diem_doi_voucher_va_qua(): void
    {
        $this->shop(['point_spend' => 10000]);
        $this->onSale();
        $admin = $this->adminHeaders();
        $me = $this->buyer();
        $balance = fn () => $this->getJson('/v1/store/points', $me)->assertOk()->json('points');
        $set = fn (string $code, array $change) => $this->patchJson('/v1/admin/store/orders/'.$this->id($code), $change, $admin)->assertOk();
        $this->assertApiError($this->getJson('/v1/store/points'), 401, 'TOKEN_INVALID');
        $this->assertApiError($this->postJson('/v1/admin/store/rewards', ['name' => 'Ly', 'points' => 0], $admin), 422, 'INVALID_INPUT');
        $this->postJson('/v1/admin/store/rewards', ['name' => 'Giảm 50.000đ', 'points' => 20, 'discount' => 50000], $admin)->assertOk();
        $items = $this->postJson('/v1/admin/store/rewards', ['name' => 'Ly sứ', 'points' => 5, 'stock' => 1], $admin)->assertOk()->assertJsonCount(2, 'items')->json('items');
        [$cup, $voucher] = array_column($items, 'id');
        $this->getJson('/v1/store/points', $me)->assertExactJson(['points' => 0, 'point_spend' => 10000, 'first_order' => false, 'tier' => null, 'rewards' => [
            ['id' => $cup, 'name' => 'Ly sứ', 'points' => 5, 'discount' => 0, 'in_stock' => true], ['id' => $voucher, 'name' => 'Giảm 50.000đ', 'points' => 20, 'discount' => 50000, 'in_stock' => true]]]);

        // Đơn 300.000đ tiền hàng được 30 điểm, chỉ khi đã giao và đã thu tiền
        $first = $this->order($me)->assertJson(['points' => 30, 'points_used' => 0, 'reward' => null])->json('code');
        $this->assertApiError($this->order($me, ['ref' => 'don-so-002', 'reward_id' => $cup]), 409, 'REWARD_UNAVAILABLE');
        $this->assertSame(8, $this->stock(), 'Không đổi được thì không trừ kho');
        $set($first, ['status' => 'done']);
        $this->assertSame(0, $balance());
        $set($first, ['payment' => 'paid']);
        $this->assertSame(30, $balance());

        // Voucher trừ vào tiền hàng, máy chủ ký đúng số tiền mới; gửi lại không trừ điểm hai lần
        foreach ([1, 2] as $_) {
            $o = $this->order($me, ['ref' => 'don-so-002', 'reward_id' => $voucher])->assertOk()->assertJson(['total' => 270000, 'points' => 25, 'points_used' => 20,
                'reward' => ['name' => 'Giảm 50.000đ', 'discount' => 50000], 'checkout' => ['amount' => 270000]])->json();
        }
        $this->assertSame(10, $balance());
        $this->assertApiError($this->order($me, ['ref' => 'don-so-003', 'reward_id' => $voucher]), 409, 'REWARD_UNAVAILABLE');

        // Quà có số lượng: hết thì thôi, hủy đơn thì trả quà và điểm
        $gift = $this->order($me, ['ref' => 'don-so-003', 'reward_id' => $cup])->assertJson(['total' => 320000, 'points_used' => 5])->json('code');
        $this->assertSame(5, $balance());
        $this->assertFalse($this->getJson('/v1/store/points', $me)->json('rewards.0.in_stock'));
        $this->assertApiError($this->order($me, ['ref' => 'don-so-004', 'reward_id' => $cup]), 409, 'REWARD_UNAVAILABLE');
        $set($gift, ['status' => 'canceled']);
        $set($o['code'], ['status' => 'canceled']);
        $this->assertSame(30, $balance());
        $this->assertSame(1, DB::table('store_rewards')->where('id', $cup)->value('stock'));
        $this->assertNull(DB::table('store_rewards')->where('id', $voucher)->value('stock'));

        // Voucher không được lớn hơn tiền hàng
        $this->putJson("/v1/admin/store/rewards/$voucher", ['name' => 'Giảm 300.000đ', 'points' => 20, 'discount' => 300000], $admin)->assertOk()->assertJsonCount(2, 'items');
        $this->assertApiError($this->order($me, ['ref' => 'don-so-005', 'reward_id' => $voucher]), 409, 'REWARD_UNAVAILABLE');
        $this->deleteJson("/v1/admin/store/rewards/$voucher", [], $admin)->assertJsonCount(1, 'items');
        $this->getJson("/v1/store/orders/{$o['code']}", $me)->assertJsonPath('reward.name', 'Giảm 50.000đ');

        // Đã tiêu điểm rồi mới hoàn tiền đơn cũ thì số dư âm, không đổi thêm được
        $this->order($me, ['ref' => 'don-so-006', 'reward_id' => $cup])->assertOk();
        $set($first, ['payment' => 'refunded']);
        $this->assertSame(-5, $balance());
    }

    public function test_uu_dai_don_dau_tien(): void
    {
        $admin = $this->adminHeaders();
        $this->assertApiError($this->putJson('/v1/admin/store/settings', ['enabled' => false, 'sandbox' => false, 'first_discount' => 20000, 'first_min' => 20000], $admin), 422, 'INVALID_INPUT');
        $this->shop(['first_discount' => 20000, 'first_min' => 300000, 'free_ship_from' => 290000]);
        $this->onSale();
        $this->getJson('/v1/store')->assertJsonPath('first_order', ['discount' => 20000, 'min_goods' => 300000]);
        $me = $this->buyer();
        $still = fn () => $this->getJson('/v1/store/points', $me)->assertOk()->json('first_order');
        $set = fn (string $code, array $change) => $this->patchJson('/v1/admin/store/orders/'.$this->id($code), $change, $admin)->assertOk();
        $this->assertTrue($still());

        // Chưa đủ mức tối thiểu: không giảm, và không tạo đơn nếu khách đang thấy giá đã giảm
        $one = ['items' => [['product_id' => 'tra-hoa-cuc', 'quantity' => 1]]];
        $res = $this->order($me, $one + ['first_discount' => 20000]);
        $this->assertApiError($res, 409, 'FIRST_ORDER_CHANGED');
        $res->assertJsonPath('error.first_discount', 0);
        $this->assertSame(10, $this->stock());

        // Cửa hàng hạ mức giảm sau khi khách mở app
        $this->order($me, ['first_discount' => 30000])->assertStatus(409)->assertJsonPath('error.first_discount', 20000);

        // Phí giao tính trên tiền hàng sau khi giảm: 280.000đ chưa đủ miễn phí
        $code = $this->order($me, ['first_discount' => 20000])->assertOk()->assertJson(['total' => 300000, 'points_used' => 0,
            'reward' => ['id' => 0, 'name' => 'Ưu đãi đơn đầu tiên', 'discount' => 20000], 'checkout' => ['amount' => 300000]])->json('code');
        $this->order($me, ['first_discount' => 20000])->assertOk()->assertJsonPath('code', $code);      // gửi lại vẫn là đơn cũ
        $this->assertFalse($still());
        $this->order($me, ['ref' => 'don-so-002'])->assertOk()->assertJson(['total' => 300000, 'reward' => null]);
        $this->assertApiError($this->order($me, ['ref' => 'don-so-003', 'first_discount' => 20000]), 409, 'FIRST_ORDER_CHANGED');

        // Hủy trước khi giao thì còn ưu đãi, trả hàng sau khi giao thì không
        $set($code, ['status' => 'canceled']);
        $this->assertFalse($still());
        $second = $this->getJson('/v1/store/orders', $me)->json('items.0.code');
        $set($second, ['status' => 'canceled']);
        $this->assertTrue($still());
        $third = $this->order($me, ['ref' => 'don-so-004'])->assertJsonPath('reward.discount', 20000)->json('code');     // Mini App bản cũ không gửi first_discount
        $set($third, ['status' => 'done']);
        $set($third, ['status' => 'canceled']);
        $this->assertFalse($still());
        $this->assertSame(10, $this->stock());

        $this->shop(['first_discount' => null]);
        $this->getJson('/v1/store')->assertJsonPath('first_order', null);
        $this->order($this->buyer('222'))->assertOk()->assertJsonPath('reward', null);
    }

    public function test_ban_chay_va_ngay_het_giam_gia(): void
    {
        $this->assertApiError($this->getJson('/v1/store/best-sellers'), 503, 'STORE_CLOSED');
        $this->shop();
        $admin = $this->adminHeaders();
        foreach (['tra-hoa-cuc', 'banh-dau', 'keo-lac'] as $id) {
            $this->onSale($id);
        }
        $best = function () {
            Cache::flush();

            return array_column($this->getJson('/v1/store/best-sellers')->assertOk()->json('items'), 'id');
        };
        $me = $this->buyer();
        $buy = fn (string $id, int $n) => $this->order($me, ['ref' => "don-cua-$id", 'items' => [['product_id' => $id, 'quantity' => $n]]])->assertOk()->json('code');
        $set = fn (string $code, array $change) => $this->patchJson('/v1/admin/store/orders/'.$this->id($code), $change, $admin)->assertOk();
        $a = $buy('banh-dau', 3);
        $b = $buy('tra-hoa-cuc', 5);
        $buy('keo-lac', 9);
        $this->assertSame([], $best(), 'Đơn chưa xác nhận thì chưa tính');
        $set($a, ['status' => 'confirmed']);
        $set($b, ['status' => 'confirmed']);
        $this->assertSame(['tra-hoa-cuc', 'banh-dau'], $best());
        DB::table('store_products')->where('product_id', 'tra-hoa-cuc')->update(['stock' => 0]);
        $this->assertSame(['banh-dau'], $best(), 'Hết hàng thì không giới thiệu');

        $this->getJson('/v1/store/products/banh-dau')->assertJsonPath('sale_until', null);
        $day = now()->addDays(2)->toDateString();
        $this->putJson('/v1/admin/products/banh-dau/retail', ['price' => 150000, 'stock' => 7, 'sale_price' => 120000, 'sale_until' => $day], $admin)->assertOk();
        $this->getJson('/v1/store/products/banh-dau')->assertJsonPath('sale_until', $day.'T23:59:59+07:00');
    }

    public function test_lich_su_mua_cua_tung_khach(): void
    {
        $this->shop(['point_spend' => 10000]);
        $this->onSale();
        $admin = $this->adminHeaders();
        $code = $this->order($this->buyer('111'))->json('code');
        $this->patchJson('/v1/admin/store/orders/'.$this->id($code), ['status' => 'done', 'payment' => 'paid'], $admin)->assertOk();
        $this->order($this->buyer('111'), ['ref' => 'don-so-002', 'receiver' => ['name' => 'Lan Anh', 'phone' => '0912345678', 'address' => 'HN']])->assertOk();
        $this->order($this->buyer('222'))->assertOk();
        $this->getJson('/v1/admin/store/customers', $admin)->assertOk()->assertJsonPath('total', 2)->assertJsonPath('items.0.buyer', '222')
            ->assertJson(['items' => [1 => ['name' => 'Lan Anh', 'orders' => 2, 'spent' => 320000, 'points' => 30]]]);
        $this->getJson("/v1/admin/store/customers?q=$code", $admin)->assertJsonCount(1, 'items')->assertJsonPath('items.0.buyer', '111');
        $this->getJson('/v1/admin/store/customers?q=DH999', $admin)->assertJsonCount(0, 'items');
        $this->getJson('/v1/admin/store/customers?q=khong-phai-ma', $admin)->assertJsonCount(0, 'items');
        $this->getJson('/v1/admin/store/orders?buyer=111', $admin)->assertJsonCount(2, 'items')->assertJsonPath('counts.total', 2)->assertJsonPath('counts.done', 1);
    }

    private function categoryId(string $name): int
    {
        return DB::table('store_categories')->where('name', $name)->value('id');
    }

    private function category(array $data, ?int $id = null)
    {
        return $this->json($id ? 'PUT' : 'POST', '/v1/admin/store/categories'.($id ? "/$id" : ''), $data + ['position' => 1], $this->adminHeaders());
    }

    public function test_noi_dung_website_cua_danh_muc(): void
    {
        $this->shop();
        $this->onSale();
        $tea = $this->categoryId('Trà');
        $this->putJson('/v1/admin/products/tra-hoa-cuc/retail', ['price' => 150000, 'stock' => 10, 'category_id' => $tea], $this->adminHeaders())->assertOk();
        $web = ['web_title' => 'Trà hoa, trà thảo mộc', 'web_description' => 'Trà gói tại xưởng.', 'web_intro' => "Có hai loại.\n\n## Chọn trà\n- Trà hoa"];
        $this->category(['name' => 'Trà'] + $web, $tea)->assertOk()->assertJsonFragment($web);
        $sent = ['title' => 'Trà hoa, trà thảo mộc', 'description' => 'Trà gói tại xưởng.', 'blocks' => [['type' => 'text', 'text' => 'Có hai loại.'], ['type' => 'heading', 'text' => 'Chọn trà'], ['type' => 'list', 'items' => ['Trà hoa']]]];
        $this->getJson('/v1/store/categories')->assertOk()->assertJsonPath('items.0.web', $sent);

        $this->category(['name' => 'Trà'], $tea)->assertOk();       // không gửi thì giữ nguyên
        $this->getJson('/v1/store/categories')->assertJsonPath('items.0.web', $sent);
        $this->assertApiError($this->category(['name' => 'Trà', 'web_title' => str_repeat('a', 61)], $tea), 422, 'INVALID_INPUT');
        $this->assertApiError($this->category(['name' => 'Trà', 'web_intro' => '[ảnh] http://anh.vn/khong-khoa.jpg'], $tea), 422, 'INVALID_INPUT');
        $this->category(['name' => 'Trà', 'web_title' => null, 'web_description' => null, 'web_intro' => null], $tea)->assertOk();
        $this->getJson('/v1/store/categories')->assertJsonPath('items.0.web', ['title' => '', 'description' => '', 'blocks' => []]);
    }

    public function test_danh_muc_them_sua_xoa_va_menu_mini_app(): void
    {
        $admin = $this->adminHeaders();
        $this->assertApiError($this->getJson('/v1/store/categories'), 503, 'STORE_CLOSED');
        $this->shop();
        $this->onSale();
        $this->onSale('banh-dau');
        $this->getJson('/v1/store/categories')->assertOk()->assertExactJson(['items' => []]);     // chưa xếp sản phẩm nào

        $cake = array_column($this->category(['name' => ' Bánh kẹo ', 'position' => 9])->assertOk()->assertJsonCount(5, 'items')->json('items'), 'id', 'name')['Bánh kẹo'];
        $tea = $this->categoryId('Trà');
        $put = fn (string $id, array $with) => $this->putJson("/v1/admin/products/$id/retail", $with + ['price' => 150000, 'stock' => 10], $admin);
        $put('banh-dau', ['category_id' => $cake])->assertOk()->assertJsonPath('retail.category_id', $cake);
        $put('tra-hoa-cuc', ['category_id' => $tea])->assertOk();
        $put('tra-hoa-cuc', ['stock' => 5])->assertOk()->assertJsonPath('retail.category_id', $tea);      // không gửi thì giữ nguyên
        $this->assertApiError($put('tra-hoa-cuc', ['category_id' => 999999]), 422, 'INVALID_INPUT');
        $this->getJson('/v1/store/categories')->assertExactJson(['items' => [['id' => $tea, 'name' => 'Trà', 'slug' => 'tra', 'web' => $none = ['title' => '', 'description' => '', 'blocks' => []]], ['id' => $cake, 'name' => 'Bánh kẹo', 'slug' => 'banh-keo', 'web' => $none]]]);
        $this->getJson('/v1/store/products/banh-dau')->assertJsonPath('product_line', 'Bánh kẹo');

        // Đổi tên, đổi thứ tự: menu, sản phẩm và banner theo ngay
        $this->banner(['link_type' => 'line', 'link_value' => (string) $cake])->assertOk();
        $this->category(['name' => 'Bánh'], $cake)->assertOk();
        $this->category(['name' => 'Trà', 'position' => 2], $tea)->assertOk();
        $this->assertSame(['Bánh', 'Trà'], array_column($this->getJson('/v1/store/categories')->json('items'), 'name'));
        $this->getJson('/v1/store/banners')->assertJsonPath('items.0.link', ['type' => 'line', 'value' => 'Bánh']);
        $this->assertSame([1, 1], array_values(array_intersect_key($this->getJson('/v1/admin/store/categories', $admin)->json('items.0'), ['products' => 0, 'visible' => 0])));

        // Sản phẩm ẩn thì danh mục rời menu nhưng vẫn còn ở trang quản trị
        Product::query()->whereKey('tra-hoa-cuc')->update(['active' => false]);
        $this->getJson('/v1/store/categories')->assertJsonCount(1, 'items');

        // Xóa: sản phẩm vẫn bán, banner không mở gì
        $this->deleteJson("/v1/admin/store/categories/$cake", [], $admin)->assertOk()->assertJsonCount(4, 'items');
        $this->getJson('/v1/store/products')->assertJsonCount(1, 'items')->assertJsonPath('items.0.product_line', '');
        $this->getJson('/v1/store/banners')->assertJsonPath('items.0.link', ['type' => 'none', 'value' => '']);
        $this->assertApiError($this->category(['name' => 'Bánh'], $cake), 404, 'NOT_FOUND');
    }

    public function test_danh_muc_dien_sai_va_chi_quan_tri_sua_duoc(): void
    {
        foreach (['name' => [['name' => ''], ['name' => 'TRÀ'], ['name' => 'tất cả'], ['name' => str_repeat('a', 41)]], 'position' => [['name' => 'Bánh', 'position' => 0]]] as $input => $cases) {
            foreach ($cases as $case) {
                $res = $this->category($case);
                $this->assertApiError($res, 422, 'INVALID_INPUT');
                $this->assertSame([$input], array_keys($res->json('error.fields')), json_encode($case));
            }
        }
        $this->assertSame(['Cá', 'Trà'], array_column(array_slice($this->category(['name' => 'Cá'])->assertOk()->json('items'), 0, 2), 'name'), 'Điền thứ tự 1 là đứng đầu');
        $this->category(['name' => 'Cà'])->assertOk();        // khác dấu là khác danh mục
        $id = $this->categoryId('Trà');
        $this->category(['name' => 'trà'], $id)->assertOk();
        $this->shop();
        foreach ([['GET', ''], ['POST', ''], ['PUT', "/$id"], ['DELETE', "/$id"]] as [$method, $path]) {
            $this->assertApiError($this->json($method, "/v1/admin/store/categories$path"), 401, 'TOKEN_INVALID');
            $this->assertApiError($this->json($method, "/v1/admin/store/categories$path", [], $this->buyer()), 401, 'TOKEN_INVALID');
        }
    }

    private function banner(array $with = [], ?int $id = null)
    {
        return $this->json($id ? 'PUT' : 'POST', '/v1/admin/store/banners'.($id ? "/$id" : ''), array_merge(['image' => 'https://drive.google.com/file/d/1AbCdEfGhIjK/view?usp=sharing',
            'alt' => 'Trà sen mới về', 'link_type' => 'none', 'link_value' => null, 'position' => 1, 'active' => true], $with), $this->adminHeaders());
    }

    public function test_banner_trang_chu_dung_thu_tu_va_chi_cai_dang_bat(): void
    {
        $this->assertApiError($this->getJson('/v1/store/banners'), 503, 'STORE_CLOSED');
        $this->shop();
        $this->getJson('/v1/store/banners')->assertOk()->assertExactJson(['items' => []]);
        $this->onSale();
        $this->banner(['alt' => 'Thứ ba', 'position' => 3, 'link_type' => 'product', 'link_value' => 'tra-hoa-cuc'])->assertOk();
        $this->banner(['alt' => 'Thứ nhất', 'link_type' => 'line', 'link_value' => (string) $this->categoryId('Trà'), 'image' => 'https://anh.vn/b.jpg'])->assertOk();
        $this->banner(['alt' => 'Đang tắt', 'position' => 2, 'active' => false])->assertOk();
        $items = $this->banner(['alt' => 'Thứ hai', 'position' => 2, 'link_type' => 'points', 'link_value' => 'thừa'])->assertOk()->assertJsonCount(4, 'items')->json('items');
        $this->assertSame([true, false], [$items[0]['active'], $items[1]['active']]);
        $ids = array_column($items, 'id', 'alt');
        $image = 'https://drive.google.com/thumbnail?id=1AbCdEfGhIjK&sz=w1200';
        $this->getJson('/v1/store/banners')->assertOk()->assertExactJson(['items' => [
            ['id' => $ids['Thứ nhất'], 'image' => 'https://anh.vn/b.jpg', 'alt' => 'Thứ nhất', 'link' => ['type' => 'line', 'value' => 'Trà']],
            ['id' => $ids['Thứ hai'], 'image' => $image, 'alt' => 'Thứ hai', 'link' => ['type' => 'points', 'value' => '']],
            ['id' => $ids['Thứ ba'], 'image' => $image, 'alt' => 'Thứ ba', 'link' => ['type' => 'product', 'value' => 'tra-hoa-cuc']]]]);

        // Sản phẩm thôi bán lẻ: ảnh vẫn chạy, bấm không mở gì; vẫn tắt được banner đó
        $this->putJson('/v1/admin/products/tra-hoa-cuc/retail', ['price' => null], $this->adminHeaders())->assertOk();
        $this->getJson('/v1/store/banners')->assertJsonPath('items.2.link', ['type' => 'none', 'value' => '']);
        $dead = ['link_type' => 'product', 'link_value' => 'tra-hoa-cuc'];
        $this->assertApiError($this->banner($dead, $ids['Thứ ba']), 422, 'INVALID_INPUT');
        $this->banner($dead + ['active' => false], $ids['Thứ ba'])->assertOk();
        $this->deleteJson("/v1/admin/store/banners/{$ids['Thứ hai']}", [], $this->adminHeaders())->assertOk()->assertJsonCount(3, 'items');
        $this->getJson('/v1/store/banners')->assertJsonCount(1, 'items');
    }

    public function test_banner_dien_sai_bao_dung_o_va_toi_da_10_cai_dang_bat(): void
    {
        $this->shop();
        $this->product('khong-ban-le');
        foreach (['image' => [['image' => 'http://anh.vn/b.jpg'], ['image' => 'https://drive.google.com/drive/folders/1AbCdEfGhIjK'], ['image' => null]], 'alt' => [['alt' => '']],
            'link_type' => [['link_type' => 'web'], ['link_type' => null]], 'position' => [['position' => 0], ['position' => 'đầu']],
            'link_value' => [['link_type' => 'line', 'link_value' => 'Bánh'], ['link_type' => 'line', 'link_value' => '999999'], ['link_type' => 'line'], ['link_type' => 'product'], ['link_type' => 'product', 'link_value' => 'khong-ban-le']]] as $input => $cases) {
            foreach ($cases as $case) {
                $res = $this->banner($case);
                $this->assertApiError($res, 422, 'INVALID_INPUT');
                $this->assertSame([$input], array_keys($res->json('error.fields')), json_encode($case));
            }
        }
        foreach (range(1, 10) as $i) {
            $id = $this->banner(['position' => $i])->assertOk()->json('items.0.id');
        }
        $this->assertStringContainsString('đủ 10 banner', $this->banner()->assertStatus(422)->json('error.message'));
        $this->banner(['active' => false])->assertOk()->assertJsonCount(11, 'items');
        $this->banner(['alt' => 'Sửa cái đang bật'], $id)->assertOk();
        $this->assertApiError($this->banner([], 999999), 404, 'NOT_FOUND');
        foreach ([['GET', ''], ['POST', ''], ['PUT', "/$id"], ['DELETE', "/$id"]] as [$method, $path]) {
            $this->assertApiError($this->json($method, "/v1/admin/store/banners$path"), 401, 'TOKEN_INVALID');
            $this->assertApiError($this->json($method, "/v1/admin/store/banners$path", [], $this->buyer()), 401, 'TOKEN_INVALID');
        }
    }

    public function test_loc_va_dem_don_cua_nguoi_mua(): void
    {
        $this->shop();
        $this->onSale('tra-hoa-cuc', 1000);
        $me = $this->buyer();
        $code = $this->order($me)->json('code');
        $row = (array) DB::table('store_orders')->first();
        $copy = fn (string $status, int $n, string $buyer = '111') => array_map(fn ($i) => DB::table('store_orders')->insert(
            ['id' => null, 'code' => "$buyer-$status-$i", 'ref' => "$buyer-$status-$i", 'status' => $status, 'buyer' => $buyer] + $row), range(1, $n));
        $copy('confirmed', 2);
        $copy('done', 21);
        $copy('shipping', 3, '222');
        $counts = ['new' => 1, 'confirmed' => 2, 'shipping' => 0, 'done' => 21, 'canceled' => 0];
        $get = fn (string $query) => $this->getJson("/v1/store/orders$query", $me)->assertOk()->assertJsonPath('counts', $counts)->json();
        $this->assertSame(2, $get('')['total_pages']);
        $waiting = $get('?status=new,confirmed');
        $this->assertSame([1, 3], [$waiting['total_pages'], count($waiting['items'])]);
        $this->assertSame($code, $waiting['items'][2]['code']);
        $done = $get('?status=done&page=2');
        $this->assertSame([2, 2, ['done']], [$done['page'], $done['total_pages'], array_column($done['items'], 'status')]);
        $this->assertSame([], $get('?status=shipping')['items']);
        $this->assertCount(1, $get('?status=new,la')['items']);
        foreach (['?status=', '?status=la', '?status[]=new'] as $all) {
            $this->assertCount(20, $get($all)['items'], $all);
        }
    }

    public function test_chi_mini_app_goi_duoc_phan_ban_le_tu_trinh_duyet(): void
    {
        $ask = fn (string $uri, string $origin) => $this->call('OPTIONS', $uri, server: ['HTTP_ORIGIN' => $origin, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST'])->headers->get('Access-Control-Allow-Origin');
        $this->assertSame('https://h5.zdn.vn', $ask('/v1/store/orders', 'https://h5.zdn.vn'));
        $this->assertNull($ask('/v1/store/orders', 'https://la.vn'));
        $this->assertNull($ask('/v1/admin/accounts', 'https://h5.zdn.vn'));
    }
}
