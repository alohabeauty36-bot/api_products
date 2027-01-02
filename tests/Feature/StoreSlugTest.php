<?php

namespace Tests\Feature;

use App\Services\StoreSlug;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Đường dẫn một cấp trên website, đổi được ở trang quản trị. */
class StoreSlugTest extends TestCase
{
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->adminHeaders();
        $this->putJson('/v1/admin/store/settings', ['enabled' => true, 'sandbox' => false, 'name' => 'Trà Mộc Tâm', 'phone' => '0900000001', 'shipping_fee' => 20000, 'bank_bin' => '970436', 'account_no' => '99887766',
            'account_name' => 'A', 'app_id' => '123456789', 'app_secret' => 's', 'private_key' => 'k'], $this->admin)->assertOk();
        foreach (['tra-dinh-lang', 'tra-sen'] as $id) {
            $this->product($id);
            $this->retail($id)->assertOk()->assertJsonPath('retail.slug', $id);
        }
    }

    private function retail(string $id, array $with = [])
    {
        return $this->putJson("/v1/admin/products/$id/retail", $with + ['price' => 65000, 'stock' => 5], $this->admin);
    }

    private function moved(): array
    {
        return array_column($this->getJson('/v1/store/web/moved')->assertOk()->json('items'), 'to', 'from');
    }

    public function test_go_kieu_nao_cung_thanh_chu_khong_dau(): void
    {
        $this->assertSame('tra-dinh-lang', StoreSlug::clean(' Trà  Đinh Lăng.html '));
        $this->assertSame('a-b', StoreSlug::clean('/A.B/'));
        $this->assertSame('', StoreSlug::clean('!!!'));
    }

    public function test_doi_duong_dan_san_pham_thi_dia_chi_cu_chuyen_sang_moi(): void
    {
        $this->assertSame([], $this->moved());
        $this->retail('tra-sen', ['slug' => 'Trà sen Tây Hồ'])->assertOk()->assertJsonPath('retail.slug', 'tra-sen-tay-ho');
        $this->getJson('/v1/store/products/tra-sen')->assertJsonPath('slug', 'tra-sen-tay-ho');
        $this->assertSame(['tra-sen' => 'tra-sen-tay-ho'], $this->moved());

        // Đổi lần nữa: hai địa chỉ cũ cùng tới địa chỉ mới. Không gửi thì giữ nguyên
        $this->retail('tra-sen', ['slug' => 'tra-uop-sen'])->assertOk();
        $this->retail('tra-sen', ['price' => 70000])->assertJsonPath('retail.slug', 'tra-uop-sen');
        $this->assertEquals(['tra-sen' => 'tra-uop-sen', 'tra-sen-tay-ho' => 'tra-uop-sen'], $this->moved());

        // Bỏ trống là về mặc định, không còn tự chuyển sang chính nó
        $this->retail('tra-sen', ['slug' => null])->assertJsonPath('retail.slug', 'tra-sen');
        $this->assertEquals(['tra-sen-tay-ho' => 'tra-sen', 'tra-uop-sen' => 'tra-sen'], $this->moved());
    }

    public function test_trung_trang_co_san_hoac_mon_khac_thi_bao_va_khong_luu_gia(): void
    {
        foreach (['gio-hang' => 'trang có sẵn', 'co-cay' => 'trang có sẵn', 'chinh-sach-moi' => 'trang có sẵn', 'tra-trang-2' => 'trang có sẵn', 'tra-dinh-lang' => 'một sản phẩm khác', '!!!' => 'chữ hoặc số'] as $slug => $why) {
            $res = $this->retail('tra-sen', ['slug' => $slug, 'price' => 99000, 'stock' => 9]);
            $this->assertApiError($res, 422, 'INVALID_INPUT');
            $this->assertStringContainsString($why, $res->json('error.message'));
        }
        $this->assertSame(65000, (int) DB::table('store_products')->where('product_id', 'tra-sen')->value('price'));

        // Mã của món khác vẫn là địa chỉ của món đó, kể cả khi món đó đã đổi đường dẫn
        $this->retail('tra-dinh-lang', ['slug' => 'dinh-lang'])->assertOk();
        $this->assertApiError($this->retail('tra-sen', ['slug' => 'tra-dinh-lang']), 422, 'INVALID_INPUT');
    }

    public function test_danh_muc_va_bai_viet_tu_dat_theo_ten_va_khong_trung(): void
    {
        $save = fn (array $with, string $id = '') => $this->json($id ? 'PUT' : 'POST', '/v1/admin/store/categories'.($id ? "/$id" : ''), $with + ['position' => 9], $this->admin)->assertOk()->json('items');
        $find = fn (array $items, string $name) => collect($items)->firstWhere('name', $name);
        $new = $find($save(['name' => 'Trà sen']), 'Trà sen');       // trùng địa chỉ sản phẩm nên thêm số
        $this->assertSame('tra-sen-2', $new['slug']);
        $this->assertSame('tra-sen-2', $find($save(['name' => 'Trà ướp'], $new['id']), 'Trà ướp')['slug'], 'Đổi tên không đổi địa chỉ');
        $this->assertSame('tra-uop', $find($save(['name' => 'Trà ướp', 'slug' => ''], $new['id']), 'Trà ướp')['slug']);
        $this->assertSame(['tra-sen-2' => 'tra-uop'], $this->moved());

        $article = fn (array $with) => $this->postJson('/v1/admin/store/articles', $with + ['topic' => 'herb', 'body' => 'Nội dung', 'active' => true], $this->admin);
        $id = $article(['title' => 'Trà ướp'])->assertOk()->assertJsonPath('slug', 'tra-uop-2')->json('id');
        $this->assertApiError($article(['title' => 'Bài khác', 'slug' => 'tra-uop']), 422, 'INVALID_INPUT');
        $this->assertSame(1, DB::table('store_articles')->count(), 'Sai đường dẫn thì bài không được lưu dở');
        $this->getJson("/v1/store/articles/$id")->assertJsonPath('slug', 'tra-uop-2');

        // Xóa thì trả lại đường dẫn
        $this->deleteJson("/v1/admin/store/articles/$id", [], $this->admin)->assertOk();
        $article(['title' => 'Trà ướp'])->assertJsonPath('slug', 'tra-uop-2');
    }
}
