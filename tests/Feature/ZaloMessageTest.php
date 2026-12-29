<?php

namespace Tests\Feature;

use App\Models\StoreOrder;
use App\Services\Vault;
use App\Services\ZaloMessage;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Nhắn Zalo cho người mua lẻ. Zalo giả lập: refresh token chỉ dùng được một lần như thật. */
class ZaloMessageTest extends TestCase
{
    private array $admin;

    private string $refresh = 'r0';

    private string $access = '';

    private int $n = 0;

    private array $template = ['status' => 'ENABLE', 'templateName' => 'Xác nhận đơn', 'price_sdt' => '200', 'listParams' => [['name' => 'order_code', 'require' => true, 'maxLength' => 30],
        ['name' => 'customer_name', 'require' => true, 'maxLength' => 5], ['name' => 'tracking_code', 'require' => true, 'maxLength' => 30]]];

    private array $reply = ['error' => 0, 'message' => 'Success'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->adminHeaders();
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'oauth.zaloapp.com')) {
                if ($r['refresh_token'] !== $this->refresh || ! $r->hasHeader('secret_key', 's') || $r['app_id'] !== '555666777') {
                    return Http::response(['error' => -14014, 'error_name' => 'Invalid refresh token.']);
                }
                $this->n++;

                return Http::response(['access_token' => $this->access = "a$this->n", 'refresh_token' => $this->refresh = "r$this->n", 'expires_in' => '90000']);
            }
            if (! str_contains($r->url(), 'business.openapi.zalo.me')) {
                return Http::response(['id' => '111', 'err' => 0]);
            }
            if (! $r->hasHeader('access_token', $this->access)) {
                return Http::response(['error' => -124, 'message' => 'Access token invalid']);
            }

            return Http::response(str_contains($r->url(), '/template/info/v2') ? ['error' => 0, 'data' => $this->template] : $this->reply);
        });
    }

    private function shop(array $with = []): TestResponse
    {
        return $this->putJson('/v1/admin/store/settings', array_merge(['enabled' => true, 'sandbox' => false, 'name' => 'Trà Mộc Tâm', 'phone' => '0900000001', 'shipping_fee' => 0,
            'bank_bin' => '970436', 'account_no' => '99887766', 'account_name' => 'A', 'app_id' => '123456789', 'app_secret' => 's', 'private_key' => 'k',
            'zalo_on' => true, 'zalo_app_id' => '555666777', 'zalo_refresh_token' => 'r0', 'zalo_confirmed_id' => '101', 'zalo_shipping_id' => ''], $with), $this->admin);
    }

    private function order(): StoreOrder
    {
        return StoreOrder::query()->create(['buyer' => '111', 'ref' => 'don-so-'.++$this->n.random_int(1, 99999), 'method' => 'cod', 'items' => [], 'shipping_fee' => 0, 'total' => 320000, 'points' => 0,
            'name' => 'Trần Thị Lan', 'phone' => '0912345678', 'address' => '1 Phố Huế', 'note' => '']);
    }

    private function change(StoreOrder $order, array $data): TestResponse
    {
        return $this->patchJson("/v1/admin/store/orders/$order->id", $data, $this->admin)->assertOk();
    }

    private function sent(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/message/template'))->map(fn ($p) => $p[0]->data())->values()->all();
    }

    private function lastEvent(StoreOrder $order): string
    {
        return $this->getJson("/v1/admin/store/orders/$order->id", $this->admin)->json('events.0.text');
    }

    public function test_gui_tin_mot_lan_khi_xac_nhan(): void
    {
        $this->shop()->assertOk()->assertJsonPath('has_zalo_refresh_token', true)->assertJsonMissing(['r0']);
        $order = $this->order();
        $this->change($order, ['status' => 'confirmed']);
        $this->assertSame([['phone' => '84912345678', 'template_id' => '101', 'template_data' => ['order_code' => $order->code, 'customer_name' => 'Trần ', 'tracking_code' => 'Đang cập nhật'], 'tracking_id' => "$order->code-confirmed"]], $this->sent());
        $this->assertSame('Đã gửi khách tin báo đơn đã xác nhận', $this->lastEvent($order));
        $this->change($order, ['staff_note' => 'x']);
        $this->change($order, ['status' => 'confirmed']);
        $this->change($order, ['status' => 'shipping']);       // chưa điền mẫu cho bước này
        $this->assertCount(1, $this->sent());

        // Xác nhận hàng loạt cũng nhắn, access token còn hạn thì không đổi lại
        $this->postJson('/v1/admin/store/orders/confirm', ['ids' => [$this->order()->id, $this->order()->id]], $this->admin)->assertJsonPath('confirmed', 2);
        $this->assertCount(3, $this->sent());
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), 'oauth.zaloapp.com')));
        $this->assertStringNotContainsString('r1', DB::table('settings')->where('name', 'zalo_oa')->value('value'));
        $this->assertStringNotContainsString('zalo_oa', $this->getJson('/v1/admin/settings', $this->admin)->getContent());
    }

    public function test_token_het_han_thi_tu_doi_va_noi_lai_duoc(): void
    {
        $this->shop()->assertOk();
        $this->change($this->order(), ['status' => 'confirmed']);
        $this->travel(26)->hours();
        $this->admin = $this->adminHeaders();
        $this->change($order = $this->order(), ['status' => 'confirmed']);
        $this->assertSame('Đã gửi khách tin báo đơn đã xác nhận', $this->lastEvent($order));

        // Zalo thu hồi access token sớm: đổi một lần rồi gửi lại
        $this->travel(5)->minutes();
        $this->access = 'khac';
        $this->change($order = $this->order(), ['status' => 'confirmed']);
        $this->assertSame('Đã gửi khách tin báo đơn đã xác nhận', $this->lastEvent($order));

        // Refresh token hỏng: đơn vẫn đổi trạng thái, lịch sử nói cách sửa, dán lại là chạy
        $this->refresh = 'moi';
        $this->access = '';
        $this->travel(26)->hours();
        $this->admin = $this->adminHeaders();
        $this->change($order = $this->order(), ['status' => 'confirmed'])->assertJsonPath('status', 'confirmed');
        $this->assertStringContainsString('refresh token mới', $this->lastEvent($order));
        $this->shop(['zalo_refresh_token' => 'moi'])->assertOk();
        $this->change($order = $this->order(), ['status' => 'confirmed']);
        $this->assertSame('Đã gửi khách tin báo đơn đã xác nhận', $this->lastEvent($order));
    }

    public function test_it_don_van_giu_noi_voi_zalo(): void
    {
        $this->shop()->assertOk();
        ZaloMessage::keepAlive();
        $this->assertSame('r1', $this->refresh);
        $this->travel(2)->days();
        ZaloMessage::keepAlive();
        $this->assertSame('r1', $this->refresh);
        $this->travel(30)->days();
        ZaloMessage::keepAlive();
        $this->assertNotSame('r1', $this->refresh);
        $this->assertSame($this->refresh, json_decode(Vault::open(DB::table('settings')->where('name', 'zalo_oa')->value('value')), true)['refresh']);
    }

    public function test_zalo_tu_choi_va_mau_tin_sai(): void
    {
        $this->shop()->assertOk();
        $check = fn () => $this->postJson('/v1/admin/store/zalo-messages', [], $this->admin);
        $check()->assertOk()->assertJsonCount(1, 'items')->assertJson(['items' => [['event' => 'confirmed', 'name' => 'Xác nhận đơn', 'price' => '200', 'problem' => '']]]);
        $this->reply = ['error' => -118, 'message' => 'Zalo account not existed'];
        $this->change($order = $this->order(), ['status' => 'confirmed']);
        $this->assertSame('Chưa gửi được khách tin báo đơn đã xác nhận. Zalo báo: Zalo account not existed (mã -118).', $this->lastEvent($order));
        $this->template['listParams'][] = ['name' => 'ma_la', 'require' => true];
        $this->assertStringContainsString('ma_la', $check()->json('items.0.problem'));
        $this->template['status'] = 'PENDING_REVIEW';
        $this->assertStringContainsString('chờ Zalo duyệt', $check()->json('items.0.problem'));
        $before = count($this->sent());
        \Illuminate\Support\Facades\Cache::flush();
        $this->change($order = $this->order(), ['status' => 'confirmed']);
        $this->assertStringContainsString('chờ Zalo duyệt', $this->lastEvent($order));
        $this->assertCount($before, $this->sent());
    }

    public function test_mac_dinh_tat_va_bat_thi_phai_du(): void
    {
        $this->shop(['zalo_on' => false, 'zalo_app_id' => null, 'zalo_refresh_token' => null, 'zalo_confirmed_id' => null])->assertOk();
        $this->change($this->order(), ['status' => 'confirmed']);
        $this->assertSame([], $this->sent());
        $this->assertApiError($this->shop(['zalo_app_id' => null, 'zalo_refresh_token' => null]), 422, 'INVALID_INPUT');
        $this->assertApiError($this->shop(['zalo_refresh_token' => null]), 422, 'INVALID_INPUT');
        $this->assertApiError($this->shop(['zalo_confirmed_id' => null]), 422, 'INVALID_INPUT');
    }
}
