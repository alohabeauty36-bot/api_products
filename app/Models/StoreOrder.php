<?php

namespace App\Models;

use App\Casts\Sealed;
use App\Exceptions\ApiException;
use App\Services\StoreWheel;
use App\Services\Vault;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Đơn của người mua lẻ trên Zalo Mini App và website. */
class StoreOrder extends Model
{
    public const STATUSES = ['new' => 'Chờ xác nhận', 'confirmed' => 'Đã xác nhận', 'shipping' => 'Đang giao', 'done' => 'Đã giao', 'canceled' => 'Đã hủy'];

    /** Nơi khách đặt đơn. Ghi lúc đặt và không đổi, kể cả khi khách nối tài khoản web với Zalo. */
    public const SOURCES = ['zalo' => 'Zalo', 'web' => 'Web'];

    /** Điểm khách tự có, chưa gồm điểm giới thiệu bạn bè (invited): cộng khi đơn đã giao và đã thu tiền; đơn hủy hoặc hoàn tiền thì thôi cộng và trả điểm đã đổi. */
    public const BALANCE = "sum(case when status = 'done' and payment = 'paid' then points + referral_points else 0 end)
        - sum(case when status <> 'canceled' and payment <> 'refunded' then points_used else 0 end)";

    /** Chờ đơn trước của cùng khách tối đa bấy nhiêu giây. */
    private const TURN_WAIT = 10;

    protected $guarded = ['id'];

    protected $attributes = ['source' => 'zalo', 'status' => 'new', 'payment' => 'unpaid', 'zalo_order_id' => '', 'points_used' => 0, 'referral_points' => 0,
        'zone' => '', 'carrier' => '', 'tracking_code' => '', 'cancel_reason' => ''];

    protected $casts = ['items' => 'array', 'shipping_fee' => 'integer', 'total' => 'integer',
        'points' => 'integer', 'points_used' => 'integer', 'referral_points' => 'integer', 'reward' => 'array',
        'name' => Sealed::class, 'phone' => Sealed::class, 'address' => Sealed::class, 'note' => Sealed::class,
        'staff_note' => Sealed::class, 'paid_at' => 'datetime', 'done_at' => 'datetime',
        'erase_at' => 'datetime', 'erased_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $order) {
            $order->code ??= self::newCode();
        });
        static::saving(function (self $order) {
            if ($order->isDirty('phone')) {
                $order->phone_key = self::phoneKey((string) $order->phone);
            }
        });
    }

    /**
     * Mã đơn, cũng là nội dung chuyển khoản: DH, ngày đặt, 4 số ngẫu nhiên, ví dụ DH2612284731. Không lộ cửa hàng có bao nhiêu đơn.
     * Không trùng: ở đây tránh mã đã có, cột code là duy nhất nên hai đơn cùng lúc lấy trúng một mã thì đơn sau được tạo lại với mã khác.
     * Sau DH chỉ dùng số vì SePay nhận mã theo tiền tố và hậu tố số. Đơn trước ngày có cột code giữ mã cũ, ví dụ DH12.
     */
    private static function newCode(): string
    {
        $try = 0;
        do {
            $digits = ++$try > 20 ? 8 : 4;      // ngày quá đông, 4 số gần hết thì dùng 8 số
            $code = 'DH'.now()->format('ymd').str_pad((string) random_int(0, 10 ** $digits - 1), $digits, '0', STR_PAD_LEFT);
        } while (self::query()->where('code', $code)->exists());

        return $code;
    }

    /** Mã đơn người dùng gõ, chấp nhận thiếu DH, có dấu cách, chữ thường. '' = không phải mã đơn. */
    public static function codeFrom(string $text): string
    {
        return preg_match('/^(?:DH)?0*(\d{1,15})$/i', preg_replace('/\s+/', '', $text), $m) ? "DH$m[1]" : '';
    }

    /** Số điện thoại người dùng gõ, chấp nhận dấu cách, dấu chấm, +84. '' = không phải số điện thoại. */
    public static function phoneFrom(string $text): string
    {
        $phone = preg_replace('/^(?:\+?84|0)(?=\d{9}$)/', '0', preg_replace('/[\s.()-]+/', '', $text));

        return preg_match('/^0\d{9}$/', $phone) ? $phone : '';
    }

    /** Giá trị cột phone_key, để tìm đơn bằng số điện thoại dù cột phone mã hóa. */
    public static function phoneKey(string $phone): ?string
    {
        return ($phone = self::phoneFrom($phone)) === '' ? null : Vault::index($phone);
    }

    /** Tìm theo mã đơn hoặc số điện thoại đầy đủ. Gõ đúng 4 số thì tìm cả đơn có 4 số cuối đó. */
    public function scopeSearch(Builder $query, string $text): void
    {
        $query->where(fn ($q) => $q->where('code', self::codeFrom($text))
            ->when(preg_match('/^\d{4}$/', $text), fn ($q) => $q->orWhere('code', 'like', "DH______%$text"))
            ->when(self::phoneKey($text), fn ($q, $key) => $q->orWhere('phone_key', $key)));
    }

    /**
     * Chạy việc đặt đơn của một khách lần lượt, đơn sau chờ đơn trước xong. Phải gọi ngoài transaction, để đơn sau đọc được đơn trước.
     * Dùng khóa có tên của MySQL vì khách mới chưa có dòng nào để khóa. Tên kèm database vì hosting chia sẻ dùng chung một MySQL.
     */
    public static function inTurn(string $buyer, callable $work): mixed
    {
        $name = 'dat-don-'.substr(hash('sha256', DB::getDatabaseName()."|$buyer"), 0, 40);
        if ((int) DB::scalar('select get_lock(?, ?)', [$name, self::TURN_WAIT]) !== 1) {
            throw new ApiException(429, 'RATE_LIMITED', 'Đơn trước của bạn đang được xử lý. Chờ một phút rồi bấm Đặt hàng lần nữa.');
        }
        try {
            return $work();
        } finally {
            DB::scalar('select release_lock(?)', [$name]);
        }
    }

    /** lock: đang đổi điểm, để hai đơn đặt cùng lúc không tiêu chung một số điểm. */
    public static function balance(string $buyer, bool $lock = false): int
    {
        return (int) self::query()->where('buyer', $buyer)->when($lock, fn ($query) => $query->lockForUpdate())->selectRaw(self::BALANCE.' as n')->value('n')
            + (int) (self::invited([$buyer])[$buyer] ?? 0);
    }

    /** Điểm được cộng nhờ bạn bè mua hàng, theo từng người giới thiệu. */
    public static function invited(array $buyers): array
    {
        return self::query()->whereIn('referrer', $buyers)->where(['status' => 'done', 'payment' => 'paid'])->groupBy('referrer')
            ->selectRaw('referrer, sum(referral_points) as n')->pluck('n', 'referrer')->all();
    }

    /**
     * Người mua chưa có đơn nào. Đơn hủy trước khi giao không tính, để khách đặt nhầm còn dùng được ưu đãi; trả hàng sau khi giao thì đã tính là mua.
     * lock: đang đặt đơn, để hai đơn gửi cùng lúc không cùng được ưu đãi.
     */
    public static function isFirst(string $buyer, bool $lock = false): bool
    {
        return ! self::query()->where('buyer', $buyer)->where(fn ($query) => $query->where('status', '<>', 'canceled')->orWhereNotNull('done_at'))
            ->when($lock, fn ($query) => $query->lockForUpdate())->first('id');
    }

    /** Đơn đã hủy mà chưa trả tiền khách. */
    public function scopeOwed(Builder $query): void
    {
        $query->where(['status' => 'canceled', 'payment' => 'paid']);
    }

    /** Số đơn theo từng trạng thái, luôn đủ mọi trạng thái. */
    public static function counts(Builder $orders): array
    {
        $counts = $orders->clone()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return array_map(fn ($status) => (int) ($counts[$status] ?? 0), array_combine($keys = array_keys(self::STATUSES), $keys));
    }

    /** Ghi lịch sử đơn. Không đưa tên, số điện thoại, địa chỉ khách vào text. */
    public function log(string $by, string $text): void
    {
        DB::table('store_order_events')->insert(['order_id' => $this->id, 'by' => mb_substr($by, 0, 100), 'text' => mb_substr($text, 0, 300), 'created_at' => now()]);
    }

    /** Chuyển trạng thái, chỉ đi tới: hai người cùng mở một đơn thì người bấm sau không kéo lùi được. Gọi khi đã khóa dòng, chưa lưu. */
    public function moveTo(string $status, string $by): void
    {
        $steps = array_flip(array_keys(self::STATUSES));
        if ($this->status === 'canceled') {
            throw ApiException::invalid('Đơn đã hủy và hàng đã trả về kho nên không mở lại được. Nhờ khách đặt đơn mới.');
        }
        if ($this->payment === 'refunded') {
            throw ApiException::invalid('Đơn đã hoàn tiền nên không giao tiếp được. Bấm Hủy đơn để trả hàng về kho.');
        }
        if ($steps[$status] < $steps[$this->status]) {
            throw ApiException::invalid('Đơn này vừa được người khác chuyển sang '.self::STATUSES[$this->status].'. Đóng cửa sổ rồi mở lại đơn để xem.');
        }
        $this->status = $status;
        if ($status === 'done') {
            $this->done_at = now();
            StoreWheel::show() ?? StoreCoupon::thank($this);      // có vòng quay thì khách tự quay lấy mã, một đơn không tặng hai mã
        }
        $this->log($by, 'Chuyển sang '.self::STATUSES[$status]);
    }

    /** Hủy đơn, hoặc khách trả hàng sau khi giao. restock: hàng còn bán được thì trả về tồn kho. Gọi khi đã khóa dòng, chưa lưu. */
    public function cancel(string $by, string $reason = '', bool $restock = true): void
    {
        $returned = $this->status === 'done';
        $this->fill(['status' => 'canceled', 'cancel_reason' => $reason]);
        StoreCoupon::takeBack($this);
        $missed = [];
        if ($restock) {
            foreach ($this->items as $i) {
                if (! StoreVariant::restock($i['product_id'], $i['variant_id'] ?? null, $i['quantity'])) {
                    $missed[] = "{$i['name']} x {$i['quantity']}";
                }
            }
            DB::table('store_rewards')->where('id', $this->reward['id'] ?? 0)->increment('stock');
        }
        $this->log($by, ($returned ? 'Khách trả hàng' : 'Hủy đơn').($restock ? ', hàng về kho' : ', không nhập lại kho').($reason === '' ? '' : ". Lý do: $reason")
            .($missed ? '. Phân loại đã đổi nên chưa cộng kho, hãy tự cộng: '.implode(', ', $missed) : ''));
    }

    public const ERASED = 'Khách đã yêu cầu xóa';

    /** Khách đã yêu cầu xóa thì mọi danh sách, file Excel không còn người nhận, kể cả khi đơn còn đang giữ theo luật (StoreErasure). */
    public function toApi(): array
    {
        return ['code' => $this->code, 'source' => $this->source, 'created_at' => $this->created_at->toIso8601String(), 'status' => $this->status,
            'method' => $this->method, 'payment' => $this->payment, 'items' => $this->items, 'shipping_fee' => $this->shipping_fee,
            'total' => $this->total, 'receiver' => $this->erase_at ? ['name' => self::ERASED, 'phone' => '', 'address' => ''] : $this->only(['name', 'phone', 'address']), 'note' => $this->note,
            'points' => $this->points + $this->referral_points, 'points_used' => $this->points_used, 'reward' => $this->reward, 'coupon' => $this->reward['coupon'] ?? '', 'referral_points' => $this->referral_points,
            'zone' => $this->zone, 'carrier' => $this->carrier, 'tracking_code' => $this->tracking_code, 'cancel_reason' => $this->cancel_reason];
    }
}
