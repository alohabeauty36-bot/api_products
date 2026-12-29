<?php

namespace App\Services;

use RuntimeException;

/**
 * Mã hóa thông tin của khách trước khi ghi vào database (AES-256-GCM). Khóa nằm trong file riêng trên hosting, không nằm
 * trong database: lộ bản sao database hay phpMyAdmin thì vẫn không đọc được. Mất file khóa là mất dữ liệu đã mã hóa.
 */
class Vault
{
    public const PREFIX = 'v1:';

    public const UNREADABLE = '[không đọc được]';

    private static ?string $key = null;

    public static function path(): string
    {
        return storage_path('app/khoa-ma-hoa.php');
    }

    private static function key(): string
    {
        if (self::$key !== null) {
            return self::$key;
        }
        $path = self::path();
        // File .php chỉ trả giá trị: lỡ mở được từ trình duyệt cũng không hiện khóa
        if (! is_file($path) && $file = @fopen($path, 'x')) {
            fwrite($file, "<?php\n\n// KHÓA MÃ HÓA thông tin khách. Sao lưu file này cùng database. Mất là không đọc lại được.\nreturn '".base64_encode(random_bytes(32))."';\n");
            fclose($file);
            @chmod($path, 0600);
        }
        $key = is_file($path) ? base64_decode((string) include $path, true) : false;
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('Không đọc được khóa mã hóa storage/app/khoa-ma-hoa.php. Kiểm tra quyền ghi của thư mục storage/app, hoặc chép lại file khóa từ bản sao lưu.');
        }

        return self::$key = $key;
    }

    public static function seal(string $text): string
    {
        if ($text === '') {
            return $text;
        }
        $nonce = random_bytes(12);
        $data = openssl_encrypt($text, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $nonce, $tag);

        return self::PREFIX.base64_encode($nonce.$tag.$data);
    }

    public static function open(string $stored): string
    {
        if (! str_starts_with($stored, self::PREFIX)) {
            return $stored;
        }
        $raw = (string) base64_decode(substr($stored, strlen(self::PREFIX)), true);
        $text = strlen($raw) > 28 ? openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16)) : false;

        return $text === false ? self::UNREADABLE : $text;
    }

    /** Dấu vết của một giá trị, để tìm đúng giá trị đó trên cột mã hóa. Không có khóa thì không dò ngược được. */
    public static function index(string $text): string
    {
        return substr(hash_hmac('sha256', "tim|$text", self::key()), 0, 32);
    }

    /** Dấu vết của khóa, để phát hiện khi khóa bị đổi hoặc mất. */
    public static function fingerprint(): string
    {
        return substr(hash_hmac('sha256', 'khoa', self::key()), 0, 16);
    }

    /** null = không kiểm tra được (Windows). */
    public static function private(): ?bool
    {
        return DIRECTORY_SEPARATOR === '\\' ? null : (fileperms(self::path()) & 0077) === 0;
    }
}
