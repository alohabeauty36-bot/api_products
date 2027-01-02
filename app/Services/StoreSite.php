<?php

namespace App\Services;

use App\Models\Setting;

/**
 * Giao diện website bán hàng do chủ đặt ở Bán lẻ, tab Website: thương hiệu, màu, liên hệ, phần nào hiện và thứ tự.
 * Lưu riêng ở settings.site_json, gửi công khai qua GET /store, trường web. Không để khóa hay thông tin riêng tư ở đây.
 */
class StoreSite
{
    /** Phần của trang chủ, theo thứ tự ban đầu. Khớp SECTIONS ở src/types/site.ts bên web-tra-moc-tam. */
    public const SECTIONS = ['hero' => 'Banner lớn đầu trang', 'categories' => 'Danh mục', 'benefits' => 'Lợi ích khi mua', 'sale' => 'Giảm giá hôm nay', 'best' => 'Bán chạy', 'news' => 'Tin tức'];

    /** Phần dùng chung ẩn được. Khớp PARTS ở src/types/site.ts bên web-tra-moc-tam. */
    public const PARTS = ['tiles' => 'Hai khung danh mục cạnh banner', 'news' => 'Tin tức ở menu và chân trang', 'points' => 'Điểm và quà tặng', 'coupons' => 'Mã giảm giá ở chân trang',
        'lookup' => 'Tra đơn hàng ở đầu trang', 'zalo' => 'Nút nhắn Zalo', 'login' => 'Nút đăng nhập', 'reviews' => 'Đánh giá sản phẩm', 'sold' => 'Số đã bán', 'related' => 'Sản phẩm khác ở trang chi tiết'];

    public const ICONS = ['truck' => 'Xe giao hàng', 'check' => 'Hộp đã kiểm', 'user' => 'Người', 'gift' => 'Hộp quà', 'shield' => 'Khiên bảo vệ', 'leaf' => 'Chiếc lá', 'phone' => 'Điện thoại', 'return' => 'Đổi trả'];

    /** Nền có chữ trắng và nền có chữ đen: dưới mức này thì khó đọc (WCAG AA). */
    public const MIN_CONTRAST = 4.5;

    public const WHITE = '#ffffff';

    public const INK = '#14201a';

    public const DEFAULTS = ['name' => '', 'logo' => '', 'show_name' => true, 'icon' => '', 'share_image' => '', 'tagline' => '', 'intro' => '',
        'color' => '#08803f', 'accent' => '#ffdf3d', 'home_title' => '', 'home_description' => '',
        'notice_on' => false, 'notice' => '', 'notice_link' => '',
        'email' => '', 'hours' => '', 'zalo_url' => '', 'facebook' => '', 'tiktok' => '', 'youtube' => '', 'map_url' => '',
        'seller_name' => '', 'seller_address' => '', 'seller_tax' => '', 'seller_license' => '', 'bct_url' => '',
        'benefits' => [],           // [{icon, text}], trống thì web tự ghi theo cài đặt giao hàng và điểm
        'sections' => [],           // [{key, on, title}] theo thứ tự hiện; title trống thì dùng tên có sẵn
        'hidden' => []];            // các mã ở PARTS đang ẩn

    public const IMAGES = ['logo' => 400, 'icon' => 192, 'share_image' => 1200];

    public static function config(): array
    {
        $saved = json_decode(Setting::all()['site_json'], true) ?: [];
        $config = array_merge(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));
        // Bản sau có thêm phần mới thì phần đó nằm cuối và đang hiện
        $sections = array_values(array_filter($config['sections'], fn ($s) => isset(self::SECTIONS[$s['key']])));
        foreach (array_diff(array_keys(self::SECTIONS), array_column($sections, 'key')) as $key) {
            $sections[] = ['key' => $key, 'on' => true, 'title' => ''];
        }

        return ['sections' => $sections] + $config;
    }

    public static function save(array $values): void
    {
        Setting::put(['site_json' => json_encode(array_intersect_key($values, self::DEFAULTS) + self::config(), JSON_UNESCAPED_UNICODE)]);
    }

    /** Dữ liệu gửi cho web. Tên và logo bỏ trống thì lấy của cửa hàng. */
    public static function show(array $store): array
    {
        $config = self::config();
        $config['name'] = $config['name'] ?: $store['name'];
        $config['logo'] = $config['logo'] ?: $store['logo'];
        foreach (self::IMAGES as $key => $width) {
            $config[$key] = MediaLink::imageUrl($config[$key], $width);
        }

        return $config;
    }

    /** Độ tương phản của hai màu dạng #rrggbb, từ 1 đến 21. */
    public static function contrast(string $a, string $b): float
    {
        $light = function (string $hex): float {
            $rgb = array_map(fn ($c) => ($v = hexdec($c) / 255) <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, str_split(ltrim($hex, '#'), 2));

            return 0.2126 * $rgb[0] + 0.7152 * $rgb[1] + 0.0722 * $rgb[2];
        };
        [$x, $y] = [$light($a), $light($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }
}
