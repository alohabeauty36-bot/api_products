<?php

namespace App\Services;

use App\Exceptions\ApiException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SensitiveParameter;
use ZipArchive;

/**
 * Bản sao lưu tải về máy: file zip khóa bằng mật khẩu (AES-256), gồm toàn bộ database và khóa mã hóa.
 * Hosting chia sẻ thường không cho chạy mysqldump nên tự ghi SQL. Khôi phục bằng phpMyAdmin, xem README.md.
 */
class Backup
{
    /** Bảng chỉ chép cấu trúc: nhật ký tự dọn, và phiên đăng nhập, để khôi phục bản cũ không làm sống lại phiên đã thoát. */
    private const EMPTY = ['api_logs', 'server_errors', 'request_nonces', 'tokens'];

    private const ROWS = 500;

    private const GUIDE = <<<'TXT'
        BẢN SAO LƯU APP SHOPPE

        database.sql       toàn bộ dữ liệu: khách, đơn hàng, điểm, sản phẩm, cài đặt
        khoa-ma-hoa.php    khóa đọc tên, số điện thoại, địa chỉ khách. Thiếu file này thì các ô đó không đọc được

        CÁCH KHÔI PHỤC
        1. Trên hosting mới: cài phần mềm theo README, tới hết bước điền thông tin MySQL trong file .env.
           Trên hosting cũ: tải một bản sao lưu mới trước, vì bước 2 thay hết dữ liệu đang có.
        2. Mở phpMyAdmin, chọn đúng database, bấm Nhập (Import), chọn file database.sql.
        3. Chép khoa-ma-hoa.php vào thư mục storage/app, đè lên file cũ nếu có.
        4. Điền SETUP_KEY trong .env, mở trang /cai-dat, bỏ trống tên và mật khẩu, bấm Cài đặt để cập nhật bảng,
           rồi xóa trống SETUP_KEY.
        5. Đăng nhập lại trang quản trị. Mọi app của khách cũng phải đăng nhập lại.
        6. Có nhắn tin Zalo cho khách thì dán refresh token mới ở menu Zalo Mini App, phần Nhắn tin.
        7. Khách nào yêu cầu xóa dữ liệu sau ngày sao lưu thì xóa lại.

        Mật khẩu trang quản trị là mật khẩu tại lúc sao lưu.
        TXT;

    /** Tạo file zip, trả đường dẫn. Nơi gọi xóa file sau khi gửi đi. */
    public static function create(#[SensitiveParameter] string $password): string
    {
        if (! class_exists(ZipArchive::class) || ! ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256, true)) {
            throw ApiException::invalid('Hosting chưa bật phần mở rộng zip của PHP nên chưa tạo được bản sao lưu. Bật zip trong phần chọn PHP của hosting rồi thử lại.');
        }
        @set_time_limit(600);
        self::sweep();
        $sql = self::path('sql');
        $zip = self::path('zip');
        try {
            self::dump($sql);
            $archive = new ZipArchive;
            $ok = $archive->open($zip, ZipArchive::CREATE | ZipArchive::EXCL) === true && $archive->setPassword($password)
                && $archive->addFile($sql, 'database.sql') && $archive->addFile(Vault::path(), 'khoa-ma-hoa.php') && $archive->addFromString('HUONG-DAN.txt', self::GUIDE)
                && $archive->setEncryptionName('database.sql', ZipArchive::EM_AES_256) && $archive->setEncryptionName('khoa-ma-hoa.php', ZipArchive::EM_AES_256)
                && $archive->close();
            if (! $ok || ! is_file($zip)) {
                throw new RuntimeException('Không ghi được file sao lưu. Kiểm tra dung lượng trống và quyền ghi của thư mục storage/app trên hosting.');
            }
            @chmod($zip, 0600);

            return $zip;
        } catch (\Throwable $e) {
            @unlink($zip);
            throw $e;
        } finally {
            @unlink($sql);
        }
    }

    private static function path(string $type): string
    {
        return storage_path('app/sao-luu-'.bin2hex(random_bytes(12)).".$type");
    }

    /** File còn sót khi lượt trước bị hosting ngắt giữa chừng. */
    private static function sweep(): void
    {
        foreach (glob(storage_path('app/sao-luu-*')) ?: [] as $old) {
            if (filemtime($old) < time() - 3600) {
                @unlink($old);
            }
        }
    }

    private static function dump(string $path): void
    {
        $file = @fopen($path, 'x') ?: throw new RuntimeException('Không ghi được vào thư mục storage/app. Kiểm tra quyền ghi (755) trên hosting.');
        @chmod($path, 0600);
        $write = function (string $text) use ($file): void {
            if (fwrite($file, $text) !== strlen($text)) {
                throw new RuntimeException('Hosting hết dung lượng khi đang tạo bản sao lưu. Xóa bớt file trên hosting rồi thử lại.');
            }
        };
        try {
            $write("-- App Shoppe, sao lưu lúc ".now()->toIso8601String()."\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n");
            // Trong một transaction để mọi bảng cùng một thời điểm, dù đang có đơn mới
            DB::transaction(function () use ($write) {
                foreach (DB::select("show full tables where Table_type = 'BASE TABLE'") as $row) {
                    self::table((string) array_values((array) $row)[0], $write);
                }
            });
            $write("\nSET FOREIGN_KEY_CHECKS = 1;\n");
        } finally {
            fclose($file);
        }
    }

    private static function table(string $table, callable $write): void
    {
        $create = ((array) DB::selectOne("show create table `$table`"))['Create Table'];
        $write("\nDROP TABLE IF EXISTS `$table`;\n$create;\n");
        if (in_array($table, self::EMPTY, true)) {
            return;
        }
        $keys = array_map(fn ($k) => $k->Column_name, DB::select("show keys from `$table` where Key_name = 'PRIMARY'"));
        $pdo = DB::connection()->getPdo();
        $value = fn ($v) => match (true) {
            $v === null => 'NULL',
            is_int($v), is_float($v) => (string) $v,
            default => $pdo->quote((string) $v),
        };
        for ($page = 1; ; $page++) {
            $query = DB::table($table)->forPage($page, self::ROWS);
            foreach ($keys as $key) {
                $query->orderBy($key);
            }
            $rows = $query->get();
            // Mỗi dòng một câu lệnh: mô tả sản phẩm dài cũng không vượt giới hạn gói tin của MySQL
            foreach ($rows as $row) {
                $row = (array) $row;
                $write("INSERT INTO `$table` (`".implode('`, `', array_keys($row)).'`) VALUES ('.implode(', ', array_map($value, $row)).");\n");
            }
            if ($rows->count() < self::ROWS) {
                return;
            }
        }
    }
}
