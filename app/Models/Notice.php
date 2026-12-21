<?php

namespace App\Models;

use App\Exceptions\ApiException;
use Illuminate\Support\Carbon;

/** Thông báo cho khách: bạn viết ở trang quản trị, app hiện thành dải trên cùng cửa sổ. Gửi trong config của /me. */
class Notice
{
    public const LEVELS = ['info' => 'Tin thường', 'warn' => 'Cần chú ý'];

    public const TARGETS = ['all' => 'Mọi khách', 'standard' => 'Gói Thường', 'vip' => 'Gói VIP'];

    public const MAX = 10;

    public static function all(): array
    {
        $list = json_decode(Setting::all()['notices_json'], true);

        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    /** Thay cả danh sách. Thông báo mới (không có id) được cấp id, nên app biết thông báo nào khách đã đóng. */
    public static function replace(array $items): array
    {
        if (count($items) > self::MAX) {
            throw ApiException::invalid('Tối đa '.self::MAX.' thông báo. Xóa bớt thông báo cũ rồi thêm.');
        }
        $old = collect(self::all())->keyBy('id');
        $next = (int) collect(self::all())->max('id') + 1;
        $out = [];
        foreach ($items as $item) {
            $id = isset($item['id']) && $old->has($item['id']) ? (int) $item['id'] : $next++;
            // Sửa chữ thì coi là thông báo mới để khách đã đóng vẫn thấy lại
            if ($old->has($id) && $old[$id]['text'] !== $item['text']) {
                $id = $next++;
            }
            $out[] = ['id' => $id, 'text' => $item['text'], 'level' => $item['level'], 'target' => $item['target'],
                'until' => $item['until'] ?? null, 'created_at' => $old[$id]['created_at'] ?? now()->toIso8601String()];
        }
        Setting::put(['notices_json' => json_encode($out, JSON_UNESCAPED_UNICODE)]);

        return $out;
    }

    /** Thông báo còn hạn của một gói, dạng gửi cho app. */
    public static function forPlan(string $plan): array
    {
        $today = now()->format('Y-m-d');

        return array_values(array_map(fn ($n) => ['id' => $n['id'], 'text' => $n['text'], 'level' => $n['level']],
            array_filter(self::all(), fn ($n) => ($n['target'] === 'all' || $n['target'] === $plan || $plan === 'admin')
                && ($n['until'] === null || $n['until'] >= $today))));
    }

    /** Hết hạn hiển thị chưa, cho trang quản trị. */
    public static function expired(array $n): bool
    {
        return $n['until'] !== null && $n['until'] < now()->format('Y-m-d');
    }

    public static function untilText(?string $until): string
    {
        return $until === null ? '' : Carbon::parse($until)->format('d/m/Y');
    }
}
