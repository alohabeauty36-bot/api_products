<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\StoreAccount;
use App\Models\StoreCoupon;
use App\Models\StoreOrder;
use App\Models\StoreReview;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Người mua trên website, tách khỏi phiên Zalo ở Store. Có hai loại mã khách:
 * web-...   đăng nhập bằng Google; nối với Zalo xong thì đổi thành mã Zalo để chung đơn và điểm.
 * khach-... mua không cần tài khoản, tính từ số điện thoại bằng băm có khóa, để giới hạn số đơn chờ và lượt dùng mã theo số.
 */
class StoreWeb
{
    public const ACCOUNT = 'web-';

    public const GUEST = 'khach-';

    private const PREFIX = 'web';

    private const TOKEN_DAYS = 30;

    private const LINK_MINUTES = 10;

    /** Số lần tra sai cho một số điện thoại trong một giờ, để không ai dò được mã đơn. */
    private const MAX_MISSES = 10;

    public static function isToken(?string $token): bool
    {
        return str_starts_with((string) $token, self::PREFIX.'.');
    }

    /** @return array{token: string, name: string, linked: bool} */
    public static function login(string $idToken): array
    {
        ['sub' => $sub, 'name' => $name] = GoogleLogin::verify($idToken);
        $key = Vault::index("google|$sub");
        $find = fn () => StoreAccount::query()->firstWhere('google_key', $key);
        try {
            $account = $find() ?? StoreAccount::query()->create(['google_key' => $key, 'buyer' => self::ACCOUNT.Str::lower(Str::random(24)), 'name' => $name, 'session' => Str::random(32)]);
        } catch (UniqueConstraintViolationException) {
            $account = $find();         // mở hai thẻ trình duyệt, đăng nhập cùng lúc
        }
        if ($name !== '' && $account->name !== $name) {
            $account->update(['name' => $name]);
        }
        $body = $account->id.'-'.now()->addDays(self::TOKEN_DAYS)->timestamp;

        return ['token' => self::PREFIX.".$body.".self::sign($body, $account->session)] + self::me($account);
    }

    public static function me(StoreAccount $account): array
    {
        return ['name' => $account->name, 'linked' => ! str_starts_with($account->buyer, self::ACCOUNT)];
    }

    public static function account(?string $token): StoreAccount
    {
        [$prefix, $body, $sign] = array_pad(explode('.', (string) $token, 3), 3, '');
        [$id, $until] = array_pad(explode('-', $body, 2), 2, '');
        $account = $prefix === self::PREFIX && (int) $until >= now()->timestamp ? StoreAccount::query()->find((int) $id) : null;
        if (! $account || ! hash_equals(self::sign($body, $account->session), $sign)) {
            throw ApiException::tokenInvalid();
        }

        return $account;
    }

    /** Đăng xuất mọi máy. */
    public static function logout(StoreAccount $account): void
    {
        $account->update(['session' => Str::random(32)]);
    }

    private static function sign(string $body, string $session): string
    {
        return Vault::index("phien-web|$body|$session");
    }

    public static function guest(string $phone): string
    {
        return self::GUEST.Vault::index("khach|$phone");
    }

    public static function isGuest(string $buyer): bool
    {
        return str_starts_with($buyer, self::GUEST);
    }

    /** Chỉ trả cho máy vừa đặt đơn, để sau đó đăng nhập thì đưa đơn vào tài khoản. Không dùng mã đơn và số điện thoại vì hai thứ này in trên phiếu giao. */
    public static function claimKey(StoreOrder $order): string
    {
        return Vault::index("nhan-don|{$order->id}|{$order->code}|{$order->ref}");
    }

    /** Đơn mua không tài khoản, tra bằng mã đơn và số điện thoại. Sai mã hay sai số đều trả cùng một câu. */
    public static function find(string $code, string $phone, bool $lock = false): StoreOrder
    {
        $bucket = 'store-lookup:'.($key = StoreOrder::phoneKey($phone));
        if (RateLimiter::tooManyAttempts($bucket, self::MAX_MISSES)) {
            throw new ApiException(429, 'RATE_LIMITED', 'Số điện thoại này đã tra sai nhiều lần. Chờ một giờ rồi thử lại, hoặc gọi cửa hàng để được hỗ trợ.');
        }
        // Chỉ đơn từ web: đơn Zalo xem trong Mini App
        $order = $key === null ? null : StoreOrder::query()->where(['code' => StoreOrder::codeFrom($code), 'phone_key' => $key, 'source' => 'web'])
            ->whereNull('erase_at')->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if (! $order) {
            RateLimiter::hit($bucket, 3600);
            throw ApiException::notFound('Không tìm thấy đơn này. Kiểm tra lại mã đơn và số điện thoại đã đặt. Đơn đặt trong Zalo thì xem ở Mini App.');
        }

        return $order;
    }

    /** Khách vừa mua không tài khoản rồi đăng nhập: đưa đơn đó vào tài khoản để được điểm. */
    public static function claim(StoreAccount $account, string $code, string $key): void
    {
        DB::transaction(function () use ($account, $code, $key) {
            $order = StoreOrder::query()->where('code', $code)->whereNull('erase_at')->lockForUpdate()->first();
            if (! $order || ! hash_equals(self::claimKey($order), $key)) {
                throw ApiException::notFound('Không đưa được đơn này vào tài khoản. Bạn vẫn xem được đơn ở trang Tra đơn hàng.');
            }
            if (! self::isGuest($order->buyer)) {
                return;     // đã đưa vào rồi
            }
            StoreCoupon::query()->where('order_id', $order->id)->update(['buyer' => $account->buyer]);
            $order->update(['buyer' => $account->buyer]);
            $order->log('Khách', 'Đăng nhập, đưa đơn vào tài khoản web');
        }, 3);
    }

    /** Mã dùng một lần để nối tài khoản web với Zalo. Mini App xin mã, khách gõ vào web: có mã là chắc chắn đúng người, không cần so số điện thoại. */
    public static function linkCode(string $zalo): array
    {
        $code = Store::randomCode(8);
        Cache::put('store-link:'.hash('sha256', $code), $zalo, $until = now()->addMinutes(self::LINK_MINUTES));

        return ['code' => $code, 'expires_at' => $until->toIso8601String()];
    }

    /** Chuyển đơn, đánh giá, mã giảm giá của tài khoản web sang mã Zalo. Điểm tính từ đơn nên tự gộp theo. */
    public static function link(StoreAccount $account, string $code): StoreAccount
    {
        if (! str_starts_with($account->buyer, self::ACCOUNT)) {
            throw new ApiException(409, 'ALREADY_LINKED', 'Tài khoản này đã nối với Zalo rồi.');
        }
        $zalo = Cache::pull('store-link:'.hash('sha256', StoreCoupon::clean($code)))
            ?? throw ApiException::invalid('Mã này sai hoặc đã hết hạn. Mở Mini App, lấy mã mới rồi nhập lại.');
        if (StoreAccount::query()->where('buyer', $zalo)->exists()) {
            throw new ApiException(409, 'ZALO_TAKEN', 'Tài khoản Zalo này đã nối với một tài khoản Google khác. Đăng nhập bằng tài khoản Google đó nhé.');
        }

        // Xếp hàng cùng việc đặt đơn của cả hai mã khách, để không đơn nào sinh ra ở mã cũ giữa chừng
        return StoreOrder::inTurn($zalo, fn () => StoreOrder::inTurn($account->buyer, fn () => DB::transaction(function () use ($account, $zalo) {
            $old = $account->buyer;
            StoreOrder::query()->where('buyer', $old)->update(['buyer' => $zalo]);
            StoreOrder::query()->where('referrer', $old)->update(['referrer' => $zalo]);
            StoreOrder::query()->where(['buyer' => $zalo, 'referrer' => $zalo])->update(['referrer' => null, 'referral_points' => 0]);       // tự giới thiệu mình thì không có điểm
            StoreReview::query()->where('buyer', $old)->whereIn('product_id', StoreReview::query()->where('buyer', $zalo)->pluck('product_id'))->delete();
            StoreReview::query()->where('buyer', $old)->update(['buyer' => $zalo]);
            StoreCoupon::query()->where('buyer', $old)->update(['buyer' => $zalo]);
            DB::table('store_contacts')->where('buyer', $old)->update(['buyer' => $zalo]);
            $codes = DB::table('store_referrals');
            $codes->clone()->where('buyer', $zalo)->exists() ? $codes->where('buyer', $old)->delete() : $codes->where('buyer', $old)->update(['buyer' => $zalo]);
            $account->update(['buyer' => $zalo]);

            return $account;
        }, 3)));
    }

    /** Khách tự xóa tài khoản web. Còn đơn thì cửa hàng phải xử lý, vì đơn đã bán giữ theo luật (StoreErasure). */
    public static function delete(StoreAccount $account): void
    {
        if (StoreOrder::query()->where('buyer', $account->buyer)->exists()) {
            throw new ApiException(409, 'HAS_ORDERS', 'Tài khoản đã có đơn hàng nên cửa hàng xóa giúp bạn. Nhắn hoặc gọi cửa hàng, kèm một mã đơn.');
        }
        $account->delete();
    }

    /** Khách thuộc loại nào, để trang quản trị hiện: zalo, web (tài khoản Google), linked (cả hai), guest (mua web không tài khoản). @return array<string, string> */
    public static function kinds(array $buyers): array
    {
        $linked = StoreAccount::query()->whereIn('buyer', $buyers)->pluck('buyer')->flip();
        $kind = fn (string $b) => match (true) {
            self::isGuest($b) => 'guest',
            str_starts_with($b, self::ACCOUNT) => 'web',
            isset($linked[$b]) => 'linked',
            default => 'zalo',
        };

        return array_combine($buyers, array_map($kind, $buyers));
    }
}
