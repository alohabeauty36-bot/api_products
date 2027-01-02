<?php

namespace Tests\Feature;

use App\Models\StoreAccount;
use App\Models\StoreOrder;
use App\Models\StoreReview;
use App\Services\StoreWeb;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Bán lẻ trên website: đơn không tài khoản, đăng nhập Google, nối Zalo, cờ nguồn đơn. */
class StoreWebTest extends TestCase
{
    private const CLIENT = '123-abc.apps.googleusercontent.com';

    private const WEB = 'https://tramoctam.vn';

    private array $admin;

    private \OpenSSLAsymmetricKey $google;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->adminHeaders();
        $this->shop();
        $this->product();
        $this->putJson('/v1/admin/products/tra-hoa-cuc/retail', ['price' => 150000, 'stock' => 50], $this->admin)->assertOk();
        $this->google = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'google'], $this->google), null, $this->google, 1), $cert);
        Http::fake(['www.googleapis.com/oauth2/v1/certs' => Http::response(['khoa-1' => $cert]),
            'graph.zalo.me/*' => fn ($r) => Http::response(['id' => $r->header('access_token')[0], 'error' => 0]), '*' => Http::response(['err' => 0])]);
    }

    private function shop(array $with = []): TestResponse
    {
        return $this->putJson('/v1/admin/store/settings', $with + ['enabled' => true, 'sandbox' => false, 'name' => 'Trà Mộc Tâm', 'phone' => '0900000001', 'shipping_fee' => 20000, 'bank_bin' => '970436',
            'account_no' => '99887766', 'account_name' => 'A', 'app_id' => '123456789', 'app_secret' => 's', 'private_key' => 'k', 'point_spend' => 10000, 'first_discount' => 30000, 'first_min' => 100000,
            'web_url' => self::WEB.'/', 'google_client_id' => self::CLIENT], $this->admin);
    }

    private function idToken(string $sub = 'g-1', array $with = [], string $kid = 'khoa-1', ?\OpenSSLAsymmetricKey $key = null, string $alg = 'RS256'): string
    {
        $b64 = fn (string $v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $body = $b64(json_encode(['alg' => $alg, 'kid' => $kid])).'.'.$b64(json_encode($with + ['iss' => 'https://accounts.google.com', 'aud' => self::CLIENT, 'sub' => $sub,
            'name' => 'Lan Anh', 'email' => 'lan@example.com', 'iat' => time(), 'exp' => time() + 3600]));
        openssl_sign($body, $sign, $key ?? $this->google, OPENSSL_ALGO_SHA256);

        return "$body.".$b64($sign);
    }

    private function google(string $sub = 'g-1'): array
    {
        return ['Authorization' => 'Bearer '.$this->postJson('/v1/store/web/login', ['credential' => $this->idToken($sub)])->assertOk()->json('token')];
    }

    private function zalo(string $id = '111'): array
    {
        return ['Authorization' => 'Bearer '.$this->postJson('/v1/store/login', ['access_token' => $id])->assertOk()->json('token')];
    }

    private function buy(array $headers = [], array $with = [], string $path = 'web/orders'): TestResponse
    {
        return $this->postJson("/v1/store/$path", $with + ['ref' => 'don-so-00'.++$this->n, 'method' => 'bank', 'items' => [['product_id' => 'tra-hoa-cuc', 'quantity' => 1]],
            'receiver' => ['name' => 'Chị Lan', 'phone' => '0912345678', 'address' => '1 Phố Huế, Hà Nội']], $headers);
    }

    private function deliver(string $code): void
    {
        StoreOrder::query()->where('code', $code)->update(['status' => 'done', 'payment' => 'paid', 'done_at' => now(), 'paid_at' => now()]);
    }

    public function test_mua_khong_tai_khoan_va_tra_don(): void
    {
        $o = $this->buy()->assertOk()->assertJsonPath('source', 'web')->assertJsonPath('checkout', null)->assertJsonPath('reward', null)->assertJsonPath('total', 170000);
        $this->assertSame($o['code'], $o['bank']['content']);
        $row = StoreOrder::query()->sole();
        $this->assertStringStartsWith(StoreWeb::GUEST, $row->buyer);
        $this->assertStringNotContainsString('0912345678', json_encode(DB::table('store_orders')->first()), 'Số điện thoại không nằm trong database dạng đọc được');

        $see = fn (string $code, string $phone) => $this->postJson('/v1/store/web/lookup', ['code' => $code, 'phone' => $phone]);
        $see(strtolower($o['code']), '+84 912 345 678')->assertOk()->assertJsonPath('receiver.name', 'Chị Lan')->assertJsonMissingPath('claim');
        $wrong = $see($o['code'], '0912345679');
        $this->assertApiError($wrong, 404, 'NOT_FOUND');
        $this->assertSame($wrong->json(), $see('DH1', '0912345678')->json(), 'Không lộ là sai mã hay sai số');
        $this->assertApiError($see($o['code'], 'abc'), 404, 'NOT_FOUND');

        $cancel = ['code' => $o['code'], 'reason' => 'mistake'];
        $this->assertApiError($this->postJson('/v1/store/web/cancel', $cancel + ['phone' => '0911111111']), 404, 'NOT_FOUND');
        $this->postJson('/v1/store/web/cancel', $cancel + ['phone' => '0912345678'])->assertOk()->assertJsonPath('status', 'canceled');
        $this->assertSame(50, (int) DB::table('store_products')->value('stock'), 'Hàng về kho');
    }

    public function test_do_ma_don_nhieu_lan_thi_bi_chan(): void
    {
        $code = $this->buy()->json('code');
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/v1/store/web/lookup', ['code' => "DH99$i", 'phone' => '0912345678'])->assertNotFound();
        }
        $this->assertApiError($this->postJson('/v1/store/web/lookup', ['code' => $code, 'phone' => '0912345678']), 429, 'RATE_LIMITED');
    }

    public function test_don_zalo_khong_tra_duoc_tren_web(): void
    {
        $code = $this->buy($this->zalo(), [], 'orders')->assertOk()->assertJsonPath('source', 'zalo')->json('code');
        $this->assertApiError($this->postJson('/v1/store/web/lookup', ['code' => $code, 'phone' => '0912345678']), 404, 'NOT_FOUND');
    }

    public function test_khach_khong_tai_khoan_khong_lach_duoc_gioi_han(): void
    {
        $ref = ['ref' => 'gui-lai-1'];
        $this->assertSame($this->buy([], $ref)->json('code'), $this->buy([], $ref)->json('code'), 'Gửi lại không thành hai đơn');
        for ($i = 0; $i < 4; $i++) {
            $this->buy()->assertOk();
        }
        $this->assertApiError($this->buy(), 409, 'TOO_MANY_ORDERS');
        $this->assertApiError($this->buy([], ['reward_id' => 1]), 401, 'TOKEN_INVALID');
        for ($i = 0; $i < 14; $i++) {
            $this->buy([], ['receiver' => ['name' => 'A', 'phone' => '09000000'.(10 + $i), 'address' => 'B']])->assertOk();
        }
        $this->assertApiError($this->buy([], ['receiver' => ['name' => 'A', 'phone' => '0900000099', 'address' => 'B']]), 429, 'RATE_LIMITED');
    }

    public function test_dang_nhap_google(): void
    {
        $h = $this->google();
        $this->getJson('/v1/store/web/me', $h)->assertOk()->assertExactJson(['name' => 'Lan Anh', 'linked' => false]);
        $raw = json_encode(DB::table('store_accounts')->get());
        foreach (['g-1', 'Lan Anh', 'lan@example.com'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
        $this->google();
        $this->assertSame(1, StoreAccount::query()->count());

        $o = $this->buy($h)->assertOk()->assertJsonPath('reward.discount', 30000)->assertJsonMissingPath('claim')->json('code');
        $this->getJson('/v1/store/orders', $h)->assertOk()->assertJsonPath('items.0.code', $o);
        $this->getJson("/v1/store/orders/$o", $h)->assertOk();
        $this->assertApiError($this->getJson("/v1/store/orders/$o", $this->google('g-2')), 404, 'NOT_FOUND');
        $this->deliver($o);
        $this->getJson('/v1/store/points', $h)->assertOk()->assertJsonPath('points', 12)->assertJsonPath('first_order', false);

        $this->assertApiError($this->getJson('/v1/store/web/me', $this->zalo()), 401, 'TOKEN_INVALID');
        $this->postJson('/v1/store/web/logout', [], $h)->assertOk();
        $this->assertApiError($this->getJson('/v1/store/orders', $h), 401, 'TOKEN_INVALID');
    }

    public function test_token_google_gia_bi_tu_choi(): void
    {
        $other = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $bad = ['sai chữ ký' => $this->idToken(key: $other), 'của ứng dụng khác' => $this->idToken(with: ['aud' => 'khac.apps.googleusercontent.com']), 'nơi cấp lạ' => $this->idToken(with: ['iss' => 'https://evil.vn']),
            'hết hạn' => $this->idToken(with: ['exp' => time() - 120]), 'khóa lạ' => $this->idToken(kid: 'khoa-9'), 'không ký' => $this->idToken(alg: 'none'), 'rác' => 'abc', 'rỗng' => '..'];
        foreach ($bad as $why => $token) {
            $res = $this->postJson('/v1/store/web/login', ['credential' => $token]);
            $this->assertSame(401, $res->status(), $why);
        }
        $this->assertSame(0, StoreAccount::query()->count());
        $token = substr($this->google()['Authorization'], 7);
        [$prefix, , $sign] = explode('.', $token);
        $this->assertApiError($this->getJson('/v1/store/web/me', ['Authorization' => "Bearer $prefix.1-9999999999.$sign"]), 401, 'TOKEN_INVALID');
        $this->travel(31)->days();
        $this->assertApiError($this->getJson('/v1/store/web/me', ['Authorization' => "Bearer $token"]), 401, 'TOKEN_INVALID');
    }

    public function test_mua_xong_moi_dang_nhap_thi_don_vao_tai_khoan(): void
    {
        $o = $this->buy()->json();
        $h = $this->google();
        $this->assertApiError($this->postJson('/v1/store/web/claim', ['code' => $o['code'], 'claim' => 'doan-mo'], $h), 404, 'NOT_FOUND');
        $this->postJson('/v1/store/web/claim', ['code' => $o['code'], 'claim' => $o['claim']], $h)->assertOk();
        $this->getJson("/v1/store/orders/{$o['code']}", $h)->assertOk();
        $this->postJson('/v1/store/web/claim', ['code' => $o['code'], 'claim' => $o['claim']], $this->google('g-2'))->assertOk();
        $this->assertApiError($this->getJson("/v1/store/orders/{$o['code']}", $this->google('g-2')), 404, 'NOT_FOUND');
    }

    public function test_noi_tai_khoan_web_voi_zalo(): void
    {
        $zalo = $this->zalo();
        $web = $this->google();
        $a = $this->buy($zalo, [], 'orders')->json('code');
        $b = $this->buy($web)->json('code');
        $this->deliver($a);
        $this->deliver($b);
        foreach ([$zalo, $web] as $i => $h) {
            $this->postJson('/v1/store/reviews', ['product_id' => 'tra-hoa-cuc', 'stars' => 4 + $i], $h)->assertOk();
        }
        $this->assertApiError($this->postJson('/v1/store/link-code', [], $web), 422, 'INVALID_INPUT');
        $code = $this->postJson('/v1/store/link-code', [], $zalo)->assertOk()->json('code');
        $this->assertApiError($this->postJson('/v1/store/web/link', ['code' => 'SAIMA123'], $web), 422, 'INVALID_INPUT');
        $this->postJson('/v1/store/web/link', ['code' => strtolower($code)], $web)->assertOk()->assertJsonPath('linked', true);

        $this->assertSame(['111'], StoreOrder::query()->distinct()->pluck('buyer')->all());
        $this->assertSame(4, StoreReview::query()->sole()->stars, 'Mỗi khách một đánh giá, giữ bên Zalo');
        foreach ([$zalo, $web] as $h) {
            $this->getJson('/v1/store/points', $h)->assertOk()->assertJsonPath('points', 24);
        }
        $this->assertSame('web', StoreOrder::query()->where('code', $b)->value('source'), 'Nguồn đơn không đổi khi nối');
        $this->getJson('/v1/admin/store/customers', $this->admin)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.kind', 'linked')->assertJsonPath('items.0.sources', ['zalo', 'web']);

        $this->assertApiError($this->postJson('/v1/store/web/link', ['code' => $code], $web), 409, 'ALREADY_LINKED');
        $again = $this->postJson('/v1/store/link-code', [], $zalo)->json('code');
        $this->assertApiError($this->postJson('/v1/store/web/link', ['code' => $again], $this->google('g-2')), 409, 'ZALO_TAKEN');
        $late = $this->postJson('/v1/store/link-code', [], $this->zalo('222'))->json('code');
        $this->travel(11)->minutes();
        $this->assertApiError($this->postJson('/v1/store/web/link', ['code' => $late], $this->google('g-2')), 422, 'INVALID_INPUT');
    }

    public function test_quan_tri_thay_nguon_don_va_khach(): void
    {
        $zalo = $this->buy($this->zalo(), [], 'orders')->json('code');
        $web = $this->buy($this->google())->json('code');
        $guest = $this->buy()->json('code');
        $codes = fn (string $source) => array_column($this->getJson("/v1/admin/store/orders?source=$source", $this->admin)->assertOk()->json('items'), 'source', 'code');
        $this->assertSame([$guest => 'web', $web => 'web', $zalo => 'zalo'], $codes(''));
        $this->assertSame([$guest => 'web', $web => 'web'], $codes('web'));
        $this->assertSame([$zalo => 'zalo'], $codes('zalo'));
        $this->getJson('/v1/admin/store/orders?source=web', $this->admin)->assertJsonPath('counts.new', 2);
        $kinds = fn (string $source) => array_column($this->getJson("/v1/admin/store/customers?source=$source", $this->admin)->assertOk()->json('items'), 'kind');
        $this->assertSame(['guest', 'web', 'zalo'], $kinds(''));
        $this->assertSame(['guest', 'web'], $kinds('web'));
        $this->getJson('/v1/admin/store/customers?source=zalo', $this->admin)->assertJsonPath('counts.total', 1);

        $id = StoreOrder::query()->where('code', $guest)->value('id');
        $this->patchJson("/v1/admin/store/orders/$id", ['payment' => 'paid'], $this->admin)->assertOk()->assertJsonPath('warning', '');
        $day = now()->toDateString();
        $this->assertSame(['web', 'web', 'zalo'], collect($this->getJson("/v1/admin/store/report/orders?from=$day&to=$day", $this->admin)->assertOk()->json('items'))->pluck('source')->sort()->values()->all());
    }

    public function test_xoa_du_lieu_khach_web(): void
    {
        $h = $this->google();
        $this->deleteJson('/v1/store/web/me', [], $h)->assertOk();
        $this->assertSame(0, StoreAccount::query()->count());
        $h = $this->google();
        $code = $this->buy($h)->json('code');
        $this->assertApiError($this->deleteJson('/v1/store/web/me', [], $h), 409, 'HAS_ORDERS');
        $this->deliver($code);
        $this->postJson('/v1/admin/store/customers/erase', ['buyer' => StoreAccount::query()->sole()->buyer], $this->admin)->assertOk();
        $this->assertSame(0, StoreAccount::query()->count());
        $this->assertApiError($this->getJson('/v1/store/web/me', $h), 401, 'TOKEN_INVALID');
        $this->assertApiError($this->postJson('/v1/store/web/lookup', ['code' => $code, 'phone' => '0912345678']), 404, 'NOT_FOUND');
    }

    public function test_chi_website_da_khai_goi_duoc_tu_trinh_duyet(): void
    {
        $this->getJson('/v1/store/web', ['Origin' => self::WEB])->assertOk()->assertHeader('Access-Control-Allow-Origin', self::WEB)->assertJsonPath('google_client_id', self::CLIENT);
        $this->assertNotSame('https://evil.vn', $this->getJson('/v1/store/web', ['Origin' => 'https://evil.vn'])->headers->get('Access-Control-Allow-Origin'));
        $this->assertNull($this->getJson('/v1/admin/store/orders', ['Origin' => self::WEB] + $this->admin)->headers->get('Access-Control-Allow-Origin'));
        $this->call('OPTIONS', '/v1/store/web/orders', server: ['HTTP_ORIGIN' => self::WEB, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type'])
            ->assertNoContent()->assertHeader('Access-Control-Allow-Origin', self::WEB);
        foreach (['tramoctam.vn', 'http://tramoctam.vn', 'https://tramoctam.vn/trang', '*'] as $bad) {
            $this->shop(['web_url' => $bad])->assertStatus(422);
        }
        $this->shop(['google_client_id' => ''])->assertOk();
        $this->assertApiError($this->postJson('/v1/store/web/login', ['credential' => 'abc']), 503, 'GOOGLE_LOGIN_OFF');
    }

    public function test_ten_mien_gia_khong_vao_duoc_tin_bao_don(): void
    {
        $this->shop(['telegram_token' => '123456:'.str_repeat('a', 35), 'telegram_chat' => '-1001'])->assertOk();
        $sent = function () {
            $this->postJson('http://trang-gia.example/v1/store/web/orders', ['ref' => 'don-so-00'.++$this->n, 'method' => 'cod', 'items' => [['product_id' => 'tra-hoa-cuc', 'quantity' => 1]],
                'receiver' => ['name' => 'Chị Lan', 'phone' => '0912345678', 'address' => '1 Phố Huế, Hà Nội']])->assertOk();

            return (string) collect(Http::recorded(fn ($r) => str_contains($r->url(), 'sendMessage')))->last()[0]['text'];
        };
        config(['app.url' => 'https://api.cua-hang.vn/']);
        $this->assertStringEndsWith('Xử lý: https://api.cua-hang.vn/quan-tri#store/don-hang', $sent());
        config(['app.url' => 'https://api.tenmien.vn']);      // chưa sửa địa chỉ mẫu
        $this->assertStringEndsWith('Xử lý: mở trang quản trị, mục Bán lẻ, tab Đơn hàng', $sent());
    }

    public function test_ma_bai_viet_qua_dai_khong_lam_loi_may_chu(): void
    {
        $this->getJson('/v1/store/articles/'.str_repeat('9', 30))->assertNotFound();
    }
}
