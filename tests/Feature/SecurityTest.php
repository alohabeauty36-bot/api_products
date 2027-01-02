<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Setting;
use App\Models\Token;
use App\Services\AdminAccount;
use App\Services\ApiLog;
use App\Services\Attempts;
use App\Services\IpGuard;
use App\Services\Security;
use App\Services\Totp;
use App\Services\Vault;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Đóng vai kẻ tấn công: mỗi cách vào phải bị chặn. */
class SecurityTest extends TestCase
{
    private function admin(): static
    {
        return $this->withHeaders($this->adminHeaders());
    }

    private function raw(string $token, array $headers, string $uri = '/v1/me', string $method = 'GET', array $data = []): TestResponse
    {
        $this->sign = false;
        $res = $this->withToken($token)->json($method, $uri, $data, $headers);
        $this->sign = true;

        return $res;
    }

    // ---------------------------------------------------------------- chữ ký
    public function test_trom_token_khong_goi_duoc_tu_may_khac(): void
    {
        $this->account();
        $token = $this->login(device: 'may-1')->json('token');
        $this->withToken($token)->getJson('/v1/me')->assertOk();
        $this->assertApiError($this->raw($token, []), 426, 'APP_OUTDATED');
        $this->assertApiError($this->raw($token, $this->signature('ke-trom', 'GET', '/v1/me', '[]')), 401, 'SIGNATURE_INVALID');
        // Lộ cả database: có khóa công khai cũng không ký được
        $this->assertNotSame('', DB::table('devices')->value('public_key'));
        $this->assertDatabaseMissing('tokens', ['token_hash' => $token]);
    }

    public function test_gui_lai_va_sua_goi_tin(): void
    {
        $this->account();
        $this->product();
        $token = $this->login(device: 'may-1')->json('token');
        $good = $this->signature('may-1', 'GET', '/v1/products?page=1&per_page=1', '[]');
        $this->raw($token, $good, '/v1/products?page=1&per_page=1')->assertOk();
        $this->assertApiError($this->raw($token, $good, '/v1/products?page=1&per_page=1'), 401, 'REQUEST_REPLAYED');
        foreach ([['/v1/products?page=2&per_page=1'], ['/v1/me'], ['/v1/products']] as [$uri]) {
            $this->assertApiError($this->raw($token, $this->signature('may-1', 'GET', '/v1/products?page=1&per_page=1', '[]'), $uri), 401, 'SIGNATURE_INVALID');
        }
        $error = ['errors' => [['ago' => 1, 'method' => 'GET', 'path' => '/me', 'code' => 'OFFLINE']]];
        $sig = $this->signature('may-1', 'POST', '/v1/app/errors', json_encode($error));
        $error['errors'][0]['code'] = 'SUA';
        $this->assertApiError($this->raw($token, $sig, '/v1/app/errors', 'POST', $error), 401, 'SIGNATURE_INVALID');
        // Gói tin cũ hơn 5 phút, hoặc đồng hồ sai: trả giờ máy chủ để app tự chỉnh
        $res = $this->raw($token, $this->signature('may-1', 'GET', '/v1/me', '[]', time() - 400));
        $this->assertApiError($res, 401, 'CLOCK_SKEW');
        $this->assertEqualsWithDelta(time(), $res->json('error.server_time'), 3);
        foreach ([['X-Nonce' => 'ngan'], ['X-Timestamp' => 'abc'], ['X-Signature' => '???']] as $bad) {
            $this->assertApiError($this->raw($token, $bad + $this->signature('may-1', 'GET', '/v1/me', '[]')), 401, 'SIGNATURE_INVALID');
        }
    }

    public function test_dang_nhap_phai_co_khoa_that_cua_may(): void
    {
        $this->account();
        $body = ['username' => 'thuong', 'password' => 'demo1234', 'device_id' => 'may-1'];
        $this->sign = false;
        $this->assertApiError($this->postJson('/v1/auth/login', $body), 426, 'APP_OUTDATED');
        // Gửi khóa công khai của máy khác nhưng không có khóa riêng
        $body['public_key'] = $this->publicKey('nan-nhan');
        $this->assertApiError($this->postJson('/v1/auth/login', $body, $this->signature('ke-trom', 'POST', '/v1/auth/login', json_encode($body))), 401, 'SIGNATURE_INVALID');
        $rsa = openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 1024]))['key'];
        foreach (['abc', str_replace(["\n", '-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----'], '', $rsa)] as $bad) {
            $this->assertApiError($this->postJson('/v1/auth/login', ['public_key' => $bad] + $body), 422, 'INVALID_INPUT');
        }
        $this->assertDatabaseCount('tokens', 0);
        Security::put(['require_signature' => false]);
        unset($body['public_key']);
        $token = $this->postJson('/v1/auth/login', $body)->assertOk()->json('token');
        $this->withToken($token)->getJson('/v1/me')->assertOk();
    }

    public function test_phien_app_het_han_khi_bo_lau(): void
    {
        $this->account(with: ['expires_at' => null]);
        $token = $this->login()->json('token');
        foreach ([1, 20, 20] as $days) {        // còn dùng thì còn hạn
            $this->travel($days)->days();
            $this->withToken($token)->getJson('/v1/me')->assertOk();
        }
        $this->travel(31)->days();
        $this->assertApiError($this->withToken($token)->getJson('/v1/me'), 401, 'TOKEN_INVALID');
    }

    // ---------------------------------------------------------------- quản lý API
    public function test_tat_va_gioi_han_tung_api(): void
    {
        $this->account();
        $this->account('vip', 'vip');
        [$a, $b] = [$this->login()->json('token'), $this->login('vip', 'may-2')->json('token')];
        $admin = $this->adminHeaders();
        $put = fn (array $x) => $this->withHeaders($admin)->putJson('/v1/admin/apis', $x);
        $put(['key' => 'GET v1/products', 'enabled' => false, 'limit' => 60, 'message' => 'Kho đang kiểm kê'])->assertOk();
        $res = $this->withToken($a)->getJson('/v1/products');
        $this->assertApiError($res, 503, 'API_DISABLED');
        $this->assertSame('Kho đang kiểm kê', $res->json('error.message'));
        $this->withToken($a)->getJson('/v1/me')->assertOk();

        $put(['key' => 'GET v1/products', 'enabled' => true, 'limit' => 3])->assertOk();
        for ($i = 0; $i < 3; $i++) {
            $this->withToken($a)->getJson('/v1/products')->assertOk();
        }
        $this->assertApiError($this->withToken($a)->getJson('/v1/products'), 429, 'RATE_LIMITED');
        $this->withToken($b)->getJson('/v1/products')->assertOk();        // khách khác không bị ảnh hưởng
        $this->travel(61)->seconds();
        $this->withToken($a)->getJson('/v1/products')->assertOk();

        foreach ([['key' => 'POST v1/auth/logout', 'enabled' => false, 'limit' => 60], ['key' => 'v1/admin', 'enabled' => false, 'limit' => 300],
            ['key' => 'v1/admin', 'enabled' => true, 'limit' => 5]] as $bad) {
            $this->assertApiError($put($bad), 422, 'INVALID_INPUT');
        }
        $this->assertApiError($put(['key' => 'GET v1/khong-co', 'enabled' => true, 'limit' => 5]), 404, 'NOT_FOUND');
        $row = collect($this->withHeaders($admin)->getJson('/v1/admin/apis')->assertOk()->json('items'))->firstWhere('key', 'GET v1/products');
        $this->assertSame([7, 2, 1, 3, 60], [$row['calls'], $row['errors'], $row['limited'], $row['limit'], $row['default_limit']]);
    }

    public function test_moi_api_cua_app_deu_co_trong_danh_muc(): void
    {
        $routes = collect(app('router')->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'v1/') && ! str_starts_with($r->uri(), 'v1/admin'));
        $this->assertGreaterThan(5, $routes->count());
        foreach ($routes as $r) {
            $key = $r->methods()[0].' '.$r->uri();
            $this->assertArrayHasKey($key, config('api_catalog'));
            $this->assertContains('api.rule', $r->gatherMiddleware(), $key);
            $this->assertSame(config('api_catalog')[$key]['auth'] === 'signed', in_array('token:app', $r->gatherMiddleware(), true), $key);
        }
        foreach (app('router')->getRoutes() as $r) {
            if (str_starts_with($r->uri(), 'v1/admin') && $r->uri() !== 'v1/admin/login') {
                $this->assertContains('token:admin', $r->gatherMiddleware(), $r->uri());
            }
        }
    }

    // ---------------------------------------------------------------- IP
    public function test_tu_chan_noi_goi_sai_lien_tuc(): void
    {
        Security::put(['block_after' => 10]);
        $this->account();
        $good = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->login()->json('token');
        for ($i = 0; $i < 10; $i++) {
            $this->getJson("/v1/wp-admin-$i")->assertNotFound();
        }
        $res = $this->getJson('/v1/app/latest');
        $this->assertApiError($res, 403, 'IP_BLOCKED');
        $this->assertApiError($this->getJson('/v1/store'), 503, 'STORE_CLOSED');       // người mua lẻ chung mạng không bị chặn, chưa đăng nhập cũng vậy
        $this->withToken($good)->getJson('/v1/me')->assertOk();       // khách thật chung mạng vẫn dùng được
        $this->withoutHeader('Authorization')->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])->getJson('/v1/app/latest')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->travel(61)->minutes();
        $this->getJson('/v1/app/latest')->assertOk();
    }

    public function test_khong_tu_khai_ip_khac_duoc(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->getJson('/v1/app/latest', ['X-Forwarded-For' => '8.8.8.8'])->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '104.16.1.1'])->getJson('/v1/app/latest', ['X-Forwarded-For' => '1.2.3.4, 198.51.100.7'])->assertOk();    // qua Cloudflare
        $this->assertSame(['203.0.113.9', '198.51.100.7'], DB::table('api_logs')->orderBy('id')->pluck('ip')->all());
        $this->assertSame(IpGuard::key('2001:db8:1:2:aaaa::1'), IpGuard::key('2001:db8:1:2:bbbb::9'));
    }

    public function test_chan_tay_va_noi_duoc_vao_quan_tri(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $admin = $this->adminHeaders();
        $this->withHeaders($admin);
        $this->assertApiError($this->postJson('/v1/admin/security/blocks', ['ip' => '203.0.113.9']), 422, 'INVALID_INPUT');
        $id = $this->postJson('/v1/admin/security/blocks', ['ip' => '198.51.100.7', 'reason' => 'Dò mật khẩu'])->assertOk()->json('blocks.0.id');
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);
        $this->assertApiError($this->getJson('/v1/admin/accounts'), 403, 'IP_BLOCKED');       // chặn tay: có phiên cũng không vào
        $this->get('/quan-tri')->assertForbidden();
        $this->assertApiError($this->getJson('/v1/store'), 403, 'IP_BLOCKED');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->deleteJson("/v1/admin/security/blocks/$id")->assertOk()->assertJsonCount(0, 'blocks');

        $this->assertApiError($this->putJson('/v1/admin/security', ['admin_ips' => ['8.8.8.8']]), 422, 'INVALID_INPUT');
        $this->putJson('/v1/admin/security', ['admin_ips' => ['203.0.113.9']])->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);
        $this->assertApiError($this->getJson('/v1/admin/accounts'), 403, 'IP_NOT_ALLOWED');
        $this->assertApiError($this->postJson('/v1/admin/login', ['username' => 'chu', 'password' => 'demo1234']), 403, 'IP_NOT_ALLOWED');
        $this->getJson('/v1/app/latest')->assertOk();             // API của khách không bị giới hạn này
        AdminAccount::save('chu', 'matkhau-moi-dai');            // đường cứu: trang /cai-dat
        $this->postJson('/v1/admin/login', ['username' => 'chu', 'password' => 'matkhau-moi-dai'])->assertOk();
    }

    // ---------------------------------------------------------------- quản trị
    public function test_chiem_duoc_phien_thi_khong_tao_duoc_duong_vao_khac(): void
    {
        $this->admin();
        $me = Account::query()->firstWhere('username', 'chu');
        $new = ['username' => 'ke-trom', 'password' => 'mat-khau-dai', 'plan' => 'admin'];
        $this->assertApiError($this->postJson('/v1/admin/accounts', $new), 422, 'INVALID_INPUT');
        $this->assertApiError($this->postJson('/v1/admin/accounts', $new + ['confirm_password' => 'doan-bua']), 401, 'INVALID_CREDENTIALS');
        $this->assertDatabaseMissing('accounts', ['username' => 'ke-trom']);
        $this->assertApiError($this->patchJson("/v1/admin/accounts/$me->id", ['password' => 'mat-khau-dai']), 422, 'INVALID_INPUT');
        // Không vòng qua tài khoản khách rồi nâng lên quản trị
        $id = $this->postJson('/v1/admin/accounts', ['plan' => 'vip'] + $new)->assertCreated()->json('id');
        $this->assertApiError($this->patchJson("/v1/admin/accounts/$id", ['plan' => 'admin']), 422, 'INVALID_INPUT');
        $ok = ['confirm_password' => 'demo1234'];
        $this->patchJson("/v1/admin/accounts/$id", ['plan' => 'admin', 'permissions' => ['orders', 'report']] + $ok)->assertOk();
        // Nhân viên: đổi quyền thì hỏi, sửa họ tên mà quyền giữ nguyên thì không
        $this->patchJson("/v1/admin/accounts/$id", ['plan' => 'admin', 'permissions' => ['report', 'orders'], 'full_name' => 'Lan'])->assertOk();
        $this->assertApiError($this->patchJson("/v1/admin/accounts/$id", ['permissions' => null]), 422, 'INVALID_INPUT');

        // Bật xác minh 2 bước thì cần thêm mã
        $secret = $this->postJson('/v1/admin/security/two-step')->json('secret');
        $code = fn () => Totp::code($secret, intdiv(now()->getTimestamp(), 30));
        $this->travelTo(now()->startOfMinute());
        $this->putJson('/v1/admin/security/two-step', ['otp' => $code()])->assertOk();
        $this->travel(30)->seconds();
        $change = ['password' => 'mat-khau-moi-dai'] + $ok;
        $this->assertApiError($this->patchJson("/v1/admin/accounts/$me->id", $change), 401, 'OTP_REQUIRED');
        $this->patchJson("/v1/admin/accounts/$me->id", $change + ['otp' => $code()])->assertOk();
        $this->postJson('/v1/admin/login', ['username' => 'chu', 'password' => 'mat-khau-moi-dai', 'otp' => 'x'])->assertStatus(401)->assertJsonPath('error.code', 'OTP_INVALID');
    }

    public function test_xac_minh_hai_buoc(): void
    {
        // Mã mẫu trong RFC 6238 (SHA1, khóa "12345678901234567890")
        $this->assertSame('287082', Totp::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1));
        $this->travelTo(now()->startOfMinute());
        $other = $this->adminHeaders();
        $this->admin();
        $secret = $this->postJson('/v1/admin/security/two-step')->assertOk()->json('secret');
        $now = fn (int $off = 0) => Totp::code($secret, intdiv(now()->getTimestamp(), 30) + $off);
        $this->assertApiError($this->putJson('/v1/admin/security/two-step', ['otp' => '000000']), 422, 'INVALID_INPUT');
        $this->postJson('/v1/admin/login', $pass = ['username' => 'chu', 'password' => 'demo1234'])->assertOk();        // chưa bật xong thì chưa đòi
        $codes = $this->putJson('/v1/admin/security/two-step', ['otp' => $now()])->assertOk()->json('recovery_codes');
        $this->assertCount(8, $codes);
        $this->assertApiError($this->withHeaders($other)->getJson('/v1/admin/accounts'), 401, 'TOKEN_INVALID');       // phiên khác bị cho ra
        $stored = json_encode(DB::table('accounts')->get());
        $this->assertStringNotContainsString($secret, $stored);
        $this->assertStringNotContainsString($codes[0], $stored);

        $login = fn (?string $otp) => $this->postJson('/v1/admin/login', $pass + array_filter(['otp' => $otp]));
        $this->assertApiError($login(null), 401, 'OTP_REQUIRED');
        $this->assertApiError($login($now()), 401, 'OTP_INVALID');            // mã vừa dùng để bật, không dùng lại được
        $this->travel(30)->seconds();
        $login($now())->assertOk();
        $this->assertApiError($login($now()), 401, 'OTP_INVALID');
        $login($codes[0])->assertOk();
        $this->assertApiError($login($codes[0]), 401, 'OTP_INVALID');
        // Sai mật khẩu thì không được biết có xác minh 2 bước hay không
        $this->assertApiError($this->postJson('/v1/admin/login', ['username' => 'chu', 'password' => 'sai']), 401, 'INVALID_CREDENTIALS');
        for ($i = 0; $i < 4; $i++) {
            $this->assertApiError($login('111111'), 401, 'OTP_INVALID');
        }
        $this->travel(30)->seconds();
        $this->assertApiError($login($now()), 429, 'RATE_LIMITED');           // dò mã: khóa 15 phút, kể cả mã đúng
        AdminAccount::save('chu', 'matkhau-moi-dai');
        $this->postJson('/v1/admin/login', ['username' => 'chu', 'password' => 'matkhau-moi-dai'])->assertOk();
    }

    public function test_phien_quan_tri_tu_dong_va_dang_xuat_tu_xa(): void
    {
        $this->admin();
        $other = $this->adminHeaders();
        $sessions = $this->getJson('/v1/admin/security')->assertOk()->json('sessions');
        $this->assertCount(2, $sessions);
        $id = collect($sessions)->firstWhere('current', false)['id'];
        $this->deleteJson("/v1/admin/security/sessions/$id")->assertOk()->assertJsonCount(1, 'sessions');
        $this->travel(90)->minutes();
        $this->getJson('/v1/admin/accounts')->assertOk();
        $this->travel(121)->minutes();
        $this->assertApiError($this->getJson('/v1/admin/accounts'), 401, 'TOKEN_INVALID');
        $this->assertApiError($this->withHeaders($other)->getJson('/v1/admin/accounts'), 401, 'TOKEN_INVALID');

        $this->account();
        $token = $this->login()->json('token');
        $this->admin()->deleteJson('/v1/admin/security/app-sessions')->assertOk()->assertJsonPath('app_sessions', 0);
        $this->assertApiError($this->withToken($token)->getJson('/v1/me'), 401, 'TOKEN_INVALID');
    }

    // ---------------------------------------------------------------- dữ liệu khách
    public function test_thong_tin_khach_duoc_ma_hoa_trong_database(): void
    {
        $this->admin();
        $id = $this->postJson('/v1/admin/accounts', ['username' => 'an', 'password' => 'matkhau1', 'plan' => 'vip', 'full_name' => 'Lê Thị Hoa', 'note' => 'SĐT 0900111222'])
            ->assertCreated()->assertJsonPath('full_name', 'Lê Thị Hoa')->json('id');
        $this->postJson('/v1/auth/login', ['username' => 'an', 'password' => 'matkhau1', 'device_id' => 'm1', 'device_name' => 'PC-CUA-AN'])->assertOk();
        $raw = json_encode([DB::table('accounts')->find($id), DB::table('devices')->first()], JSON_UNESCAPED_UNICODE);
        foreach (['Thị Hoa', '0900111222', 'PC-CUA-AN', 'matkhau1'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
        $this->getJson('/v1/admin/accounts?q=thị hoa')->assertJsonPath('total', 1)->assertJsonPath('items.0.note', 'SĐT 0900111222');
        $this->getJson('/v1/admin/accounts?q=0900111')->assertJsonPath('total', 1);
        $this->getJson('/v1/admin/accounts?q=khong-co')->assertJsonPath('total', 0);
        $this->getJson('/v1/admin/devices')->assertJsonPath('items.0.name', 'PC-CUA-AN');
        $this->assertSame('v1:chữ khách gõ', Vault::open(Vault::seal('v1:chữ khách gõ')));
        $this->assertNotSame(Vault::seal('a'), Vault::seal('a'));
        $this->assertSame(Vault::UNREADABLE, Vault::open(substr(Vault::seal('abcdef'), 0, -4).'AAAA'));       // bị sửa thì biết
        // Không trả bí mật ra ngoài
        $this->assertStringNotContainsString('totp', $this->getJson("/v1/admin/accounts/$id")->getContent());
    }

    public function test_header_bao_ve_va_goi_tin_qua_lon(): void
    {
        $this->getJson('/v1/app/latest')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertNull($this->getJson('/v1/app/latest')->headers->get('Access-Control-Allow-Origin'));
        $this->withServerVariables(['CONTENT_LENGTH' => 70000]);
        $this->assertApiError($this->postJson('/v1/auth/login', ['username' => 'a']), 413, 'TOO_LARGE');
    }

    public function test_mat_khau_yeu_bi_tu_choi(): void
    {
        $this->admin();
        $this->assertApiError($this->postJson('/v1/admin/accounts', ['username' => 'a', 'password' => '1234567', 'plan' => 'vip']), 422, 'INVALID_INPUT');
        $this->assertApiError($this->postJson('/v1/admin/accounts', ['username' => 'a', 'password' => '123456789', 'plan' => 'admin']), 422, 'INVALID_INPUT');
    }

    public function test_nhat_ky_ghi_ai_thay_doi_gi_trong_quan_tri(): void
    {
        $this->admin()->postJson('/v1/admin/accounts', ['username' => 'moi', 'password' => 'bi-mat-12345', 'plan' => 'vip'])->assertCreated();
        $log = $this->getJson('/v1/admin/logs?status=admin')->assertJsonPath('total', 1)->json('items.0');
        $this->assertSame(['chu', 'v1/admin/accounts'], [$log['username'], $log['route']]);
        $this->assertStringContainsString('plan', $log['message']);
        $this->assertStringNotContainsString('bi-mat-12345', json_encode($log));
    }

    public function test_don_dep_du_lieu_cu(): void
    {
        DB::table('api_logs')->insert(['created_at' => now()->subDays(8), 'source' => 'app', 'method' => 'GET', 'path' => '/v1/me', 'status' => 200, 'ip' => '203.0.113.9']);
        DB::table('request_nonces')->insert(['nonce' => str_repeat('a', 40), 'created_at' => now()->subHour()]);
        for ($i = 0; $i < 4000 && (DB::table('request_nonces')->exists() || DB::table('api_logs')->where('ip', '203.0.113.9')->exists()); $i++) {
            (new \ReflectionMethod(ApiLog::class, 'prune'))->invoke(null);
        }
        $this->assertSame('', DB::table('api_logs')->value('ip'));
        $this->assertDatabaseCount('request_nonces', 0);
        $this->assertSame(0, Token::query()->count());
        $this->assertSame('', Setting::all()['security_json']);
        $this->assertSame(0, Account::query()->count());
    }

    public function test_goi_head_khong_lach_duoc_gioi_han_va_cong_tat(): void
    {
        $limit = Security::apis()['GET v1/app/latest']['limit'];
        for ($i = 0; $i < $limit; $i++) {
            $this->call('HEAD', '/v1/app/latest')->assertOk();
        }
        $this->call('HEAD', '/v1/app/latest')->assertStatus(429);
        $this->assertApiError($this->getJson('/v1/app/latest'), 429, 'RATE_LIMITED');
        Setting::put(['api_rules' => json_encode(['GET v1/app/latest' => ['enabled' => false]])]);
        $this->call('HEAD', '/v1/app/latest')->assertStatus(503);
    }

    public function test_do_mat_khau_doi_ipv6_trong_cung_mang_van_bi_khoa(): void
    {
        $try = fn (string $password, int $n) => $this->withServerVariables(['REMOTE_ADDR' => "2001:db8:1:2::$n"])->postJson('/v1/admin/login', ['username' => 'quantri', 'password' => $password]);
        AdminAccount::save('quantri', 'mat-khau-dung-1');
        for ($i = 1; $i <= 4; $i++) {
            $this->assertApiError($try('sai', $i), 401, 'INVALID_CREDENTIALS');
        }
        $try('mat-khau-dung-1', 5)->assertOk();     // đúng thì đếm lại từ đầu
        for ($i = 1; $i <= 5; $i++) {
            $this->assertApiError($try('sai', $i), 401, 'INVALID_CREDENTIALS');
        }
        $this->assertApiError($try('mat-khau-dung-1', 6), 429, 'RATE_LIMITED');
    }

    /** Lượt đầu chưa kiểm tra xong mà lượt sau đã tới thì vẫn phải được đếm: số lượt giữ chỗ không bao giờ quá giới hạn. */
    public function test_luot_thu_duoc_dem_truoc_khi_kiem_tra_mat_khau(): void
    {
        $this->assertSame([true, true, false, false], array_map(fn () => Attempts::take('thu', 2, 60), range(1, 4)));
        Attempts::giveBack('thu', 60);
        $this->assertTrue(Attempts::take('thu', 2, 60));
    }
}
