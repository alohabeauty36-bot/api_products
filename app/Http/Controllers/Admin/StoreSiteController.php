<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Services\MediaLink;
use App\Services\Store;
use App\Services\StoreSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Trang Website: giao diện website bán hàng. */
class StoreSiteController
{
    private const NAMES = ['name' => 'tên thương hiệu', 'logo' => 'link logo', 'icon' => 'link biểu tượng', 'share_image' => 'link ảnh chia sẻ', 'tagline' => 'khẩu hiệu', 'intro' => 'lời giới thiệu', 'color' => 'màu chính', 'accent' => 'màu nhấn',
        'home_title' => 'tiêu đề trên Google', 'home_description' => 'mô tả trên Google', 'notice' => 'dòng thông báo', 'notice_link' => 'link của thông báo', 'email' => 'email', 'hours' => 'giờ làm việc',
        'zalo_url' => 'link Zalo', 'facebook' => 'link Facebook', 'tiktok' => 'link TikTok', 'youtube' => 'link YouTube', 'map_url' => 'link bản đồ', 'seller_name' => 'tên người bán', 'seller_address' => 'địa chỉ người bán',
        'seller_tax' => 'mã số thuế', 'seller_license' => 'giấy đăng ký kinh doanh', 'bct_url' => 'link Bộ Công Thương', 'benefits.*.text' => 'nội dung lợi ích', 'sections.*.title' => 'tiêu đề phần'];

    public function show(): JsonResponse
    {
        $config = StoreSite::config();
        $store = Store::config();
        $shown = StoreSite::show($store);

        return response()->json($config + ['store_name' => $store['name'], 'web_url' => $store['web_url'], 'google_client_id' => $store['google_client_id'], 'previews' => array_intersect_key($shown, StoreSite::IMAGES),
            'section_names' => StoreSite::SECTIONS, 'part_names' => StoreSite::PARTS, 'icon_names' => StoreSite::ICONS, 'default_colors' => array_intersect_key(StoreSite::DEFAULTS, ['color' => 0, 'accent' => 0])]);
    }

    public function update(Request $request): JsonResponse
    {
        $text = fn (int $max) => "sometimes|nullable|string|max:$max";
        $url = fn (string $hosts = '') => ['sometimes', 'nullable', 'string', 'max:300', 'regex:#^https://'.($hosts ? "([a-z0-9-]+\.)*($hosts)" : '[a-z0-9.-]+\.[a-z]{2,}').'(/[^\s"<>]*)?$#i'];
        $hex = ['sometimes', 'required', 'string', 'regex:/^#[0-9a-f]{6}$/i'];
        $data = $request->validate(['name' => $text(100), 'logo' => $text(500), 'icon' => $text(500), 'share_image' => $text(500), 'show_name' => 'sometimes|boolean', 'tagline' => $text(100), 'intro' => $text(300),
            'color' => $hex, 'accent' => $hex, 'home_title' => $text(100), 'home_description' => $text(300),
            'notice_on' => 'sometimes|boolean', 'notice' => $text(160), 'notice_link' => ['sometimes', 'nullable', 'string', 'max:300', 'regex:#^(https://[a-z0-9.-]+\.[a-z]{2,}|/(?![/\\\\]))[^\s"<>]*$#i'],
            'email' => 'sometimes|nullable|email|max:100', 'hours' => $text(100), 'zalo_url' => $url('zalo\.me'), 'facebook' => $url('facebook\.com|fb\.com|m\.me'), 'tiktok' => $url('tiktok\.com'),
            'youtube' => $url('youtube\.com|youtu\.be'), 'map_url' => $url(), 'bct_url' => ['sometimes', 'nullable', 'string', 'max:300', 'regex:#^https?://([a-z0-9-]+\.)*online\.gov\.vn(/[^\s"<>]*)?$#i'],
            'seller_name' => $text(150), 'seller_address' => $text(250), 'seller_tax' => ['sometimes', 'nullable', 'string', 'regex:/^\d{10}(\d{2}|-\d{3})?$/'], 'seller_license' => $text(200),
            'benefits' => 'sometimes|nullable|list|max:4', 'benefits.*.icon' => ['required', Rule::in(array_keys(StoreSite::ICONS))], 'benefits.*.text' => 'required|string|max:60|distinct',
            'sections' => 'sometimes|list|size:'.count(StoreSite::SECTIONS), 'sections.*.key' => ['required', 'distinct', Rule::in(array_keys(StoreSite::SECTIONS))], 'sections.*.on' => 'required|boolean', 'sections.*.title' => 'nullable|string|max:60',
            'hidden' => 'sometimes|nullable|list', 'hidden.*' => ['distinct', Rule::in(array_keys(StoreSite::PARTS))]],
            ['color.regex' => 'Màu chính phải có dạng #08803f.', 'accent.regex' => 'Màu nhấn phải có dạng #ffdf3d.', 'zalo_url.regex' => 'Link Zalo có dạng https://zalo.me/so-dien-thoai hoặc https://zalo.me/ma-oa.',
                'facebook.regex' => 'Link Facebook có dạng https://www.facebook.com/ten-trang.', 'tiktok.regex' => 'Link TikTok có dạng https://www.tiktok.com/@ten.', 'youtube.regex' => 'Link YouTube có dạng https://www.youtube.com/@ten.',
                'map_url.regex' => 'Link bản đồ phải bắt đầu bằng https://. Mở Google Maps, bấm Chia sẻ rồi chép link.', 'bct_url.regex' => 'Link Bộ Công Thương có dạng http://online.gov.vn/Home/WebDetails/... Chép ở trang đăng ký sau khi được duyệt.',
                'notice_link.regex' => 'Link của thông báo bắt đầu bằng https://, hoặc bằng dấu / nếu là trang trong web, ví dụ /giam-gia.', 'seller_tax.regex' => 'Mã số thuế gồm 10 số, hoặc 12 số, hoặc dạng 0123456789-001.',
                'benefits.*.text.distinct' => 'Có hai lợi ích giống nhau. Sửa lại một dòng.'], self::NAMES);
        foreach (array_keys(StoreSite::IMAGES) as $key) {
            if (isset($data[$key])) {
                try {
                    $data[$key] = MediaLink::parse($data[$key])->url;
                } catch (ApiException $e) {
                    throw ValidationException::withMessages([$key => $e->getMessage()]);
                }
            }
        }
        foreach (['color' => [StoreSite::WHITE, 'Màu chính nhạt quá nên chữ trắng trên nút và đầu trang khó đọc. Chọn màu đậm hơn.'], 'accent' => [StoreSite::INK, 'Màu nhấn tối quá nên chữ đen trên banner khó đọc. Chọn màu sáng hơn.']] as $key => [$on, $message]) {
            if (isset($data[$key])) {
                $data[$key] = strtolower($data[$key]);
                if (StoreSite::contrast($data[$key], $on) < StoreSite::MIN_CONTRAST) {
                    throw ValidationException::withMessages([$key => $message]);
                }
            }
        }
        if (isset($data['sections'])) {
            $data['sections'] = array_map(fn ($s) => ['key' => $s['key'], 'on' => (bool) $s['on'], 'title' => (string) ($s['title'] ?? '')], $data['sections']);
        }
        foreach (['benefits', 'hidden'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] ??= [];
            }
        }
        $data = array_map(fn ($v) => $v ?? '', $data);
        if (array_merge(StoreSite::config(), $data)['notice_on'] && array_merge(StoreSite::config(), $data)['notice'] === '') {
            throw ValidationException::withMessages(['notice' => 'Điền dòng thông báo rồi mới bật, hoặc bỏ tích Hiện dòng thông báo.']);
        }
        StoreSite::save($data);

        return $this->show();
    }
}
