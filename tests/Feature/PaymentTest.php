<?php

namespace Tests\Feature;

use App\Services\Payment;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Lịch sử gia hạn, doanh thu, tự gia hạn khi SePay báo tiền về. */
class PaymentTest extends TestCase
{
    private function setup_pay(array $with = []): array
    {
        return $this->withHeaders($this->adminHeaders())->putJson('/v1/admin/pay-settings', array_merge([
            'enabled' => true, 'prefix' => 'gh', 'bank_bin' => '970436', 'account_no' => '0123456789', 'account_name' => 'Nguyễn Văn Chủ',
            'prices' => ['standard' => ['1' => 150000, '3' => 400000, '6' => null, '12' => 0], 'vip' => ['1' => 300000]]], $with))->assertOk()->json();
    }

    private function sepay(array $data, ?string $key = null)
    {
        $key ??= Payment::config()['webhook_key'];

        return $this->withHeaders(['Authorization' => "Apikey $key"])->postJson('/v1/pay/sepay', array_merge([
            'id' => random_int(1, 1e9), 'gateway' => 'Vietcombank', 'transactionDate' => '2026-12-22 10:00:00', 'accountNumber' => '0123456789',
            'code' => null, 'content' => '', 'transferType' => 'in', 'transferAmount' => 150000, 'accumulated' => 0, 'referenceCode' => 'FT1'], $data));
    }

    public function test_cai_dat_thanh_toan(): void
    {
        $s = $this->setup_pay();
        $this->assertSame('GH', $s['prefix']);
        $this->assertSame('NGUYEN VAN CHU', $s['account_name']);
        $this->assertSame(['standard' => ['1' => 150000, '3' => 400000], 'vip' => ['1' => 300000]], $s['prices']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $s['webhook_key']);
        $this->assertTrue($s['ready']);
        $this->assertStringEndsWith('/v1/pay/sepay', $s['webhook_url']);
        $this->assertSame($s['webhook_key'], $this->setup_pay()['webhook_key'], 'Lưu lại không đổi khóa');
        $this->assertNotSame($s['webhook_key'], $this->postJson('/v1/admin/pay-settings/key')->json('webhook_key'));
        $this->assertApiError($this->putJson('/v1/admin/pay-settings', ['enabled' => true, 'prefix' => 'GH', 'bank_bin' => '', 'account_no' => '', 'account_name' => '']), 422, 'INVALID_INPUT');
    }

    public function test_app_nhan_thong_tin_chuyen_khoan_kem_ma_vietqr(): void
    {
        $account = $this->account();
        $this->assertArrayNotHasKey('renew', $this->login()->json());     // chưa bật
        $this->setup_pay();
        $renew = $this->login()->assertOk()->json('renew');
        $this->assertSame(['code' => "GH$account->id", 'bank' => 'Vietcombank', 'account_no' => '0123456789', 'account_name' => 'NGUYEN VAN CHU'],
            array_intersect_key($renew, array_flip(['code', 'bank', 'account_no', 'account_name'])));
        $this->assertSame([[1, 150000], [3, 400000]], array_map(fn ($p) => [$p['months'], $p['amount']], $renew['prices']));
        $qr = $renew['prices'][0]['qr'];
        $this->assertStringStartsWith('000201010212', $qr);
        $this->assertStringContainsString('0010A000000727', $qr);
        $this->assertStringContainsString('970436', $qr);
        $this->assertStringContainsString('5406150000', $qr);
        $this->assertStringContainsString("GH$account->id", $qr);
        $this->assertMatchesRegularExpression('/6304[0-9A-F]{4}$/', $qr);
    }

    public function test_het_han_thi_cau_bao_co_cach_chuyen_khoan(): void
    {
        $account = $this->account(with: ['expires_at' => now()->subDay()]);
        $this->assertStringNotContainsString('Tự gia hạn', $this->login()->json('error.message'));
        $this->setup_pay();
        $message = $this->login()->assertStatus(403)->json('error.message');
        $this->assertStringContainsString("chuyển 150.000đ (1 tháng) tới Vietcombank 0123456789 NGUYEN VAN CHU, nội dung GH$account->id", $message);
    }

    public function test_vietqr_dung_ma_kiem_tra(): void
    {
        // Mẫu tính tay: CRC16-CCITT (0xFFFF) của chuỗi chuẩn "123456789" là 29B1
        $method = new \ReflectionMethod(Payment::class, 'crc16');
        $this->assertSame(0x29B1, $method->invoke(null, '123456789'));
    }

    public function test_tien_ve_dung_ma_dung_gia_thi_tu_gia_han(): void
    {
        $account = $this->account(with: ['expires_at' => '2027-01-10 23:59:59']);
        $this->setup_pay();
        $this->sepay(['id' => 1001, 'content' => "MBVCB.123 GH{$account->id} chuyen tien", 'transferAmount' => 400000])
            ->assertOk()->assertJson(['success' => true, 'status' => 'applied']);
        $this->assertSame('2027-04-10 23:59:59', $account->fresh()->expires_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('renewals', ['account_id' => $account->id, 'months' => 3, 'amount' => 400000, 'source' => 'bank']);

        // SePay gửi lại cùng giao dịch: không cộng thêm
        $this->sepay(['id' => 1001, 'content' => "GH{$account->id}", 'transferAmount' => 400000])->assertOk()->assertJson(['status' => 'duplicate']);
        $this->assertSame(1, DB::table('renewals')->count());
    }

    public function test_tien_ve_khong_khop_cho_xu_ly_tay(): void
    {
        $account = $this->account(with: ['expires_at' => now()->subDays(3)]);
        $this->setup_pay();
        $this->sepay(['id' => 1, 'content' => 'chuyen tien', 'transferAmount' => 150000])->assertJson(['status' => 'unmatched']);
        $this->sepay(['id' => 2, 'content' => "GH{$account->id}", 'transferAmount' => 123000])->assertJson(['status' => 'unmatched']);
        $this->sepay(['id' => 3, 'content' => 'GH999999', 'transferAmount' => 150000])->assertJson(['status' => 'unmatched']);
        $this->sepay(['id' => 4, 'content' => "AGH{$account->id}0", 'transferAmount' => 150000])->assertJson(['status' => 'unmatched']);
        $this->sepay(['id' => 5, 'content' => "GH{$account->id}", 'transferType' => 'out'])->assertJson(['status' => 'skipped']);
        $this->sepay(['id' => 6, 'content' => "GH{$account->id}", 'accountNumber' => '999'])->assertJson(['status' => 'skipped']);
        $this->assertTrue($account->fresh()->expired());

        $admin = $this->adminHeaders();
        $list = $this->withHeaders($admin)->getJson('/v1/admin/payments?status=unmatched')->assertOk();
        $list->assertJson(['counts' => ['unmatched' => 4, 'applied' => 0]]);
        $wrongAmount = collect($list->json('items'))->firstWhere('amount', 123000);
        $this->assertStringContainsString('không khớp bảng giá', $wrongAmount['note']);
        $this->assertSame('thuong', $wrongAmount['username']);

        $this->postJson("/v1/admin/payments/{$wrongAmount['id']}/apply", ['account_id' => $account->id, 'months' => 1])->assertOk();
        $this->assertFalse($account->fresh()->expired());
        $this->assertDatabaseHas('renewals', ['account_id' => $account->id, 'months' => 1, 'amount' => 123000, 'source' => 'bank', 'by' => 'chu']);
        $this->assertApiError($this->postJson("/v1/admin/payments/{$wrongAmount['id']}/apply", ['account_id' => $account->id, 'months' => 1]), 422, 'INVALID_INPUT');

        $other = collect($list->json('items'))->firstWhere('content', 'chuyen tien');
        $this->deleteJson("/v1/admin/payments/{$other['id']}")->assertNoContent();
        $this->getJson('/v1/admin/payments')->assertJson(['counts' => ['unmatched' => 2, 'applied' => 1, 'ignored' => 1]]);
    }

    public function test_sepay_gui_trung_cung_luc_khong_loi(): void
    {
        $account = $this->account();
        $this->setup_pay();
        // Lượt kia ghi xong ngay sau khi lượt này kiểm tra trùng: giả lập bằng cách chen một dòng vào đúng lúc đó
        $done = false;
        DB::beforeExecuting(function (string $sql) use (&$done) {
            if (! $done && str_contains($sql, 'from `payments`') && str_contains($sql, 'exists')) {
                $done = true;
                DB::table('payments')->insert(['provider' => 'sepay', 'provider_ref' => '777', 'amount' => 150000, 'status' => 'applied',
                    'paid_at' => now(), 'created_at' => now()]);
            }
        });
        $this->sepay(['id' => 777, 'content' => "GH$account->id"])->assertOk()->assertJson(['success' => true, 'status' => 'duplicate']);
        $this->assertSame(0, DB::table('renewals')->count());
        $this->assertSame(0, DB::table('server_errors')->count());
    }

    public function test_sai_khoa_webhook(): void
    {
        $this->setup_pay();
        $this->assertApiError($this->sepay([], 'sai'), 401, 'WEBHOOK_KEY_INVALID');
        $this->assertSame(0, DB::table('payments')->count());
    }

    public function test_gia_han_tay_ghi_tien_va_doanh_thu(): void
    {
        $this->travelTo('2026-12-22 10:00:00');
        $account = $this->account(with: ['expires_at' => '2026-12-31 23:59:59']);
        $this->setup_pay();
        $admin = $this->adminHeaders();
        $this->withHeaders($admin)->postJson("/v1/admin/accounts/$account->id/renew", ['months' => 1])->assertOk()
            ->assertJsonPath('expires_at', '2027-01-31T23:59:59+07:00');
        $this->postJson("/v1/admin/accounts/$account->id/renew", ['months' => 6, 'amount' => 700000, 'note' => 'Khách quen'])->assertOk();
        $this->postJson("/v1/admin/accounts/$account->id/renew", ['months' => 2])->assertOk();      // không có giá: 0 đồng

        $detail = $this->getJson("/v1/admin/accounts/$account->id")->assertOk();
        $this->assertSame([[2, 0], [6, 700000], [1, 150000]], array_map(fn ($r) => [$r['months'], $r['amount']], $detail->json('renewals')));
        $this->assertSame('Khách quen', $detail->json('renewals.1.note'));
        $this->assertSame("GH$account->id", $detail->json('pay.code'));

        $this->sepay(['content' => "GH$account->id", 'transferAmount' => 150000])->assertJson(['status' => 'applied']);
        $revenue = $this->withHeaders($admin)->getJson('/v1/admin/revenue')->assertOk();
        $this->assertCount(12, $revenue->json('months'));
        $this->assertEquals(['month' => '2026-12', 'amount' => 1000000, 'bank' => 150000, 'admin' => 850000, 'count' => 4, 'accounts' => 1],
            array_intersect_key($revenue->json('months.0'), array_flip(['month', 'amount', 'bank', 'admin', 'count', 'accounts'])));
        $this->assertSame('bank', $revenue->json('recent.0.source'));
    }

    public function test_xoa_khach_van_giu_doanh_thu(): void
    {
        $account = $this->account();
        $this->withHeaders($this->adminHeaders())->postJson("/v1/admin/accounts/$account->id/renew", ['months' => 1, 'amount' => 99000])->assertOk();
        $this->deleteJson("/v1/admin/accounts/$account->id")->assertNoContent();
        $this->assertDatabaseHas('renewals', ['username' => 'thuong', 'amount' => 99000, 'account_id' => null]);
    }
}
