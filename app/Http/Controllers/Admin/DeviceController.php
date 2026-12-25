<?php

namespace App\Http\Controllers\Admin;

use App\Models\AppSetting;
use App\Models\Device;
use App\Models\Notice;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Mọi máy đang cài app: ai dùng, bản nào, đã nhận cài đặt mới chưa. */
class DeviceController
{
    private const PER_PAGE = 50;

    public function index(Request $request): JsonResponse
    {
        $q = mb_strtolower(trim((string) $request->query('q')));
        $status = (string) $request->query('status');
        $layers = AppSetting::layers();
        $latest = Setting::all()['app_version'];
        $expected = [];
        // Trạng thái phải tính theo cài đặt từng tài khoản nên lọc ở đây, không lọc được trong SQL
        $all = Device::query()->with('account')->orderByDesc('last_seen')->orderBy('id')->get()
            ->map(function (Device $d) use ($layers, &$expected, $latest) {
                $a = $d->account;
                // Khách không có cài đặt riêng thì cùng gói là cùng bộ cài đặt
                $own = $layers->has("account:$a->id") ? $a->id : null;
                $version = $expected[$own ?? $a->plan] ??= AppSetting::build($layers, AppSetting::scopes($a->plan, $own), Notice::forPlan($a->plan))['version'];

                return ['id' => $d->id, 'code' => $d->shortCode(), 'name' => $d->device_name, 'app_version' => $d->app_version,
                    'last_seen' => $d->last_seen->toIso8601String(), 'config_at' => $d->config_at?->toIso8601String(),
                    'old_app' => $latest !== '' && version_compare($d->app_version ?: '0', $latest, '<'),
                    'state' => match (true) {
                        $a->locked || $a->expired() => 'blocked',
                        version_compare($d->app_version ?: '0', config('shoppe.config_app_version'), '<') => 'unsupported',
                        $d->config_version === $version => 'synced',
                        default => 'waiting',
                    },
                    'account' => ['id' => $a->id, 'username' => $a->username, 'full_name' => $a->full_name]];
            });
        $counts = ['total' => $all->count(), 'old_app' => $all->where('old_app', true)->count()]
            + array_merge(array_fill_keys(['synced', 'waiting', 'unsupported', 'blocked'], 0), $all->countBy('state')->all());
        $found = $all->filter(fn (array $d) => ($status === '' || ($status === 'old_app' ? $d['old_app'] : $d['state'] === $status))
            && ($q === '' || str_contains(mb_strtolower(implode(' ', [$d['code'], $d['name'], $d['account']['username'], $d['account']['full_name']])), $q)));
        $pages = max(1, (int) ceil($found->count() / self::PER_PAGE));
        $page = min($pages, max(1, $request->integer('page', 1)));

        return response()->json(['page' => $page, 'total_pages' => $pages, 'total' => $found->count(), 'counts' => $counts,
            'items' => $found->forPage($page, self::PER_PAGE)->values()]);
    }
}
