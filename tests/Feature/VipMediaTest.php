<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Setting;
use App\Services\Vault;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Kho VIP: thư mục riêng tư đọc bằng tài khoản dịch vụ, khách VIP tải file qua máy chủ. */
class VipMediaTest extends TestCase
{
    private string $json;

    private int $tokens = 0;

    private int $files = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['shoppe.google_api_key' => 'khoa-thu']);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        $public = openssl_pkey_get_details($key)['key'];
        $this->json = json_encode(['type' => 'service_account', 'project_id' => 'app-shoppe', 'client_email' => 'kho@app-shoppe.iam.gserviceaccount.com',
            'private_key' => $pem, 'client_id' => '1']);
        $folder = fn ($id, $name) => ['id' => $id, 'name' => $name, 'mimeType' => 'application/vnd.google-apps.folder'];
        $file = fn ($id, $name, $type = 'image/jpeg') => ['id' => $id, 'name' => $name, 'mimeType' => $type, 'size' => '1000'];
        $open = [       // thư mục thường, đọc bằng khóa API
            'THUONG_tra_01' => [$folder('c', 'anh-dai-dien'), $folder('i', 'anh-san-pham')],
            'c' => [$file('c1', 'bia.jpg')], 'i' => array_map(fn ($n) => $file("i$n", "anh-$n.jpg"), range(1, 8)),
        ];
        $private = [    // kho VIP, chỉ tài khoản dịch vụ đọc được
            'VIP_goc_0001' => [$folder('V1', 'tra-dinh-lang'), $folder('V2', 'cafe')],
            'VIP_khac_0001' => [$folder('V2', 'cafe')],
            'V1' => [$folder('vi', 'anh-san-pham'), $folder('vv', 'video')],
            'vi' => [$file('vip_i1', 'vip-1.jpg'), $file('vip_i2', 'vip-2.jpg')], 'vv' => [$file('vip_v1', 'vip.mp4', 'video/mp4')],
        ];
        Http::fake(function ($req) use ($open, $private, $public) {
            if (str_contains($req->url(), 'oauth2.googleapis.com/token')) {
                $this->tokens++;
                [$head, $body, $sig] = explode('.', $req['assertion']);
                $raw = base64_decode(strtr($sig, '-_', '+/'));
                $this->assertSame(1, openssl_verify("$head.$body", $raw, $public, OPENSSL_ALGO_SHA256));
                $claims = json_decode(base64_decode(strtr($body, '-_', '+/')), true);
                $this->assertSame('https://www.googleapis.com/auth/drive.readonly', $claims['scope']);

                return Http::response(['access_token' => 'tok-1', 'expires_in' => 3600]);
            }
            $bearer = $req->header('Authorization') === ['Bearer tok-1'];
            if (preg_match('~/files/([^/?]+)~', $req->url(), $m)) {
                if (($req->data()['alt'] ?? '') === 'media') {
                    $this->files++;

                    return $bearer && str_starts_with($m[1], 'vip_') ? Http::response("FILE-$m[1]", 200, ['Content-Type' => 'image/jpeg', 'Content-Length' => (string) strlen("FILE-$m[1]")])
                        : Http::response(['error' => ['message' => 'File not found']], 404);
                }
                // Tên thư mục bằng khóa API; thư mục VIP gốc thì khóa API không mở được (đúng là riêng tư)
                return $m[1] === 'THUONG_tra_01' ? Http::response(['name' => 'Trà Đinh Lăng']) : Http::response(['error' => ['message' => 'File not found']], 404);
            }
            preg_match("/'(.+)' in parents/", $req['q'], $m);
            $tree = $bearer ? $private : $open;

            return isset($tree[$m[1]]) ? Http::response(['files' => $tree[$m[1]]]) : Http::response(['error' => ['message' => 'File not found']], 404);
        });
    }

    private function setUpVip(): Product
    {
        $admin = $this->adminHeaders();
        $this->withHeaders($admin)->putJson('/v1/admin/settings/google', ['service_account' => $this->json, 'vip_folder' => 'https://drive.google.com/drive/folders/VIP_goc_0001'])
            ->assertOk()->assertJsonPath('google_sa_email', 'kho@app-shoppe.iam.gserviceaccount.com')->assertJsonMissingPath('google_sa');
        $product = $this->product('tra', covers: 0, images: 0, videos: 0);
        $product->update(['drive_folder_id' => 'THUONG_tra_01']);
        $this->withHeaders($admin)->postJson('/v1/admin/products/tra/drive')->assertOk()
            ->assertJsonPath('media_counts', ['covers' => 1, 'images' => 8, 'videos' => 0])
            ->assertJsonPath('vip_counts', ['covers' => 0, 'images' => 2, 'videos' => 1])
            ->assertJsonPath('state', 'ready');

        return $product;
    }

    public function test_doc_kho_vip_va_tai_qua_may_chu(): void
    {
        $this->setUpVip();
        $this->assertStringNotContainsString('PRIVATE KEY', Setting::all()['google_sa']);
        $this->assertStringContainsString('PRIVATE KEY', Vault::open(Setting::all()['google_sa']));

        $this->account('vip', 'vip');
        $vip = $this->login('vip', version: '0.23.0')->json('token');
        $media = $this->withToken($vip)->withHeader('X-App-Version', '0.23.0')->getJson('/v1/products/tra/media')->assertOk();
        $private = collect($media->json('images'))->where('private', true)->values();
        $this->assertSame(['/products/tra/media/vip_i1/file', '/products/tra/media/vip_i2/file'], $private->pluck('url')->all());
        $this->assertSame('/products/tra/media/vip_v1/file', $media->json('videos.0.url'));
        $this->withToken($vip)->withHeader('X-App-Version', '0.23.0')->getJson('/v1/products')->assertJsonPath('items.0.media_counts.images', 10);

        $res = $this->withToken($vip)->withHeader('X-App-Version', '0.23.0')->getJson('/v1/products/tra/media/vip_i1/file')->assertOk();
        $this->assertSame('FILE-vip_i1', $res->streamedContent());
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
        $this->withToken($vip)->withHeader('X-App-Version', '0.23.0')->getJson('/v1/products/tra/media/vip_v1/file')->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->assertSame(1, $this->tokens, 'Mã của Google được dùng lại, không xin mỗi lượt');

        // App cũ chưa biết tải qua máy chủ: không nhận ảnh VIP để khỏi chọn trúng ảnh không tải được
        $old = $this->withToken($vip)->withHeader('X-App-Version', '0.22.0')->getJson('/v1/products/tra/media')->assertOk();
        $this->assertCount(8, $old->json('images'));
        $this->withToken($vip)->withHeader('X-App-Version', '0.22.0')->getJson('/v1/products')->assertJsonPath('items.0.media_counts.images', 8);

        // Ảnh thường không tải qua máy chủ; mã lạ thì không có
        $this->assertApiError($this->withToken($vip)->getJson('/v1/products/tra/media/i1/file'), 404, 'NOT_FOUND');
        $this->assertApiError($this->withToken($vip)->getJson('/v1/products/tra/media/khong-co/file'), 404, 'NOT_FOUND');
        // Thiếu chữ ký thì không lấy được dù có token
        $this->sign = false;
        $this->assertApiError($this->withToken($vip)->getJson('/v1/products/tra/media/vip_i1/file'), 426, 'APP_OUTDATED');
    }

    public function test_cron_doc_lai_drive_khong_doi_phien_ban_kho_khi_anh_nhu_cu(): void
    {
        $product = $this->setUpVip();
        $before = Product::libraryVersion();
        $this->travel(1)->hours();
        $this->artisan('kho:dong-bo')->assertSuccessful();
        $this->assertSame($before, Product::libraryVersion(), 'Ảnh như cũ thì app không được báo kho mới');

        $product->media()->where('media_key', 'i8')->delete();
        $this->assertNotSame($before, $missing = Product::libraryVersion());
        $this->artisan('kho:dong-bo')->assertSuccessful();
        $this->assertNotSame($missing, Product::libraryVersion(), 'Drive có thêm ảnh thì phiên bản đổi');
    }

    public function test_goi_thuong_khong_lay_duoc_file_vip(): void
    {
        $this->setUpVip();
        $this->account();
        $token = $this->login(version: '0.23.0')->json('token');
        $media = $this->withToken($token)->withHeader('X-App-Version', '0.23.0')->getJson('/v1/products/tra/media')->assertOk();
        $this->assertSame([], collect($media->json())->flatten(1)->where('private', true)->all());
        $files = $this->files;
        $this->assertApiError($this->withToken($token)->getJson('/v1/products/tra/media/vip_i1/file'), 409, 'VIP_ONLY');
        $this->assertSame($files, $this->files, 'Không gọi Google cho khách không được phép');

        // Người bán tắt kho VIP của gói VIP thì khách VIP cũng không tải được
        $this->account('vip', 'vip');
        $this->withHeaders($this->adminHeaders())->putJson('/v1/admin/plans', ['offline_hours' => 24, 'plans' => [
            'standard' => config('shoppe.plans.standard'), 'vip' => ['vip_media' => false] + config('shoppe.plans.vip')]])->assertOk();
        $vip = $this->login('vip', 'may-2', version: '0.23.0')->json('token');
        $this->assertApiError($this->withToken($vip)->getJson('/v1/products/tra/media/vip_i1/file'), 409, 'VIP_ONLY');
    }

    public function test_cai_dat_kho_vip_o_trang_quan_tri(): void
    {
        $this->withHeaders($this->adminHeaders());
        foreach (['{"type":"authorized_user"}', 'khong phai json', json_encode(['type' => 'service_account', 'client_email' => 'a@b.vn', 'private_key' => 'sai'])] as $bad) {
            $this->assertApiError($this->putJson('/v1/admin/settings/google', ['service_account' => $bad]), 422, 'INVALID_INPUT');
        }
        $this->assertApiError($this->postJson('/v1/admin/settings/google/check'), 503, 'DRIVE_ERROR');
        $this->putJson('/v1/admin/settings/google', ['service_account' => $this->json])->assertOk();
        $this->assertSame(['client_email', 'private_key', 'type'], collect(json_decode(Vault::open(Setting::all()['google_sa']), true))->keys()->sort()->values()->all());
        $this->assertApiError($this->postJson('/v1/admin/settings/google/check'), 422, 'INVALID_INPUT');
        $this->putJson('/v1/admin/settings/google', ['vip_folder' => 'VIP_goc_0001'])->assertOk()->assertJsonPath('vip_folder_id', 'VIP_goc_0001');
        $this->postJson('/v1/admin/settings/google/check')->assertOk()
            ->assertJsonPath('folders', ['cafe', 'tra-dinh-lang'])->assertJsonPath('link_open', false);

        // Thư mục cùng tên chưa có trong kho VIP: vẫn đọc ảnh thường, báo lưu ý
        $this->product('cafe-sua', covers: 0, images: 0, videos: 0)->update(['drive_folder_id' => 'THUONG_tra_01']);
        $this->putJson('/v1/admin/settings/google', ['vip_folder' => 'https://drive.google.com/drive/folders/VIP_khac_0001'])->assertOk();
        $r = $this->postJson('/v1/admin/products/cafe-sua/drive')->assertOk()->assertJsonPath('media_counts.images', 8)->assertJsonPath('vip_counts.images', 0);
        $this->assertStringContainsString('Trà Đinh Lăng', $r->json('skipped.0'));

        $this->putJson('/v1/admin/settings/google', ['service_account' => ''])->assertOk()->assertJsonPath('google_sa_email', null);
    }
}
