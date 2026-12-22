<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Shop;
use App\Services\Security;
use Illuminate\Http\JsonResponse;
use App\Models\ProductMedia;
use App\Services\GoogleAccount;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LibraryController
{
    public function index(Request $request): JsonResponse
    {
        $account = $request->attributes->get('account');
        $perPage = min(100, max(1, $request->integer('per_page', 100)));
        $page = Product::query()->ready()->with(['batch', 'contents'])->withMediaCounts()
            ->orderBy('id')->paginate($perPage, page: max(1, $request->integer('page', 1)));

        return response()->json([
            'page' => $page->currentPage(),
            'total_pages' => $page->lastPage(),
            'items' => collect($page->items())->map(fn (Product $p) => $p->toApi($account))->all(),
        ]);
    }

    public function media(Request $request, string $id): JsonResponse
    {
        $this->assertShop($request);
        $product = Product::query()->ready()->with('media')->find($id)
            ?? throw ApiException::notFound('Sản phẩm này không còn trong kho. Hãy bấm Đồng bộ kho.');

        return response()->json($product->mediaToApi($request->attributes->get('account')));
    }

    /** Một file kho VIP: kiểm tra gói rồi chuyển thẳng từ Google Drive sang app, không lưu lại trên hosting. */
    public function file(Request $request, string $id, string $key): StreamedResponse
    {
        $account = $request->attributes->get('account');
        if (! ($account->plan()['vip_media'] ?? false)) {
            throw new ApiException(409, 'VIP_ONLY', 'Ảnh, video này chỉ dành cho gói VIP. Liên hệ '.Setting::contact().' để nâng gói.');
        }
        $media = ProductMedia::query()->where('product_id', $id)->where('media_key', $key)->where('vip', true)
            ->whereHas('product', fn ($q) => $q->ready())->first()
            ?? throw ApiException::notFound('File này không còn trong kho VIP. Hãy bấm Đồng bộ kho.');
        $res = GoogleAccount::require()->get(rtrim(config('shoppe.google_api_base'), '/')."/drive/v3/files/$media->media_key",
            ['alt' => 'media', 'supportsAllDrives' => 'true'], stream: true, timeout: 600);
        if ($res->failed()) {
            throw new ApiException(502, 'DRIVE_ERROR', $res->status() === 404
                ? 'Máy chủ không mở được file VIP này trên Google Drive. Người bán cần đọc lại thư mục sản phẩm.'
                : "Google Drive báo lỗi {$res->status()} khi tải file VIP. Thử lại sau ít phút.");
        }
        $body = $res->toPsrResponse()->getBody();
        $headers = ['Content-Type' => $media->kind === 'video' ? 'video/mp4' : ($res->header('Content-Type') ?: 'application/octet-stream'),
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        if ($res->header('Content-Length') !== '') {
            $headers['Content-Length'] = $res->header('Content-Length');
        }

        return new StreamedResponse(function () use ($body) {
            @set_time_limit(0);
            while (! $body->eof()) {
                echo $body->read(256 * 1024);
                flush();
                if (connection_aborted()) {
                    break;
                }
            }
        }, 200, $headers);
    }

    /**
     * Link ảnh, video chỉ đưa cho shop được đăng: app gửi kèm ?shop= (mã Shopee đã khai ở POST /shops).
     * Bật "Bắt khai shop khi lấy ảnh kho" thì thiếu mã cũng bị từ chối, sửa app bỏ bước khai shop không lấy được ảnh.
     */
    private function assertShop(Request $request): void
    {
        $key = (string) $request->query('shop', '');
        $account = $request->attributes->get('account');
        if ($key === '') {
            if (Security::get('require_shop') && ! $account->isAdmin()) {
                throw new ApiException(409, 'SHOP_REQUIRED', 'Bản app này chưa gửi mã shop khi lấy ảnh kho. Bấm Cập nhật để lên bản mới rồi đăng lại.');
            }

            return;
        }
        $state = preg_match('/^[A-Za-z0-9_-]{1,40}$/', $key) ? Shop::check($account, $key) : 'unknown';
        if ($state === 'unknown') {
            throw new ApiException(409, 'SHOP_UNKNOWN', 'Shop này chưa được khai với máy chủ. Đăng nhập Shopee trong profile của shop rồi đăng lại.');
        }
        if ($state === 'limit') {
            throw new ApiException(409, 'SHOP_LIMIT', "Shop này vượt số shop của gói {$account->plan()['name']}. Liên hệ ".Setting::contact().' để đổi shop hoặc nâng gói.');
        }
    }

    public function latestApp(): JsonResponse
    {
        $s = Setting::all();

        return response()->json([
            'version' => $s['app_version'],
            'url' => $s['app_url'],
            'sha256' => $s['app_sha256'],
            'notes' => array_values(array_filter(array_map(trim(...), explode("\n", $s['app_notes'])), strlen(...))),
            'published_at' => $s['app_published_at'] ?: null,
        ]);
    }
}
