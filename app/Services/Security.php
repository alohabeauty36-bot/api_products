<?php

namespace App\Services;

use App\Models\Setting;

/** Các mục bảo mật chỉnh ở trang quản trị. */
class Security
{
    public const DEFAULTS = [
        'require_signature' => true,        // app phải ký mỗi lượt gọi bằng khóa của máy
        'require_shop' => false,            // chỉ đưa ảnh kho khi app gửi kèm mã một shop được đăng (app từ 0.21.0)
        'token_days' => 30,                 // app không dùng quá số ngày này thì đăng nhập lại
        'auto_block' => true, 'block_after' => 60, 'block_minutes' => 60,
        'admin_idle_minutes' => 120,
        'admin_ips' => [],                  // trống = mọi nơi
    ];

    public static function get(string $key): mixed
    {
        return self::all()[$key];
    }

    public static function all(): array
    {
        return array_merge(self::DEFAULTS, array_intersect_key(json_decode(Setting::all()['security_json'], true) ?: [], self::DEFAULTS));
    }

    public static function put(array $values): void
    {
        Setting::put(['security_json' => json_encode(array_merge(self::all(), array_intersect_key($values, self::DEFAULTS)))]);
    }

    /** Các API kèm phần đã chỉnh: khóa => [enabled, limit, message...]. */
    public static function apis(): array
    {
        $saved = json_decode(Setting::all()['api_rules'], true) ?: [];
        $out = [];
        foreach (config('api_catalog') as $key => $api) {
            $rule = $saved[$key] ?? [];
            $out[$key] = $api + ['enabled' => ! $api['off'] || ($rule['enabled'] ?? true), 'message' => (string) ($rule['message'] ?? ''), 'default_limit' => $api['limit']];
            $out[$key]['limit'] = $rule['limit'] ?? $api['limit'];
        }

        return $out;
    }
}
