<?php

namespace Tests\Feature;

use App\Models\Product;
use Tests\TestCase;

/** Phiên bản kho trong /me: đổi khi kho đổi, để app báo "Kho có sản phẩm mới". */
class LibraryVersionTest extends TestCase
{
    public function test_phien_ban_kho_doi_khi_kho_doi(): void
    {
        $this->account();
        $this->product();
        $token = $this->login()->assertOk()->assertJsonPath('library.count', 1)->json('token');
        $me = fn () => $this->withToken($token)->getJson('/v1/me')->assertOk()->json('library');
        $v1 = $me();
        $this->assertSame(['version' => $v1['version'], 'count' => 1], $v1);
        $this->assertSame($v1, $me(), 'Kho không đổi thì phiên bản giữ nguyên');

        $this->product('tra-gung');
        $v2 = $me();
        $this->assertSame(2, $v2['count']);
        $this->assertNotSame($v1['version'], $v2['version']);

        $tea = Product::query()->find('tra-gung');
        $tea->media()->create(['kind' => 'image', 'source' => 'manual', 'media_key' => 'moi', 'name' => 'moi', 'url' => 'https://anh.vn/moi', 'position' => 99]);
        $v3 = $me();
        $this->assertNotSame($v2['version'], $v3['version'], 'Thêm ảnh cũng là kho đổi');

        $tea->update(['active' => false]);
        $this->assertSame(1, $me()['count'], 'Sản phẩm ẩn không tính');
    }
}
