<?php

namespace App\Models;

use App\Exceptions\ApiException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cài đặt của app khách, chỉnh từ trang quản trị. Ba tầng, tầng sau đè tầng trước:
 * mọi khách (all) → gói (plan:vip) → từng tài khoản (account:15).
 */
class AppSetting
{
    public const ALL = 'all';

    public const FREE = 'free';         // khách tự chọn, bỏ qua tầng trên

    public const PRESET = 'preset';     // đặt sẵn, khách đổi được

    public const LOCKED = 'locked';     // bắt buộc

    /** Danh sách cài đặt, tên => mô tả. */
    public static function schema(): array
    {
        return array_merge(...array_values(config('app_settings')));
    }

    /** Các tầng ảnh hưởng tới một gói hoặc một tài khoản, từ chung tới riêng. */
    public static function scopes(string $plan, int|string|null $accountId = null): array
    {
        return array_values(array_filter([self::ALL, "plan:$plan", $accountId === null ? null : "account:$accountId"]));
    }

    /** Đọc nhiều tầng một lần: tầng => tên => [mode, value]. */
    public static function layers(?array $scopes = null): Collection
    {
        return DB::table('app_settings')->when($scopes, fn ($q) => $q->whereIn('scope', $scopes))->orderBy('name')->get()
            ->groupBy('scope')->map(fn (Collection $rows) => $rows->mapWithKeys(
                fn ($r) => [$r->name => ['mode' => $r->mode, 'value' => json_decode((string) $r->value, true)]])->all());
    }

    /** Gộp các tầng: tên => [mode, value, scope quyết định]. Tính cả mục "khách tự chọn". */
    public static function merge(Collection $layers, array $scopes): array
    {
        $out = [];
        foreach ($scopes as $scope) {
            foreach ($layers->get($scope, []) as $name => $item) {
                $out[$name] = $item + ['scope' => $scope];
            }
        }

        return array_intersect_key($out, self::schema());
    }

    /** Thay toàn bộ một tầng. Mục không gửi lên là theo tầng trên. */
    public static function replace(string $scope, ?int $accountId, array $items): void
    {
        $schema = self::schema();
        $rows = [];
        foreach ($items as $name => $item) {
            $spec = $schema[$name] ?? throw ApiException::invalid("Không có cài đặt tên \"$name\". Tải lại trang rồi thử lại.");
            $mode = is_array($item) ? ($item['mode'] ?? null) : null;
            if (! in_array($mode, [self::FREE, self::PRESET, self::LOCKED], true)) {
                throw ApiException::invalid("{$spec['label']}: chưa chọn cách áp dụng.");
            }
            $value = $mode === self::FREE ? null : self::clean($spec, $item['value'] ?? null);
            $rows[] = ['scope' => $scope, 'account_id' => $accountId, 'name' => $name, 'mode' => $mode,
                'value' => json_encode($value, JSON_UNESCAPED_UNICODE)];
        }
        DB::transaction(function () use ($scope, $rows) {
            DB::table('app_settings')->where('scope', $scope)->delete();
            DB::table('app_settings')->insert($rows);
        });
    }

    /** Phần "config" trong docs/API.md. */
    public static function forApp(Account $account): array
    {
        $scopes = self::scopes($account->plan, $account->id);

        return self::build(self::layers($scopes), $scopes, Notice::forPlan($account->plan));
    }

    public static function build(Collection $layers, array $scopes, array $notices = []): array
    {
        $settings = [];
        foreach (self::merge($layers, $scopes) as $name => $item) {
            if ($item['mode'] !== self::FREE) {
                $settings[$name] = ['value' => $item['value'], 'locked' => $item['mode'] === self::LOCKED];
            }
        }
        ksort($settings);
        $stored = Setting::all();
        $config = [
            'settings' => (object) $settings,
            'form' => (object) (json_decode($stored['app_form'], true) ?: []),
            'contact' => $stored['contact'],
            'notices' => $notices,
        ];

        return ['version' => substr(hash('sha256', json_encode($config)), 0, 12)] + $config;
    }

    /** Kiểm tra và chuẩn hóa một giá trị theo kiểu. */
    public static function clean(array $spec, mixed $value): mixed
    {
        $fail = fn (string $why) => throw ApiException::invalid("{$spec['label']}: $why");
        if ($value === null || $value === '') {
            return ($spec['empty'] ?? false) ? ($spec['type'] === 'text' ? '' : null) : $fail('chưa điền giá trị.');
        }
        $number = function (mixed $v) use ($spec, $fail): int|float {
            $whole = $spec['type'] !== 'number';
            if (! is_numeric($v) || ($whole && (float) $v !== floor((float) $v))) {
                $fail($whole ? 'phải là số nguyên.' : 'phải là số.');
            }
            if ($v < $spec['min'] || $v > $spec['max']) {
                $fail("phải từ {$spec['min']} đến ".number_format($spec['max'], 0, ',', '.').'.');
            }

            return $whole ? (int) $v : (float) $v;
        };
        $time = fn (mixed $v): string => is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : $fail('giờ phải có dạng 08:00.');
        $pair = function (callable $each) use ($value, $fail): array {
            if (! is_array($value) || ! array_is_list($value) || count($value) !== 2) {
                $fail('cần đủ hai ô "từ" và "đến".');
            }

            return array_map($each, $value);
        };
        switch ($spec['type']) {
            case 'bool':
                return is_bool($value) ? $value : $fail('phải là bật hoặc tắt.');
            case 'int':
            case 'number':
                return $number($value);
            case 'select':
                return is_scalar($value) && isset($spec['options'][(string) $value]) ? (string) $value : $fail('hãy chọn một mục trong danh sách.');
            case 'time':
                return $time($value);
            case 'range':
                [$from, $to] = $pair($number);

                return $from <= $to ? [$from, $to] : $fail('số "đến" phải lớn hơn hoặc bằng số "từ".');
            case 'time_range':
                [$from, $to] = $pair($time);

                return $from < $to ? [$from, $to] : $fail('giờ kết thúc phải sau giờ bắt đầu.');
            default:
                if (! is_string($value) || mb_strlen(trim($value)) > $spec['max']) {
                    $fail("tối đa {$spec['max']} ký tự.");
                }

                return trim($value);
        }
    }
}
