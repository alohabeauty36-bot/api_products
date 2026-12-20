<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Cài đặt app khách từ trang quản trị. */
class AppSettingTest extends TestCase
{
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->adminHeaders();
        $this->withHeaders($this->admin);
    }

    private function save(string $scope, array $items): TestResponse
    {
        return $this->withHeaders($this->admin)->putJson('/v1/admin/app-settings', ['scope' => $scope, 'items' => $items]);
    }

    private function config(string $token): array
    {
        return $this->withToken($token)->getJson('/v1/me')->assertOk()->json('config');
    }

    public function test_ba_tang_de_len_nhau(): void
    {
        $vip = $this->account('vip', 'vip');
        $this->account();
        [$vipToken, $token] = [$this->login('vip')->json('token'), $this->login()->json('token')];
        $empty = $this->config($token);
        $this->assertSame([], $empty['settings']);
        $this->assertStringContainsString('"settings":{}', $this->withToken($token)->getJson('/v1/me')->getContent());

        $this->save('all', ['post_brand' => ['mode' => 'locked', 'value' => ' Trà Mộc Tâm '], 'post_pace_per_day' => ['mode' => 'locked', 'value' => 10],
            'post_pace_window' => ['mode' => 'preset', 'value' => ['07:00', '21:30']]])->assertOk();
        $this->save('plan:vip', ['post_pace_per_day' => ['mode' => 'preset', 'value' => 30]])->assertOk()
            ->assertJsonPath('groups.1.items.1.inherited.value', 10);
        $this->save("account:$vip->id", ['post_brand' => ['mode' => 'free']])->assertOk()
            ->assertJsonPath('custom_accounts', [['id' => $vip->id, 'username' => 'vip', 'count' => 1]])
            ->assertJsonPath('groups.1.items.1.inherited.scope', 'plan:vip');

        $this->assertSame(['post_brand' => ['value' => 'Trà Mộc Tâm', 'locked' => true], 'post_pace_per_day' => ['value' => 10, 'locked' => true],
            'post_pace_window' => ['value' => ['07:00', '21:30'], 'locked' => false]], $this->config($token)['settings']);
        $this->assertSame(['post_pace_per_day' => ['value' => 30, 'locked' => false], 'post_pace_window' => ['value' => ['07:00', '21:30'], 'locked' => false]],
            $this->config($vipToken)['settings']);
        $this->assertNotSame($empty['version'], $this->config($token)['version']);

        $this->save('all', [])->assertOk();         // bỏ hết ở tầng chung
        $this->assertSame($empty['version'], $this->config($token)['version']);

        $vip->delete();
        $this->assertDatabaseMissing('app_settings', ['scope' => "account:$vip->id"]);
    }

    public function test_gia_tri_sai_thi_bao_ro_va_khong_luu(): void
    {
        foreach ([
            ['post_pace_per_day', -1], ['post_pace_per_day', 2.5], ['post_pace_per_day', 'nhiều'], ['post_tabs_per_profile', null],
            ['post_pace_gap', [8, 3]], ['post_pace_gap', [3]], ['post_pace_gap', 5], ['post_pace_window', ['22:00', '08:00']], ['post_pace_window', ['8h', '22:00']],
            ['browser_channel', 'firefox'], ['post_auto_save', 'có'], ['post_brand', str_repeat('a', 81)], ['post_brand', ['a']], ['tg_daily_time', '25:00'],
            ['post_var_price_pct', 21],
        ] as [$name, $value]) {
            $res = $this->save('all', [$name => ['mode' => 'locked', 'value' => $value]]);
            $this->assertApiError($res, 422, 'INVALID_INPUT');
            $this->assertStringStartsWith(AppSetting::schema()[$name]['label'], $res->json('error.message'));
        }
        $this->assertApiError($this->save('all', ['tg_token' => ['mode' => 'locked', 'value' => 'x']]), 422, 'INVALID_INPUT');
        $this->assertApiError($this->save('all', ['post_brand' => ['mode' => 'khac', 'value' => 'x']]), 422, 'INVALID_INPUT');
        $this->assertApiError($this->save('plan:khac', []), 404, 'NOT_FOUND');
        $this->assertApiError($this->save('account:999', []), 404, 'NOT_FOUND');
        $this->assertDatabaseCount('app_settings', 0);
        $this->save('all', ['post_brand' => ['mode' => 'locked', 'value' => ''], 'post_default_price' => ['mode' => 'preset', 'value' => null],
            'post_var_price_pct' => ['mode' => 'preset', 'value' => 1.5]])->assertOk();
    }

    public function test_gia_tri_mac_dinh_trong_danh_sach_deu_hop_le(): void
    {
        foreach (AppSetting::schema() as $name => $spec) {
            $this->assertEquals($spec['default'], AppSetting::clean($spec, $spec['default']), $name);
        }
    }

    public function test_form_shopee_va_lien_he(): void
    {
        $this->account();
        $token = $this->login()->json('token');
        $this->assertApiError($this->putJson('/v1/admin/settings', ['app_form' => '{"a": 1,}']), 422, 'INVALID_INPUT');
        $this->assertApiError($this->putJson('/v1/admin/settings', ['app_form' => '["a"]']), 422, 'INVALID_INPUT');
        $this->withHeaders($this->admin)->putJson('/v1/admin/settings', ['app_form' => '{"next_buttons": ["Tiếp tục"], "fields": {}}', 'contact' => 'Zalo 0900'])->assertOk();
        $config = $this->config($token);
        $this->assertSame(['Tiếp tục'], $config['form']['next_buttons']);
        $this->assertSame('Zalo 0900', $config['contact']);
        // Lưu phần bản mới không được làm mất cấu hình form
        $this->withHeaders($this->admin)->putJson('/v1/admin/settings', ['contact' => 'Zalo 0911'])->assertJsonPath('app_form', '{"next_buttons": ["Tiếp tục"], "fields": {}}');
    }

    public function test_sua_goi(): void
    {
        $plan = ['name' => 'Cơ bản', 'max_shops' => 5, 'max_devices' => 2, 'max_images' => 20, 'max_videos' => 3, 'multi_content' => true];
        $vip = ['name' => 'VIP', 'max_shops' => null, 'max_devices' => 3, 'max_images' => null, 'max_videos' => null, 'multi_content' => true];
        $old = $this->account();
        $this->product();
        $res = $this->putJson('/v1/admin/plans', ['offline_hours' => 48, 'plans' => ['standard' => ['max_images' => 8] + $plan, 'vip' => $vip]]);
        $this->assertApiError($res, 422, 'INVALID_INPUT');
        $this->assertSame('Số ảnh của gói Thường phải từ 9 trở lên.', $res->json('error.message'));
        $this->putJson('/v1/admin/plans', ['offline_hours' => 48, 'plans' => ['standard' => $plan, 'vip' => $vip]])->assertOk()
            ->assertJsonPath('plans.standard.name', 'Cơ bản')->assertJsonPath('plans.admin.max_images', null)->assertJsonPath('offline_hours', 48);

        $this->postJson('/v1/admin/accounts', ['username' => 'moi', 'password' => 'matkhau1', 'plan' => 'standard'])
            ->assertJson(['limits' => ['max_shops' => 5], 'max_devices' => 2]);
        $login = $this->login()->assertJson(['account' => ['plan_name' => 'Cơ bản', 'offline_hours' => 48,
            'limits' => ['max_shops' => 3, 'max_images' => 20, 'max_videos' => 3, 'multi_content' => true]]]);
        $this->assertSame(3, $old->refresh()->max_shops);       // tài khoản cũ giữ số shop của mình
        $this->withToken($login->json('token'))->getJson('/v1/products')->assertJsonPath('items.0.media_counts', ['covers' => 1, 'images' => 19, 'videos' => 3])
            ->assertJsonCount(4, 'items.0.contents');
    }

    public function test_danh_sach_may(): void
    {
        $this->account();
        $this->account('vip', 'vip');
        $this->account('khoa');
        $token = $this->login(device: 'aaaa1111', version: '0.19.0')->json('token');
        $this->login('vip', 'bbbb2222', version: '0.18.0');
        $this->login('khoa', 'cccc3333', version: '0.19.0');
        \App\Models\Account::query()->where('username', 'khoa')->update(['locked' => true]);
        $states = fn () => collect($this->withHeaders($this->admin)->getJson('/v1/admin/devices')->assertOk()->json('items'))->pluck('state', 'code')->all();
        $this->assertEquals(['AAAA-1111' => 'synced', 'BBBB-2222' => 'unsupported', 'CCCC-3333' => 'blocked'], $states());

        $this->save('plan:standard', ['post_auto_save' => ['mode' => 'locked', 'value' => true]])->assertOk();
        $this->assertSame('waiting', $states()['AAAA-1111']);
        $this->getJson('/v1/admin/devices?status=waiting')->assertJsonPath('total', 1)->assertJsonPath('counts.total', 3)->assertJsonPath('counts.unsupported', 1);
        $this->getJson('/v1/admin/devices?q=VIP')->assertJsonPath('total', 1)->assertJsonPath('items.0.account.username', 'vip');
        $this->config($token);
        $this->assertSame('synced', $states()['AAAA-1111']);
    }

    public function test_phien_ban_app_cap_nhat_ngay_khi_len_ban(): void
    {
        $account = $this->account();
        $token = $this->login()->json('token');
        $this->withHeader('X-App-Version', '0.19.0')->withToken($token)->getJson('/v1/me')->assertOk();
        $this->assertSame('0.19.0', $account->devices()->first()->app_version);
    }
}
