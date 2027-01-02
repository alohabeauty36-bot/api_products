<?php

namespace App\Models;

use Illuminate\Support\Facades\DB;

/** Cài đặt chung của máy chủ: câu liên hệ, bản mới của app, các gói. Cài đặt bên trong app: xem AppSetting. */
class Setting
{
    public const DEFAULTS = ['contact' => '', 'app_version' => '', 'app_url' => '', 'app_sha256' => '',
        'app_notes' => '', 'app_published_at' => '', 'min_version' => '',
        'app_form' => '', 'plans_json' => '', 'offline_hours' => '',
        'api_rules' => '', 'security_json' => '', 'vault_check' => '', 'pay_json' => '', 'store_json' => '', 'site_json' => '', 'notices_json' => '',
        'google_sa' => '', 'vip_folder_id' => '', 'backup_at' => '', 'zalo_oa' => ''];

    /** Nhớ trong một lượt gọi, vì gói và câu liên hệ được hỏi nhiều lần. */
    private const CACHE = 'shoppe.settings';

    public static function all(): array
    {
        if (! app()->bound(self::CACHE)) {
            app()->instance(self::CACHE, array_merge(self::DEFAULTS,
                array_map(strval(...), DB::table('settings')->pluck('value', 'name')->all())));
        }

        return app(self::CACHE);
    }

    public static function put(array $values): void
    {
        $values = array_intersect_key($values, self::DEFAULTS);
        DB::table('settings')->upsert(array_map(fn ($name) => ['name' => $name, 'value' => (string) $values[$name]], array_keys($values)), 'name');
        app()->forgetInstance(self::CACHE);
    }

    public static function contact(): string
    {
        return self::all()['contact'] ?: 'người bán phần mềm';
    }
}
