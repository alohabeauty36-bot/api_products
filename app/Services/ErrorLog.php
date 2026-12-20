<?php

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Lỗi bên trong máy chủ (500). Ghi vào file như thường lệ, và vào database để xem ở trang quản trị. */
class ErrorLog
{
    /** Trả false để Laravel không ghi lại lần nữa: bản ghi mặc định kèm cả giá trị trong câu SQL. */
    public static function record(Throwable $e): bool
    {
        $message = self::message($e);
        $place = self::place($e);
        $trace = self::trace($e);
        try {
            Log::error($e::class.": $message tại $place\n$trace");
        } catch (Throwable) {
            error_log($e::class.": $message tại $place");       // thư mục storage/logs không ghi được
        }
        try {
            $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();
            $row = ['message' => $message, 'trace' => $trace, 'last_at' => now(),
                'path' => mb_substr($request ? $request->method().' /'.$request->path() : 'Lệnh trên máy chủ', 0, 200),
                'username' => (string) $request?->attributes->get('account')?->username];
            // Cùng loại lỗi ở cùng một dòng mã thì gộp, chỉ tăng số lần
            $key = sha1($e::class.'|'.$place.'|'.preg_replace('/\d+|\'[^\']*\'/', '?', $message));
            $table = DB::table('server_errors');
            if (! (clone $table)->where('fingerprint', $key)->update($row + ['count' => DB::raw('count + 1')])) {
                $table->insertOrIgnore($row + ['fingerprint' => $key, 'kind' => mb_substr($e::class, 0, 150), 'place' => mb_substr($place, 0, 250), 'first_at' => now()]);
            }
        } catch (Throwable) {
            // database đang hỏng: đã có trong file log
        }

        return false;
    }

    /** Chỗ trong mã của phần mềm này, không phải trong thư viện: đó mới là chỗ cần xem. */
    private static function place(Throwable $e): string
    {
        foreach ([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()] as $f) {
            $file = self::relative($f['file'] ?? '');
            if ($file !== '' && ! preg_match('#^(vendor|public)/|^artisan$#', $file)) {
                return $file.':'.($f['line'] ?? '?');
            }
        }

        return self::relative($e->getFile()).':'.$e->getLine();
    }

    private static function message(Throwable $e): string
    {
        // Câu SQL giữ dấu ?, không ghi giá trị thật (có thể là mã băm mật khẩu, token)
        $text = $e instanceof QueryException ? ($e->getPrevious()?->getMessage() ?? 'Lỗi database').' (SQL: '.$e->getSql().')' : $e->getMessage();

        return mb_substr(self::mask(mb_scrub($text)), 0, 4000);
    }

    private static function trace(Throwable $e): string
    {
        $lines = [];
        foreach (array_slice($e->getTrace(), 0, 40) as $i => $f) {
            $lines[] = "#$i ".(isset($f['file']) ? self::relative($f['file']).':'.($f['line'] ?? '?') : '[nội bộ]').' '.($f['class'] ?? '').($f['type'] ?? '').$f['function'].'()';
        }

        return mb_substr(implode("\n", $lines), 0, 12000);
    }

    private static function relative(string $path): string
    {
        return ltrim(str_replace([base_path(), '\\'], ['', '/'], $path), '/');
    }

    /** Che mật khẩu, token, khóa lọt vào chữ của lỗi hoặc file log cũ. */
    public static function mask(string $text): string
    {
        return preg_replace([
            '/\$2[aby]\$\d\d\$[.\/A-Za-z0-9]{53}/', '/Bearer\s+\S+/i', '/AIza[0-9A-Za-z_-]{20,}/', '/\b[0-9a-f]{64}\b/i', '/\b[A-Za-z0-9]{64}\b/',
            '/("?(?:password|password_hash|token|token_hash|api_key|key|secret)"?\s*(?:=>|[:=])\s*)("[^"]*"|\'[^\']*\'|[^\s,;)&]+)/i',
        ], ['[đã che]', 'Bearer [đã che]', '[đã che]', '[đã che]', '[đã che]', '$1[đã che]'], $text) ?? '[không đọc được]';
    }
}
