<?php

namespace Tests\Feature;

use App\Services\StoreSite;
use Tests\TestCase;

/** Trang Website: giao diện website chủ đặt ở trang quản trị. */
class StoreSiteTest extends TestCase
{
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->adminHeaders();
        $this->putJson('/v1/admin/store/settings', ['enabled' => true, 'sandbox' => false, 'name' => 'Trà Mộc Tâm', 'phone' => '0900000001', 'shipping_fee' => 20000, 'bank_bin' => '970436', 'account_no' => '99887766',
            'account_name' => 'A', 'app_id' => '123456789', 'app_secret' => 's', 'private_key' => 'k', 'logo' => 'https://drive.google.com/file/d/logo-cua-hang/view'], $this->admin)->assertOk();
    }

    private function site(): array
    {
        return $this->getJson('/v1/store')->assertOk()->json('web');
    }

    private function save(array $data)
    {
        return $this->putJson('/v1/admin/store/site', $data, $this->admin);
    }

    public function test_chua_dat_gi_thi_lay_ten_va_logo_cua_cua_hang(): void
    {
        $web = $this->site();
        $this->assertSame('Trà Mộc Tâm', $web['name']);
        $this->assertSame('https://drive.google.com/thumbnail?id=logo-cua-hang&sz=w400', $web['logo']);
        $this->assertSame(array_keys(StoreSite::SECTIONS), array_column($web['sections'], 'key'));
        $this->assertNotContains(false, array_column($web['sections'], 'on'));
        $this->assertSame([], $web['hidden']);
    }

    public function test_doi_thuong_hieu_an_hien_va_doi_cho(): void
    {
        $sections = array_map(fn ($key) => ['key' => $key, 'on' => $key !== 'news', 'title' => $key === 'best' ? 'Khách hay mua' : null], array_reverse(array_keys(StoreSite::SECTIONS)));
        $this->save(['name' => 'Mộc', 'logo' => 'https://drive.google.com/file/d/logo-website/view', 'color' => '#7A1F1F', 'hidden' => ['login', 'zalo'], 'sections' => $sections,
            'benefits' => [['icon' => 'leaf', 'text' => 'Trà sạch']], 'notice_on' => true, 'notice' => 'Nghỉ Tết', 'notice_link' => '/giam-gia', 'email' => null])->assertOk()->assertJsonPath('store_name', 'Trà Mộc Tâm');
        $web = $this->site();
        $this->assertSame(['Mộc', '#7a1f1f', ['login', 'zalo'], ''], [$web['name'], $web['color'], $web['hidden'], $web['email']]);
        $this->assertStringContainsString('logo-website', $web['logo']);
        $this->assertSame(['key' => 'news', 'on' => false, 'title' => ''], $web['sections'][0]);
        $this->assertSame('Khách hay mua', $web['sections'][1]['title']);
        $this->assertSame([['icon' => 'leaf', 'text' => 'Trà sạch']], $web['benefits']);

        $this->save(['tagline' => 'Trà ngon'])->assertOk();      // chỉ gửi một ô thì các ô khác giữ nguyên
        $this->assertSame(['Mộc', 'Trà ngon'], [$this->site()['name'], $this->site()['tagline']]);
        $this->getJson('/v1/store')->assertJsonPath('name', 'Trà Mộc Tâm');     // tên trên Mini App không đổi
    }

    public function test_chan_gia_tri_hong(): void
    {
        $bad = ['color' => '#ffff00', 'accent' => '#000000', 'notice_link' => 'javascript:alert(1)', 'facebook' => 'https://lua-dao.com/facebook.com', 'zalo_url' => 'http://zalo.me/1', 'hidden' => ['gio-hang'],
            'sections' => [['key' => 'hero', 'on' => true]], 'benefits' => [['icon' => 'x', 'text' => 'a']], 'logo' => 'khong-phai-link', 'seller_tax' => '12', 'notice_on' => true];
        foreach ($bad as $key => $value) {
            $this->save([$key => $value])->assertStatus(422);
        }
        $this->save(['notice_link' => '//lua-dao.com'])->assertStatus(422);
        $this->assertSame('#08803f', $this->site()['color']);
    }

    public function test_luu_rieng_tung_trang_khong_dung_phan_khac(): void
    {
        $before = $this->getJson('/v1/admin/store/settings', $this->admin)->json();
        $this->putJson('/v1/admin/store/settings', ['web_url' => 'https://tramoctam.vn', 'google_client_id' => null], $this->admin)->assertOk();
        $this->putJson('/v1/admin/store/settings', ['app_id' => '987654321', 'app_secret' => null, 'sandbox' => true], $this->admin)->assertOk();
        $after = $this->getJson('/v1/admin/store/settings', $this->admin)->json();
        $this->assertSame(['web_url' => 'https://tramoctam.vn', 'app_id' => '987654321', 'sandbox' => true] + $before, array_merge(['web_url' => '', 'app_id' => '', 'sandbox' => ''], $after));
        $this->getJson('/v1/admin/store/site', $this->admin)->assertJsonPath('web_url', 'https://tramoctam.vn');

        $bad = $this->putJson('/v1/admin/store/settings', ['app_id' => null], $this->admin)->assertStatus(422);
        $this->assertStringContainsString('Cửa hàng đang mở', $bad->json('error.message'));
    }

    public function test_mau_goc_du_tuong_phan(): void
    {
        $this->assertGreaterThan(StoreSite::MIN_CONTRAST, StoreSite::contrast(StoreSite::DEFAULTS['color'], StoreSite::WHITE));
        $this->assertGreaterThan(StoreSite::MIN_CONTRAST, StoreSite::contrast(StoreSite::DEFAULTS['accent'], StoreSite::INK));
    }

    public function test_khong_lo_cai_dat_rieng(): void
    {
        $this->assertSame([], array_diff(array_keys($this->site()), array_keys(StoreSite::DEFAULTS)));
        $this->getJson('/v1/admin/settings', $this->admin)->assertOk()->assertJsonMissingPath('site_json');
        $this->putJson('/v1/admin/store/site', ['name' => 'X'])->assertUnauthorized();
    }
}
