<?php

namespace Tests\Feature;

use App\Models\StoreArticle;
use App\Models\Token;
use Tests\TestCase;

/** Trang Tin tức trên Zalo Mini App. */
class StoreArticleTest extends TestCase
{
    private const ADMIN = '/v1/admin/store/articles';

    protected function setUp(): void
    {
        parent::setUp();
        $this->putJson('/v1/admin/store/settings', ['enabled' => true, 'sandbox' => false, 'name' => 'Trà Mộc Tâm', 'phone' => '0900000001', 'shipping_fee' => 20000, 'bank_bin' => '970436',
            'account_no' => '99887766', 'account_name' => 'Nguyễn Văn Trà', 'app_id' => '123456789', 'app_secret' => 'bi-mat', 'private_key' => 'khoa'], $this->adminHeaders())->assertOk();
    }

    private function article(array $with = [], ?int $id = null)
    {
        return $this->json($id ? 'PUT' : 'POST', self::ADMIN.($id ? "/$id" : ''), $with + ['topic' => 'herb', 'title' => 'Cây tía tô', 'summary' => null, 'image' => null,
            'body' => 'Lá tía tô có mùi thơm.', 'source' => null, 'active' => true], $this->adminHeaders());
    }

    public function test_nhac_khi_tom_tat_giong_bai_khac(): void
    {
        $this->article(['summary' => 'Đất và nắng.'])->assertOk()->assertJsonPath('same_summary', null);
        $two = $this->article(['title' => 'Cây sen', 'summary' => 'Đất và nắng.'])->assertOk()->assertJsonPath('same_summary', 'Cây tía tô')->json('id');
        $this->article(['title' => 'Cây sen', 'summary' => null], $two)->assertOk()->assertJsonPath('same_summary', null);
    }

    public function test_noi_dung_doi_thanh_tung_khoi(): void
    {
        $body = "Đoạn một\ndòng hai\n\nĐoạn hai\n## Cách dùng\n- Rửa sạch\n- <b>Để ráo</b>\n\n[ảnh] https://drive.google.com/open?id=1LaTiaToTuoi\n-5 độ vẫn sống";
        $id = $this->article(['body' => $body, 'source' => 'Sách cây thuốc', 'image' => 'https://drive.google.com/open?id=1AnhBiaTiaTo'])->assertOk()->json('id');
        $res = $this->getJson("/v1/store/articles/$id")->assertOk()->assertJsonPath('source', 'Sách cây thuốc')->assertJsonPath('topic_name', 'Cỏ cây')
            ->assertJsonPath('image', 'https://drive.google.com/thumbnail?id=1AnhBiaTiaTo&sz=w800');
        $this->assertSame([['type' => 'text', 'text' => "Đoạn một\ndòng hai"], ['type' => 'text', 'text' => 'Đoạn hai'], ['type' => 'heading', 'text' => 'Cách dùng'],
            ['type' => 'list', 'items' => ['Rửa sạch', '<b>Để ráo</b>']], ['type' => 'image', 'image' => 'https://drive.google.com/thumbnail?id=1LaTiaToTuoi&sz=w1200'],
            ['type' => 'text', 'text' => '-5 độ vẫn sống']], $res->json('blocks'));
        $this->postJson(self::ADMIN.'/preview', ['body' => $body], $this->adminHeaders())->assertOk()->assertExactJson(['blocks' => $res->json('blocks')]);
        $this->assertSame(1, StoreArticle::query()->count(), 'Xem thử không lưu');
    }

    public function test_khach_chi_thay_bai_da_dang_moi_nhat_truoc(): void
    {
        $this->getJson('/v1/store/articles')->assertOk()->assertExactJson(['page' => 1, 'total_pages' => 1, 'items' => [], 'topics' => []]);
        $this->travelTo(now()->subDays(3));
        $old = $this->article(['title' => 'Bài cũ', 'topic' => 'health'])->json('id');
        $draft = $this->article(['title' => 'Bản nháp', 'topic' => 'remedy', 'active' => false])->assertOk()->assertJsonPath('published_at', null)->json('id');
        $this->travelBack();
        $new = $this->article(['title' => 'Bài mới'])->json('id');
        $list = $this->getJson('/v1/store/articles')->assertOk()->assertJsonPath('topics', [['id' => 'herb', 'name' => 'Cỏ cây'], ['id' => 'health', 'name' => 'Sức khỏe']]);
        $this->assertSame([$new, $old], array_column($list->json('items'), 'id'));
        $list->assertJsonMissingPath('items.0.blocks')->assertJsonMissingPath('items.0.active');
        $this->getJson('/v1/store/articles?topic=health')->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $old);
        $this->getJson('/v1/store/articles?topic[]=health')->assertOk()->assertJsonCount(2, 'items');
        $this->assertApiError($this->getJson("/v1/store/articles/$draft"), 404, 'NOT_FOUND');

        // Nháp viết từ trước nhưng đăng sau thì đứng đầu. Ẩn rồi đăng lại vẫn giữ ngày đăng đầu tiên
        $this->travel(1)->minutes();
        $this->article(['title' => 'Bản nháp', 'topic' => 'remedy'], $draft)->assertOk();
        $first = StoreArticle::query()->find($old)->published_at;
        $this->article(['title' => 'Bài cũ', 'active' => false], $old)->assertOk();
        $this->assertSame([$draft, $new], array_column($this->getJson('/v1/store/articles')->json('items'), 'id'));
        $this->article(['title' => 'Bài cũ'], $old)->assertOk();
        $this->assertTrue($first->equalTo(StoreArticle::query()->find($old)->published_at));
    }

    public function test_quan_tri_loc_tim_xoa_va_bao_dung_o_sai(): void
    {
        foreach (['title' => ['title' => ''], 'topic' => ['topic' => 'the-thao'], 'body' => ['body' => "Chữ\n[ảnh] http://anh.vn/a.jpg"], 'image' => ['image' => 'https://drive.google.com/drive/folders/1AbCdEfGhIjK']] as $input => $case) {
            $res = $this->article($case);
            $this->assertApiError($res, 422, 'INVALID_INPUT');
            $this->assertSame([$input], array_keys($res->json('error.fields')));
        }
        $id = $this->article(['title' => 'Gừng tươi', 'topic' => 'remedy', 'active' => false])->json('id');
        $this->article();
        $get = fn (string $query) => $this->getJson(self::ADMIN."?$query", $this->adminHeaders())->assertOk();
        $get('')->assertJsonPath('counts', ['herb' => 1, 'remedy' => 1, 'health' => 0, 'total' => 2, 'on' => 1, 'draft' => 1])->assertJsonCount(2, 'items');
        foreach (['status=draft', 'status=remedy', 'q=gừng'] as $query) {
            $get($query)->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $id);
        }
        $this->deleteJson(self::ADMIN."/$id", [], $this->adminHeaders())->assertOk();
        $this->assertApiError($this->article([], $id), 404, 'NOT_FOUND');
    }

    public function test_gan_bai_co_cay_vao_san_pham(): void
    {
        $this->product('tra-sen');
        $retail = fn (array $with) => $this->putJson('/v1/admin/products/tra-sen/retail', $with + ['price' => 65000, 'stock' => 5], $this->adminHeaders());
        $shown = fn () => array_column($this->getJson('/v1/store/products/tra-sen')->assertOk()->json('plants'), 'id');
        $sen = $this->article(['title' => 'Lá sen, chiếc lá gói cốm', 'plant' => 'Lá sen', 'summary' => 'Lá tròn, to.', 'image' => 'https://drive.google.com/open?id=1AnhLaSenMau'])->assertOk()->json('id');
        $lang = $this->article(['title' => 'Đinh lăng'])->json('id');
        $remedy = $this->article(['title' => 'Nước gừng', 'topic' => 'remedy'])->json('id');

        // Bài mục khác và bài không còn thì bỏ qua, thứ tự theo lúc chọn
        $retail(['article_ids' => [$lang, $remedy, 999, $sen]])->assertOk()->assertJsonPath('retail.article_ids', [$lang, $sen]);
        $this->getJson('/v1/store/products/tra-sen')->assertJsonPath('plants', [['id' => $lang, 'slug' => 'dinh-lang', 'name' => 'Đinh lăng', 'summary' => '', 'image' => ''],
            ['id' => $sen, 'slug' => 'la-sen-chiec-la-goi-com', 'name' => 'Lá sen', 'summary' => 'Lá tròn, to.', 'image' => 'https://drive.google.com/thumbnail?id=1AnhLaSenMau&sz=w800']]);
        $this->getJson('/v1/admin/store/products', $this->adminHeaders())->assertJsonPath('items.0.retail.article_ids', [$lang, $sen]);

        // Sửa giá mà không gửi article_ids thì giữ nguyên. Ẩn bài, chuyển mục, xóa bài thì khách không thấy
        $retail(['price' => 70000])->assertOk();
        $this->assertSame([$lang, $sen], $shown());
        $this->article(['title' => 'Đinh lăng', 'active' => false], $lang);
        $this->assertSame([$sen], $shown());
        $this->article(['title' => 'Đinh lăng', 'topic' => 'remedy'], $lang);
        $this->assertSame([$sen], $shown());
        $this->deleteJson(self::ADMIN."/$sen", [], $this->adminHeaders())->assertOk();
        $this->assertSame([], $shown());
        $this->assertApiError($retail(['article_ids' => range(1, StoreArticle::MAX_PLANTS + 1)]), 422, 'INVALID_INPUT');
        $retail(['article_ids' => []])->assertJsonPath('retail.article_ids', []);
        $retail(['price' => null])->assertOk()->assertJsonPath('retail', null);
    }

    public function test_chi_chu_viet_duoc_bai(): void
    {
        $staff = ['Authorization' => 'Bearer '.Token::issue($this->account('nhanvien', 'admin', ['permissions' => ['orders', 'catalog']]), Token::ADMIN)];
        foreach ([['GET', ''], ['POST', ''], ['POST', '/preview'], ['PUT', '/1'], ['DELETE', '/1']] as [$method, $path]) {
            $this->assertApiError($this->json($method, self::ADMIN.$path), 401, 'TOKEN_INVALID');
            $this->assertApiError($this->json($method, self::ADMIN.$path, [], $staff), 403, 'NO_PERMISSION');
        }
        $this->getJson(self::ADMIN.'/plants', $staff)->assertOk()->assertExactJson(['items' => []]);     // để chọn bài cho sản phẩm
    }
}
