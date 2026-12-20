<?php

namespace App\Services;

/** Đọc các file log đang nằm trên hosting: log của Laravel và error_log của PHP. */
class LogFiles
{
    private const TAIL = 512 * 1024;

    private const MAX_ENTRIES = 100;

    /** Tên hiện trên trang => đường dẫn. Chỉ đọc đúng các file này. */
    private static function paths(): array
    {
        $out = [];
        foreach (glob(storage_path('logs/*.log')) ?: [] as $path) {
            $out[basename($path)] = $path;
        }
        // cPanel, DirectAdmin ghi lỗi PHP (kể cả lỗi trước khi Laravel chạy) vào error_log cạnh file chạy
        foreach (['error_log' => base_path('error_log'), 'public/error_log' => public_path('error_log')] as $name => $path) {
            if (is_file($path) && is_readable($path)) {
                $out[$name] = $path;
            }
        }
        uasort($out, fn ($a, $b) => filemtime($b) <=> filemtime($a));

        return $out;
    }

    public static function list(): array
    {
        $out = [];
        foreach (self::paths() as $name => $path) {
            $out[] = ['name' => $name, 'size' => filesize($path), 'updated_at' => now()->setTimestamp(filemtime($path))->toIso8601String()];
        }

        return $out;
    }

    /** Các mục mới nhất của một file, mới lên trước. null = không có file này. */
    public static function entries(string $name): ?array
    {
        $path = self::paths()[$name] ?? null;
        if ($path === null || ! ($file = @fopen($path, 'rb'))) {
            return null;
        }
        $size = filesize($path);
        fseek($file, max(0, $size - self::TAIL));
        $text = mb_scrub((string) stream_get_contents($file));
        fclose($file);

        // [2026-12-21 08:00:00] production.ERROR: ...   hoặc   [21-Dec-2026 08:00:00 UTC] PHP Fatal error: ...
        $parts = preg_split('/^\[(\d{4}-\d\d-\d\d[T ][\d:.+-]+|\d\d-[A-Z][a-z]{2}-\d{4} [\d:]+[^\]]*)\] /m', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        $entries = [];
        for ($i = 1; $i + 1 < count($parts); $i += 2) {
            $body = trim($parts[$i + 1]);
            $level = preg_match('/^\w+\.(\w+): /', $body, $m) ? strtolower($m[1]) : 'error';
            $body = ErrorLog::mask(preg_replace('/^\w+\.\w+: /', '', $body));
            [$title, $detail] = array_pad(explode("\n", $body, 2), 2, '');
            $entries[] = ['at' => $parts[$i], 'level' => $level, 'title' => mb_substr($title, 0, 1000), 'detail' => mb_substr(mb_substr($title, 1000)."\n".$detail, 0, 8000)];
        }

        return ['entries' => array_slice(array_reverse($entries), 0, self::MAX_ENTRIES), 'cut' => $size > self::TAIL || count($entries) > self::MAX_ENTRIES];
    }
}
