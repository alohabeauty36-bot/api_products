<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Mô tả riêng và câu hỏi thường gặp của sản phẩm trên website. */
class StoreProductWebTest extends TestCase
{
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->adminHeaders();
        $this->putJson('/v1/admin/store/settings', ['enabled' => true, 'sandbox' => false, 'name' => 'Trà Mộc Tâm', 'phone' => '0900000001', 'shipping_fee' => 20000, 'bank_bin' => '970436', 'account_no' => '99887766',
            'account_name' => 'A', 'app_id' => '123456789', 'app_secret' => 's', 'private_key' => 'k'], $this->admin)->assertOk();
        $this->product('tra-sen');
        $this->save([])->assertOk();
    }

    private function save(array $with)
    {
        return $this->putJson('/v1/admin/products/tra-sen/retail', $with + ['price' => 65000, 'stock' => 5], $this->admin);
    }

    private function web(): array
    {
        return $this->getJson('/v1/store/products/tra-sen')->assertOk()->json('web');
    }

    public function test_web_nhan_mo_ta_rieng_va_cau_hoi_mini_app_van_dung_mo_ta_cu(): void
    {
        $this->assertSame(['blocks' => [], 'faqs' => []], $this->web());
        $old = $this->getJson('/v1/store/products/tra-sen')->json('description');
        $faqs = [['q' => 'Pha bao nhiêu nước?', 'a' => '250 ml nước sôi.']];
        $this->save(['web_description' => "Sen hái sáng sớm.\n\n## Cách pha\n- Tráng trà", 'faqs' => $faqs])->assertOk();
        $this->assertSame(['blocks' => [['type' => 'text', 'text' => 'Sen hái sáng sớm.'], ['type' => 'heading', 'text' => 'Cách pha'], ['type' => 'list', 'items' => ['Tráng trà']]], 'faqs' => $faqs], $this->web());
        $this->getJson('/v1/store/products/tra-sen')->assertJsonPath('description', $old);

        // Không gửi thì giữ nguyên, gửi một mục thì mục kia không đổi
        $this->save([])->assertOk();
        $this->save(['web_description' => null])->assertOk();
        $this->assertSame(['blocks' => [], 'faqs' => $faqs], $this->web());
    }

    public function test_thoi_ban_le_roi_ban_lai_van_con_noi_dung(): void
    {
        $this->save(['web_description' => 'Sen Tây Hồ.'])->assertOk();
        $this->save(['price' => null, 'stock' => null])->assertOk()->assertJsonPath('retail', null);
        $this->getJson('/v1/admin/products/tra-sen', $this->admin)->assertJsonPath('web.description', 'Sen Tây Hồ.');
        $this->getJson('/v1/admin/store/products', $this->admin)->assertJsonPath('items.0.web', ['description' => 'Sen Tây Hồ.', 'faqs' => []]);
        $this->deleteJson('/v1/admin/products/tra-sen', [], $this->admin)->assertNoContent();
        $this->assertSame(0, DB::table('store_product_web')->count());
    }

    public function test_noi_dung_sai_thi_bao_dung_o_va_khong_luu_gia(): void
    {
        $this->assertArrayHasKey('web_description', $this->save(['price' => 99000, 'web_description' => '[ảnh] khong-phai-link'])->assertStatus(422)->json('error.fields'));
        $this->save(['price' => 99000, 'faqs' => [['q' => 'Hỏi?', 'a' => '']]])->assertStatus(422);
        $this->save(['price' => 99000, 'faqs' => array_fill(0, 11, ['q' => 'Hỏi?', 'a' => 'Đáp.'])])->assertStatus(422);
        $this->getJson('/v1/store/products/tra-sen')->assertJsonPath('price', 65000);
    }
}
