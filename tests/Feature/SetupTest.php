<?php

namespace Tests\Feature;

use App\Models\Account;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SetupTest extends TestCase
{
    private const KEY = 'ma-cai-dat-du-dai-123';

    public function test_tat_khi_khong_co_khoa(): void
    {
        $this->get('/cai-dat')->assertNotFound();
        $this->post('/cai-dat', ['key' => '', 'username' => 'chu', 'password' => 'matkhau-dai'])->assertNotFound();
    }

    public function test_tao_va_dat_lai_mat_khau_quan_tri(): void
    {
        config(['shoppe.setup_key' => self::KEY]);
        $this->get('/cai-dat')->assertOk();
        $form = ['key' => self::KEY, 'username' => 'Chu', 'password' => 'matkhau-dai'];
        $this->post('/cai-dat', ['key' => 'sai'] + $form)->assertForbidden();
        $this->post('/cai-dat', ['password' => 'ngan'] + $form)->assertStatus(422);
        $this->assertSame(0, Account::query()->count());

        $this->post('/cai-dat', $form)->assertOk()->assertDontSee(self::KEY)->assertDontSee('matkhau-dai');
        $this->post('/cai-dat', ['password' => 'matkhau-moi'] + $form)->assertOk();
        $admin = Account::query()->sole();
        $this->assertTrue($admin->isAdmin() && Hash::check('matkhau-moi', $admin->password_hash));

        $this->account('khach');
        $this->post('/cai-dat', ['username' => 'khach'] + $form)->assertStatus(422);
    }

    public function test_khoa_ngan_thi_tu_choi(): void
    {
        config(['shoppe.setup_key' => '123']);
        $this->post('/cai-dat', ['key' => '123', 'username' => 'chu', 'password' => 'matkhau-dai'])->assertStatus(422);
    }

    public function test_trang_quan_tri_mo_duoc(): void
    {
        $this->get('/quan-tri')->assertOk()->assertHeader('Content-Security-Policy');
    }

    public function test_lenh_tao_quan_tri(): void
    {
        $ask = 'Mật khẩu, từ 10 ký tự (gõ sẽ không hiện chữ)';
        $this->artisan('quan-tri:tao')->expectsQuestion('Tên đăng nhập', ' Chu@Shop.vn ')
            ->expectsQuestion($ask, 'matkhau-dai')->expectsQuestion('Gõ lại mật khẩu', 'matkhau-dai')->assertSuccessful();
        $admin = Account::query()->sole();
        $this->assertTrue($admin->isAdmin() && $admin->username === 'chu@shop.vn' && $admin->max_shops === null);
        $this->postJson('/v1/admin/login', ['username' => 'chu@shop.vn', 'password' => 'matkhau-dai'])->assertOk();

        $this->artisan('quan-tri:tao', ['username' => 'chu@shop.vn'])->expectsQuestion($ask, 'matkhau-moi')
            ->expectsQuestion('Gõ lại mật khẩu', 'matkhau-moi')->assertSuccessful();
        $this->assertTrue(Hash::check('matkhau-moi', $admin->fresh()->password_hash));
        $this->assertSame(0, $admin->tokens()->count());

        $this->artisan('quan-tri:tao', ['username' => 'b'])->expectsQuestion($ask, 'ngan')->assertFailed();
        $this->artisan('quan-tri:tao', ['username' => 'có dấu'])->assertFailed();
        $this->account('khach');
        $this->artisan('quan-tri:tao', ['username' => 'khach'])->assertFailed();
        $this->assertSame(2, Account::query()->count());
    }
}
