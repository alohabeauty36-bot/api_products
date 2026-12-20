<?php

namespace App\Models;

/** Các gói: mức gốc trong config/shoppe.php, phần đã sửa ở trang quản trị đè lên. */
class Plan
{
    /** Gói quản trị là của chủ phần mềm, luôn không giới hạn nên không sửa. */
    public const EDITABLE = ['standard', 'vip'];

    public static function all(): array
    {
        $saved = json_decode(Setting::all()['plans_json'], true) ?: [];
        $plans = config('shoppe.plans');
        foreach (self::EDITABLE as $key) {
            $plans[$key] = array_merge($plans[$key], array_intersect_key($saved[$key] ?? [], $plans[$key]));
        }

        return $plans;
    }

    public static function get(string $key): array
    {
        $plans = self::all();

        return $plans[$key] ?? $plans['standard'];
    }

    public static function offlineHours(): int
    {
        $saved = Setting::all()['offline_hours'];

        return $saved === '' ? config('shoppe.offline_hours') : (int) $saved;
    }
}
