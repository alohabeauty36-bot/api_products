<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Setting;
use App\Models\StoreOrder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Nhắn Zalo cho người mua khi đơn được xác nhận, gửi đi: tin theo mẫu của Zalo (ZBS Template Message, trước đây là ZNS), gửi theo số điện thoại, có phí.
 * Zalo OA phải ở gói có OpenAPI và mẫu tin phải được Zalo duyệt. Mặc định tắt. Tài liệu: docs.zaloplatforms.com/docs/ZBS.
 */
class ZaloMessage
{
    /** Trạng thái đơn => mục cài đặt chứa mã mẫu tin. */
    public const EVENTS = ['confirmed' => 'zalo_confirmed_id', 'shipping' => 'zalo_shipping_id'];

    private const NAMES = ['confirmed' => 'báo đơn đã xác nhận', 'shipping' => 'báo đơn đã gửi'];

    /** Các ô mẫu tin được dùng, kèm ví dụ để hiện ở trang quản trị. */
    public const PARAMS = ['order_code' => 'Mã đơn', 'customer_name' => 'Tên người nhận', 'order_date' => 'Ngày đặt, dạng 29/12/2026', 'total' => 'Tổng tiền, dạng 320.000đ',
        'payment_method' => 'Cách trả tiền', 'carrier' => 'Đơn vị giao', 'tracking_code' => 'Mã vận đơn', 'shop_name' => 'Tên cửa hàng', 'shop_phone' => 'Số điện thoại cửa hàng'];

    private const API = 'https://business.openapi.zalo.me';

    private const AUTH = 'https://oauth.zaloapp.com/v4/oa/access_token';

    /** Zalo không nhận access token nữa. */
    private const TOKEN_ERRORS = [-124, -216];

    public static function connected(): bool
    {
        return Setting::all()['zalo_oa'] !== '';
    }

    /** Refresh token chép từ API Explorer của Zalo. Mỗi refresh token dùng được một lần, lần đổi nào cũng nhận về cái mới. */
    public static function connect(#[SensitiveParameter] string $refresh): void
    {
        Setting::put(['zalo_oa' => self::pack($refresh)]);
    }

    /** Gửi tin cho đơn vừa đổi trạng thái. Gọi trong defer(): Zalo lỗi không được làm hỏng đơn, chỉ ghi vào lịch sử đơn để nhân viên biết. */
    public static function send(StoreOrder $order): void
    {
        $config = Store::config();
        $id = $config[self::EVENTS[$order->status] ?? ''] ?? '';
        if (! $config['zalo_on'] || $id === '' || $order->erase_at || ! preg_match('/^0\d{9}$/', (string) $order->phone)) {
            return;
        }
        $name = self::NAMES[$order->status];
        try {
            $template = Cache::remember("zalo-template:$id", 86400, fn () => self::template($id));
            if ($template['problem'] !== '') {
                Cache::forget("zalo-template:$id");
                throw new RuntimeException($template['problem']);
            }
            self::call('post', '/message/template', ['phone' => '84'.substr($order->phone, 1), 'template_id' => $id,
                'template_data' => self::values($order, $config, $template['params']), 'tracking_id' => "{$order->code}-{$order->status}"]);
            $order->log('Zalo', "Đã gửi khách tin $name");
        } catch (Throwable $e) {
            $order->log('Zalo', "Chưa gửi được khách tin $name. ".($e instanceof RuntimeException ? $e->getMessage() : 'Máy chủ gặp lỗi, xem Nhật ký, tab Lỗi máy chủ.'));
            if (! $e instanceof RuntimeException) {
                report($e);
            }
        }
    }

    /** Hỏi Zalo từng mẫu tin đã điền, để chủ cửa hàng biết còn thiếu gì trước khi có đơn. */
    public static function check(): array
    {
        $config = Store::config();
        $out = [];
        try {
            foreach (self::EVENTS as $event => $key) {
                if ($config[$key] !== '') {
                    Cache::forget("zalo-template:{$config[$key]}");
                    $out[] = ['event' => $event, 'id' => $config[$key]] + self::template($config[$key]);
                }
            }
        } catch (RuntimeException $e) {
            throw ApiException::invalid($e->getMessage());
        }

        return $out ?: throw ApiException::invalid('Chưa điền mã mẫu tin nào. Điền ít nhất một mã, lưu cài đặt rồi kiểm tra lại.');
    }

    /** Refresh token bỏ không 3 tháng là hết hạn, nên cửa hàng ít đơn vẫn phải đổi định kỳ. Chạy ké lượt hỏi của trang quản trị. */
    public static function keepAlive(): void
    {
        if (! Store::config()['zalo_on'] || ! Cache::add('zalo-keep', 1, 86400)) {
            return;
        }
        $saved = self::unpack((string) DB::table('settings')->where('name', 'zalo_oa')->value('value'));
        if (! $saved || $saved['at'] > now()->subDays(30)->timestamp) {
            return;
        }
        try {
            self::token(true);
        } catch (RuntimeException $e) {
            report($e);
        }
    }

    /** @return array{name: string, price: string, params: array<string, int>, problem: string} */
    private static function template(string $id): array
    {
        $data = (array) self::call('get', '/template/info/v2', ['template_id' => $id])->json('data');
        $fields = collect($data['listParams'] ?? []);
        $strange = $fields->filter(fn ($p) => ($p['require'] ?? true) && ! isset(self::PARAMS[$p['name'] ?? '']))->pluck('name');
        $status = (string) ($data['status'] ?? '');

        return ['name' => (string) ($data['templateName'] ?? ''), 'price' => (string) ($data['price_sdt'] ?? $data['price'] ?? ''),
            'params' => $fields->whereIn('name', array_keys(self::PARAMS))->mapWithKeys(fn ($p) => [$p['name'] => (int) ($p['maxLength'] ?? 0)])->all(),
            'problem' => match (true) {
                $status === 'PENDING_REVIEW' => "Mẫu tin $id đang chờ Zalo duyệt.",
                $status !== 'ENABLE' => "Mẫu tin $id chưa dùng được (Zalo báo: ".($status ?: 'không rõ').'). Mở trang quản lý mẫu tin của Zalo để xem lý do.',
                $strange->isNotEmpty() => "Mẫu tin $id có ô phần mềm không biết: ".$strange->implode(', ').'. Sửa mẫu, chỉ dùng: '.implode(', ', array_keys(self::PARAMS)).'.',
                default => '',
            }];
    }

    /** Zalo từ chối ô trống nên ô chưa có gì thì ghi Đang cập nhật. */
    private static function values(StoreOrder $order, array $config, array $params): array
    {
        $all = ['order_code' => $order->code, 'customer_name' => $order->name, 'order_date' => $order->created_at->format('d/m/Y'), 'total' => number_format($order->total, 0, ',', '.').'đ',
            'payment_method' => $order->method === 'bank' ? 'Chuyển khoản' : 'Trả khi nhận hàng', 'carrier' => $order->carrier, 'tracking_code' => $order->tracking_code,
            'shop_name' => $config['name'], 'shop_phone' => $config['phone']];
        $out = [];
        foreach ($params as $name => $max) {
            $text = trim((string) $all[$name]) ?: 'Đang cập nhật';
            $out[$name] = $max > 0 ? mb_substr($text, 0, $max) : $text;
        }

        return $out;
    }

    private static function call(string $method, string $path, array $data): Response
    {
        $try = fn (bool $fresh) => self::reach(fn () => Http::timeout(15)->withHeaders(['access_token' => self::token($fresh)])->$method(self::API.$path, $data));
        $res = $try(false);
        if (in_array($res->json('error'), self::TOKEN_ERRORS, true)) {
            $res = $try(true);
        }
        if ($res->json('error') !== 0) {
            throw new RuntimeException('Zalo báo: '.mb_substr((string) ($res->json('message') ?: "lỗi {$res->status()}"), 0, 150).' (mã '.($res->json('error') ?? $res->status()).').');
        }

        return $res;
    }

    private static function reach(callable $run): Response
    {
        try {
            return $run();
        } catch (ConnectionException) {
            throw new RuntimeException('Không nhận được trả lời của Zalo, chưa rõ tin đã tới khách chưa.');
        }
    }

    /** Khóa dòng trong lúc đổi: refresh token chỉ dùng được một lần, hai đơn cùng đổi thì mất cả chuỗi và phải nối lại. */
    private static function token(bool $fresh = false): string
    {
        return DB::transaction(function () use ($fresh) {
            $row = DB::table('settings')->where('name', 'zalo_oa');
            $saved = self::unpack((string) $row->clone()->lockForUpdate()->value('value'));
            if (($saved['refresh'] ?? '') === '') {
                throw new RuntimeException('Chưa nối Zalo OA. Dán refresh token ở menu Zalo Mini App, phần Nhắn tin.');
            }
            // Lượt khác vừa đổi xong trong lúc chờ khóa thì dùng luôn
            if ($saved['access'] !== '' && $saved['until'] > now()->timestamp + 600 && (! $fresh || $saved['at'] > now()->timestamp - 60)) {
                return $saved['access'];
            }
            $config = Store::config();
            $res = self::reach(fn () => Http::asForm()->timeout(15)->withHeaders(['secret_key' => $config['app_secret']])
                ->post(self::AUTH, ['app_id' => $config['zalo_app_id'], 'grant_type' => 'refresh_token', 'refresh_token' => $saved['refresh']]));
            [$access, $refresh] = [$res->json('access_token'), $res->json('refresh_token')];
            if (! is_string($access) || $access === '' || ! is_string($refresh) || $refresh === '') {
                throw new RuntimeException('Zalo không nhận refresh token. Kiểm tra App Secret và ID ứng dụng Zalo, rồi lấy refresh token mới ở API Explorer và dán lại ở menu Zalo Mini App, phần Nhắn tin.');
            }
            $row->update(['value' => self::pack($refresh, $access, now()->timestamp + (int) $res->json('expires_in', 3600))]);

            return $access;
        });
    }

    private static function pack(#[SensitiveParameter] string $refresh, #[SensitiveParameter] string $access = '', int $until = 0): string
    {
        return Vault::seal(json_encode(['refresh' => $refresh, 'access' => $access, 'until' => $until, 'at' => $access === '' ? 0 : now()->timestamp]));
    }

    private static function unpack(string $stored): array
    {
        return json_decode(Vault::open($stored), true) ?: [];
    }
}
