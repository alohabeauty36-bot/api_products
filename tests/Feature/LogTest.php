<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Setting;
use App\Services\ErrorLog;
use App\Services\LogFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** Nhật ký gọi API, lỗi máy chủ, file log. */
class LogTest extends TestCase
{
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->adminHeaders();
    }

    private function logs(string $query = ''): array
    {
        return $this->withHeaders($this->admin)->getJson("/v1/admin/logs?$query")->assertOk()->json();
    }

    public function test_ghi_ai_goi_api_nao_va_gap_loi_gi(): void
    {
        $account = $this->account();
        $this->login(password: 'sai');
        $token = $this->login(device: '5f0c9a3be1d2')->json('token');
        $this->withToken($token)->withHeader('X-App-Version', '0.19.0');
        $this->getJson('/v1/me?bi_mat=1')->assertOk();
        $this->getJson('/v1/products/khong-co/media')->assertNotFound();
        $account->update(['locked' => true]);
        $this->getJson('/v1/me')->assertForbidden();

        $data = $this->logs();
        $this->assertSame(['total' => 5, 'error' => 3, 'client' => 0, 'slow' => 0, 'admin' => 0], $data['counts']);
        $rows = collect($data['items'])->reverse()->values();
        $this->assertSame(['INVALID_CREDENTIALS', '', '', 'NOT_FOUND', 'ACCOUNT_LOCKED'], $rows->pluck('code')->all());
        $this->assertSame(['thuong'], $rows->pluck('username')->unique()->values()->all());
        $this->assertSame(['MAY--1', '5F0C-9A3B', '5F0C-9A3B', '5F0C-9A3B', '5F0C-9A3B'], $rows->pluck('device')->all());
        $this->assertSame('/v1/me', $rows[2]['path']);       // không ghi tham số trên địa chỉ
        $this->assertSame('v1/products/{id}/media', $rows[3]['route']);
        $this->assertSame('0.19.0', $rows[3]['app_version']);
        $this->assertStringContainsString('Đồng bộ kho', $rows[3]['message']);

        $this->assertSame(3, $this->logs('status=error')['total']);
        $this->assertSame(1, $this->logs('code=NOT_FOUND')['total']);
        $this->assertSame(5, $this->logs("account=$account->id")['total']);
        $this->assertSame(0, $this->logs('account=999')['total']);
        $this->travel(2)->days();
        $this->admin = $this->adminHeaders();
        $this->assertSame(0, $this->logs()['total']);
        $this->assertSame(5, $this->logs('days=7')['total']);
        $account->delete();
        $this->assertSame('thuong', $this->logs('days=7')['items'][0]['username']);
    }

    public function test_khong_ghi_mat_khau_hay_token(): void
    {
        $this->account();
        $token = $this->login()->json('token');
        $this->login('matkhaucuatoi', password: 'bi-mat-123');
        $this->withToken($token)->getJson('/v1/me');
        $all = json_encode(DB::table('api_logs')->get());
        foreach (['demo1234', 'bi-mat-123', 'matkhaucuatoi', $token, hash('sha256', $token)] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
        $this->assertStringContainsString('ma***', $all);
    }

    public function test_ban_cu_bi_chan_van_biet_khach_nao(): void
    {
        $this->account();
        $token = $this->login()->json('token');
        Setting::put(['app_version' => '0.20.0', 'min_version' => '0.20.0']);
        $this->withToken($token)->withHeader('X-App-Version', '0.19.0')->getJson('/v1/me')->assertStatus(426);
        $this->assertSame(['APP_OUTDATED', 'thuong'], [($r = $this->logs()['items'][0])['code'], $r['username']]);
    }

    public function test_trang_quan_tri_chi_ghi_khi_loi(): void
    {
        $this->withHeaders($this->admin)->getJson('/v1/admin/accounts')->assertOk();
        $this->getJson('/v1/admin/accounts/999')->assertNotFound();
        $data = $this->logs();
        $this->assertSame(1, $data['total']);
        $this->assertSame(['admin', 'chu', 404], [$data['items'][0]['source'], $data['items'][0]['username'], $data['items'][0]['status']]);
    }

    public function test_nguoi_la_quet_dia_chi_khong_lam_day_nhat_ky(): void
    {
        for ($i = 0; $i < 70; $i++) {
            $this->getJson("/v1/wp-login-$i");
        }
        $this->assertSame(60, $this->logs()['total']);
    }

    public function test_app_bao_lai_loi_khong_toi_duoc_may_chu(): void
    {
        $this->travelTo('2026-12-21 10:00:00');
        $this->account();
        $this->admin = $this->adminHeaders();
        $error = ['ago' => 600, 'method' => 'GET', 'path' => '/products', 'code' => 'OFFLINE', 'message' => 'ConnectTimeout', 'ms' => 8000];
        $this->assertApiError($this->postJson('/v1/app/errors', ['errors' => [$error]]), 401, 'TOKEN_INVALID');
        $this->withToken($this->login()->json('token'));
        $this->postJson('/v1/app/errors', ['errors' => [$error, ['code' => 'HTTP_508', 'status' => 508] + $error]])->assertNoContent();
        $this->assertApiError($this->postJson('/v1/app/errors', ['errors' => [['path' => '/me?token=abc'] + $error]]), 422, 'INVALID_INPUT');
        $data = $this->logs('status=client');
        $this->assertSame(2, $data['total']);
        $this->assertSame(['client', 'thuong', '/v1/products', 8000, '2026-12-21T09:50:00+07:00'], [$data['items'][0]['source'], $data['items'][0]['username'],
            $data['items'][0]['path'], $data['items'][0]['ms'], $data['items'][0]['created_at']]);
        $this->assertSame(2, $data['counts']['slow']);

        $sum = $this->withHeaders($this->admin)->getJson('/v1/admin/logs/summary')->assertOk()->json();
        $user = collect($sum['users'])->firstWhere('username', 'thuong');
        $this->assertSame([4, 3, 1], [$user['calls'], $user['errors'], $user['devices']]);
        $this->assertContains('HTTP_508', array_column($sum['errors'], 'code'));
        $this->assertContains('v1/auth/login', array_column($sum['routes'], 'route'));
    }

    public function test_loi_may_chu_duoc_gop_va_che_bi_mat(): void
    {
        $hash = '$2y$12$'.str_repeat('a', 53);
        $boom = fn (string $text) => ErrorLog::record(new RuntimeException($text));
        foreach ([1, 2, 3] as $i) {
            $boom("Hỏng dòng $i, password=abc123 $hash");
        }
        try {
            DB::table('accounts')->insert(['username' => 'x', 'password_hash' => 'gia-tri-bi-mat', 'khong_co' => 1]);
        } catch (\Throwable $e) {
            ErrorLog::record($e);
        }
        $items = $this->withHeaders($this->admin)->getJson('/v1/admin/server-errors')->assertOk()->json('items');
        $this->assertCount(2, $items);
        $this->assertEqualsCanonicalizing([1, 3], array_column($items, 'count'));
        $this->assertStringStartsWith('tests/Feature/LogTest.php:', $items[0]['place']);       // không chỉ vào vendor
        $all = json_encode($items, JSON_UNESCAPED_UNICODE);
        foreach (['abc123', $hash, 'gia-tri-bi-mat', base_path()] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
        $this->deleteJson("/v1/admin/server-errors/{$items[0]['id']}")->assertNoContent();
        $this->getJson('/v1/admin/server-errors')->assertJsonCount(1, 'items');
    }

    public function test_chua_cap_nhat_bang_thi_noi_ro_va_khong_hong_api(): void
    {
        $this->account();
        $token = $this->login()->json('token');
        Schema::drop('api_logs');
        $this->withToken($token)->getJson('/v1/me')->assertOk();        // nhật ký hỏng, API vẫn chạy
        $res = $this->withHeaders($this->admin)->getJson('/v1/admin/logs');
        $this->assertApiError($res, 503, 'NEEDS_UPDATE');
        $this->assertStringContainsString('/cai-dat', $res->json('error.message'));
        $this->artisan('migrate:fresh');
    }

    public function test_doc_file_log(): void
    {
        $path = storage_path('logs/thu-nghiem.log');
        file_put_contents($path, "[2026-12-20 08:00:00] production.ERROR: Lỗi A {\"password\":\"abc\"}\n#0 dòng 1\n[20-Dec-2026 09:00:00 UTC] PHP Fatal error:  Hết bộ nhớ in /x.php\n");
        try {
            $res = $this->withHeaders($this->admin)->getJson('/v1/admin/log-files?name=thu-nghiem.log')->assertOk()->assertJsonCount(2, 'entries')
                ->assertJsonPath('entries.1.level', 'error');
            $this->assertStringContainsString('Hết bộ nhớ', $res->json('entries.0.title'));
            $this->assertStringNotContainsString('abc', $res->json('entries.1.title'));
            foreach (['../../.env', '.env', '/etc/passwd'] as $bad) {
                $this->assertNull(LogFiles::entries($bad));
                $this->assertApiError($this->getJson('/v1/admin/log-files?name='.urlencode($bad)), 404, 'NOT_FOUND');
            }
        } finally {
            unlink($path);
        }
    }

    public function test_khach_khong_xem_duoc_nhat_ky(): void
    {
        $this->account();
        $this->withToken($this->login()->json('token'));
        foreach (['logs', 'logs/summary', 'server-errors', 'log-files'] as $path) {
            $this->assertApiError($this->getJson("/v1/admin/$path"), 401, 'TOKEN_INVALID');
        }
        $this->assertSame(2, Account::query()->count());
    }
}
