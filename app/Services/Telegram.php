<?php

namespace App\Services;

use App\Exceptions\ApiException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

use function Illuminate\Support\defer;

/** Tin nhắn Telegram báo đơn bán lẻ cho cửa hàng. Bot token nằm trong địa chỉ gọi nên không ghi lỗi gốc vào nhật ký. */
class Telegram
{
    /** Gửi được thì gửi: Telegram lỗi không được làm hỏng đơn. Gọi trong defer() để khách không phải chờ. */
    public static function send(string $text): void
    {
        ['telegram_token' => $token, 'telegram_chat' => $chat] = Store::config();
        if ($token === '' || $chat === '') {
            return;
        }
        $res = self::call($token, 'sendMessage', ['chat_id' => $chat, 'text' => $text]);
        if (! $res?->successful()) {
            report(new RuntimeException('Không gửi được tin Telegram báo đơn'.($res ? " (Telegram trả {$res->status()})" : ': không nối được Telegram').'.'));
        }
    }

    /**
     * Link vào trang quản trị để ghi trong tin. Lấy từ APP_URL, không dùng url(): url() theo tên miền người gọi tự khai, nên kẻ xấu
     * đặt đơn với tên miền giả là tin báo đơn có link tới trang đăng nhập giả. Chưa đặt APP_URL thì chỉ ghi tên trang.
     */
    public static function adminPage(string $hash, string $name): string
    {
        return ($base = self::baseUrl()) === '' ? "mở trang quản trị, mục $name" : "$base/quan-tri#$hash";
    }

    /** '' là APP_URL còn để trống hoặc còn là địa chỉ mẫu. */
    public static function baseUrl(): string
    {
        $url = rtrim((string) config('app.url'), '/');

        return in_array(parse_url($url, PHP_URL_HOST), [null, false, 'localhost', 'api.tenmien.vn'], true) ? '' : $url;
    }

    /** Tiền về mà không tự khớp được: không báo thì cửa hàng không biết để xử lý. Không gửi nội dung chuyển khoản vì có thể có tên khách. */
    public static function unmatched(int $amount, string $note): void
    {
        defer(fn () => self::send('Khoản chuyển khoản '.number_format($amount, 0, ',', '.')."đ cần xử lý. $note.\nXử lý: ".self::adminPage('revenue/chuyen-khoan', 'Doanh thu, tab Chuyển khoản')))->always();
    }

    /** Tìm Chat ID nếu chưa có rồi gửi tin thử. Trả Chat ID dùng được. */
    public static function test(): string
    {
        ['telegram_token' => $token, 'telegram_chat' => $chat, 'name' => $name] = Store::config();
        if ($token === '') {
            throw ApiException::invalid('Chưa có Bot token. Dán token lấy từ @BotFather, bấm Lưu cài đặt cửa hàng rồi thử lại.');
        }
        if ($chat === '') {
            $updates = self::ok(self::call($token, 'getUpdates', []))->json('result') ?? [];
            $chat = collect($updates)->map(fn ($u) => $u['message']['chat']['id'] ?? $u['my_chat_member']['chat']['id'] ?? null)->filter()->last();
            if (! $chat) {
                throw ApiException::invalid('Bot chưa nhận được tin nào. Mở bot trên Telegram, bấm Start hoặc gửi một tin bất kỳ, rồi bấm lại nút này.');
            }
        }
        self::ok(self::call($token, 'sendMessage', ['chat_id' => $chat, 'text' => "Đã nối Telegram với cửa hàng $name. Có đơn mới sẽ báo ở đây."]));
        Store::save(['telegram_chat' => (string) $chat]);

        return (string) $chat;
    }

    private static function ok(?Response $res): Response
    {
        return match (true) {
            ! $res => throw ApiException::invalid('Hosting không nối được tới Telegram, có thể nhà mạng của hosting đang chặn. Nhờ hosting mở api.telegram.org, hoặc xem đơn mới ngay trên trang này.'),
            in_array($res->status(), [401, 404], true) => throw ApiException::invalid('Telegram không nhận Bot token này. Chép lại token từ @BotFather rồi lưu.'),
            $res->failed() => throw ApiException::invalid('Telegram không gửi được vào Chat ID này. Bấm Start trong bot, hoặc xóa ô Chat ID, lưu rồi thử lại để tự tìm.'),
            default => $res,
        };
    }

    private static function call(string $token, string $method, array $data): ?Response
    {
        try {
            return Http::timeout(10)->connectTimeout(5)->post("https://api.telegram.org/bot$token/$method", $data);
        } catch (Throwable) {
            return null;
        }
    }
}
