<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\Totp;
use App\Services\Vault;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use ZipArchive;

/** Tải bản sao lưu ở trang quản trị. */
class BackupTest extends TestCase
{
    private function download(array $with = [], ?array $as = null): TestResponse
    {
        return $this->postJson('/v1/admin/backup', array_merge(['password' => 'demo1234', 'backup_password' => 'mat khau cua file '], $with), $as ?? $this->adminHeaders());
    }

    public function test_file_khoa_bang_mat_khau_va_du_du_lieu(): void
    {
        $this->product(contents: 1);
        DB::table('product_contents')->update(['description' => $text = "Dòng 1\nO'Brien \\ \"x\"; -- 🍵 DROP"]);
        $res = $this->download()->assertOk();
        copy($res->baseResponse->getFile()->getPathname(), $file = tempnam(sys_get_temp_dir(), 'bk'));
        ob_start();
        $res->baseResponse->sendContent();
        ob_end_clean();
        $this->assertSame([], glob(storage_path('app/sao-luu-*')), 'Không để sót file trên hosting');

        $zip = new ZipArchive;
        $zip->open($file);
        $this->assertFalse($zip->getFromName('database.sql'), 'Thiếu mật khẩu thì không đọc được');
        $zip->setPassword('mat khau cua file ');       // giữ nguyên dấu cách đã gõ
        $sql = $zip->getFromName('database.sql');
        $this->assertSame(file_get_contents(Vault::path()), $zip->getFromName('khoa-ma-hoa.php'));
        $this->assertStringContainsString('phpMyAdmin', $zip->getFromName('HUONG-DAN.txt'));
        $this->assertStringContainsString(DB::connection()->getPdo()->quote($text), $sql);
        $this->assertStringContainsString('INSERT INTO `accounts`', $sql);
        $this->assertStringContainsString('CREATE TABLE `tokens`', $sql);
        $this->assertStringNotContainsString('INSERT INTO `tokens`', $sql);
        $this->assertNotSame('', Setting::all()['backup_at']);
        unlink($file);
    }

    public function test_phai_go_lai_mat_khau_va_chi_chu_tai_duoc(): void
    {
        $admin = $this->adminHeaders();
        $this->assertApiError($this->download(['backup_password' => 'ngan'], $admin), 422, 'INVALID_INPUT');
        for ($i = 0; $i < 5; $i++) {
            $this->assertApiError($this->download(['password' => 'sai'], $admin), 401, 'INVALID_CREDENTIALS');
        }
        $this->assertApiError($this->download([], $admin), 429, 'RATE_LIMITED');
        $this->assertSame('', Setting::all()['backup_at']);
        $this->travel(16)->minutes();

        $secret = Totp::secret();
        DB::table('accounts')->where('username', 'chu')->update(['totp_secret' => Vault::seal($secret)]);
        $this->assertApiError($this->download([], $admin), 401, 'OTP_REQUIRED');
        $this->download(['otp' => Totp::code($secret, intdiv(now()->getTimestamp(), 30))], $admin)->assertOk()->baseResponse->getFile();
        array_map(unlink(...), glob(storage_path('app/sao-luu-*')));
    }
}
