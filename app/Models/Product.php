<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class Product extends Model
{
    public const TEXT_FIELDS = ['ingredients', 'pack_spec', 'weight', 'size', 'sku', 'brand', 'origin', 'shelf_life',
        'maker_name', 'maker_address', 'product_line', 'category'];

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $attributes = ['active' => true, 'retail_only' => false, 'drive_folder_id' => '', 'drive_error' => ''];

    protected $casts = ['active' => 'boolean', 'retail_only' => 'boolean', 'price' => 'integer', 'stock' => 'integer',
        'drive_synced_at' => 'datetime'];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    public function contents(): HasMany
    {
        return $this->hasMany(ProductContent::class)->orderBy('position');
    }

    public function media(): HasMany
    {
        return $this->hasMany(ProductMedia::class)->orderBy('position')->orderBy('id');
    }

    /** Phân loại hàng khi bán lẻ, trống là bán một loại. */
    public function variants(): HasMany
    {
        return $this->hasMany(StoreVariant::class)->orderBy('position');
    }

    /** Sản phẩm gửi được cho app Shopee: đang bán, có tên, mô tả, và không phải hàng chỉ bán lẻ. */
    public function scopeReady(Builder $q): void
    {
        $q->listed()->where('retail_only', false);
    }

    /** Đang bán và đợt đang dùng có tên, mô tả. */
    public function scopeListed(Builder $q): void
    {
        $q->where('active', true)->whereHas('contents',
            fn (Builder $c) => $c->whereColumn('product_contents.batch_id', 'products.batch_id'));
    }

    /** Sản phẩm người mua thấy trên Zalo Mini App: có tên, mô tả và đã có giá bán lẻ. */
    public function scopeRetail(Builder $q): void
    {
        $q->listed()->join('store_products', 'store_products.product_id', '=', 'products.id');
    }

    /**
     * Phiên bản kho app khách thấy: đổi khi thêm, ẩn, sửa sản phẩm, đổi đợt, thay tên hay ảnh.
     * App so với lần đồng bộ trước để báo "Kho có sản phẩm mới" (docs/API.md mục 2, library).
     */
    public static function libraryVersion(): array
    {
        $products = self::query()->ready()->orderBy('id')->get(['id', 'batch_id', 'updated_at']);
        $ids = $products->pluck('id');
        $sig = fn (string $table, string $sum) => DB::table($table)->whereIn('product_id', $ids)
            ->selectRaw("count(*) as n, coalesce(sum($sum), 0) as s")->get()->first();     // first() thêm LIMIT 1, MariaDB đọc chậm hơn
        $contents = $sig('product_contents', 'id');
        // Tính theo file chứ không theo id: mỗi lần đọc lại Drive các dòng ảnh được tạo lại với id mới
        $media = $sig('product_media', "crc32(concat_ws('|', product_id, kind, vip, media_key))");
        $text = $products->map(fn ($p) => "$p->id|$p->batch_id|".$p->updated_at?->timestamp)->implode(',')
            ."#$contents->n.$contents->s#$media->n.$media->s";

        return ['version' => substr(hash('sha256', $text), 0, 16), 'count' => $products->count()];
    }

    /** Nạp tên, mô tả của riêng đợt đang dùng, đủ cho currentContents(), không kéo theo các đợt cũ. */
    public function scopeWithCurrentContents(Builder $q): void
    {
        $q->with(['contents' => fn (HasMany $c) => $c->select('product_contents.*')->join('products', fn ($p) => $p
            ->on('products.id', 'product_contents.product_id')->on('products.batch_id', 'product_contents.batch_id'))]);
    }

    /** {covers,images,videos}_count: ảnh thường; vip_{...}_count: ảnh kho VIP. */
    public function scopeWithMediaCounts(Builder $q): void
    {
        foreach ([false => '', true => 'vip_'] as $vip => $prefix) {
            $q->withCount(array_combine(
                array_map(fn ($k) => "media as $prefix{$k}_count", array_keys(ProductMedia::KINDS)),
                array_map(fn ($kind) => fn (Builder $m) => $m->where('kind', $kind)->where('vip', (bool) $vip), ProductMedia::KINDS)));
        }
    }

    /** Khách nhận ảnh kho VIP: gói cho phép và app đủ mới để tải qua máy chủ. */
    public static function seesVip(Account $account): bool
    {
        $app = (string) request()->header('X-App-Version');

        return ($account->plan()['vip_media'] ?? false) && $app !== '' && version_compare($app, config('shoppe.vip_app_version'), '>=');
    }

    public function currentContents(): Collection
    {
        return $this->contents->where('batch_id', $this->batch_id)->values();
    }

    /** Một dòng của GET /products, đã cắt theo gói của tài khoản. */
    public function toApi(Account $account): array
    {
        $plan = $account->plan();
        $contents = $this->currentContents();
        if (! $plan['multi_content'] && $contents->count() > 1) {
            // Mỗi khách một bộ, cố định theo tài khoản: các shop gói Thường không cùng một tên
            $contents = collect([$contents[self::pick($account, $this->id) % $contents->count()]]);
        }
        $counts = self::cut($plan, $this->covers_count, $this->images_count, $this->videos_count);
        if (self::seesVip($account)) {
            foreach ($counts as $key => $n) {
                $counts[$key] = $n + $this->{"vip_{$key}_count"};
            }
        }
        $out = [
            'id' => $this->id,
            'batch' => ['id' => $this->batch_id, 'name' => $this->batch->name],
            'contents' => $contents->map->only(['name', 'description'])->all(),
            'media_counts' => $counts,
            'price' => $this->price,
            'stock' => $this->stock,
        ];
        foreach (self::TEXT_FIELDS as $field) {
            $out[$field] = (string) $this->$field;
        }

        return $out;
    }

    /** GET /products/{id}/media: chỉ gửi đúng số link mà gói được dùng. */
    public function mediaToApi(Account $account): array
    {
        [$vip, $normal] = $this->media->partition('vip', true);
        $vip = self::seesVip($account) ? $vip : collect();
        $byKind = $normal->groupBy('kind');
        $cut = self::cut($account->plan(), ...array_map(
            fn ($kind) => $byKind->get($kind, collect())->count(), array_values(ProductMedia::KINDS)));
        $out = [];
        foreach (ProductMedia::KINDS as $key => $kind) {
            $list = $byKind->get($kind, collect());
            if ($cut[$key] < $list->count()) {
                // Gói bị cắt: mỗi khách nhận một tập khác nhau, cố định theo tài khoản (gọi lại không gom thêm được).
                // Xếp theo mã băm của từng file nên thêm, bớt ảnh trên kho chỉ đổi vài ảnh của khách
                $list = $list->sortBy(fn ($m) => self::pick($account, "$this->id|$m->media_key"))->take($cut[$key]);
            }
            $out[$key] = $list->map(fn ($m) => ['id' => $m->media_key, 'name' => $m->name, 'url' => $m->url])->values()->all();
            // File riêng tư: app tải qua máy chủ bằng lượt gọi có chữ ký, url là đường dẫn sau phần /v1
            foreach ($vip->where('kind', $kind) as $m) {
                $out[$key][] = ['id' => $m->media_key, 'name' => $m->name, 'private' => true,
                    'url' => "/products/$this->id/media/".rawurlencode($m->media_key).'/file'];
            }
        }

        return $out;
    }

    /** Số cố định cho một tài khoản và một khóa: cùng khách cùng kết quả, khác khách thì khác. */
    private static function pick(Account $account, string $key): int
    {
        return (int) hexdec(substr(hash('sha256', "$account->id|$key"), 0, 7));
    }

    /** Số ảnh, video tài khoản được thấy. max_images tính cả ảnh đại diện. */
    private static function cut(array $plan, int $covers, int $images, int $videos): array
    {
        if ($plan['max_images'] !== null) {
            $covers = min(1, $covers);
            $images = min($plan['max_images'] - $covers, $images);
        }

        return ['covers' => $covers, 'images' => $images,
            'videos' => $plan['max_videos'] === null ? $videos : min($plan['max_videos'], $videos)];
    }

    /** Những thứ còn thiếu để khách đăng được, hiện ở trang quản trị. */
    public function problems(): array
    {
        $need = config('shoppe.gallery_need');
        $contents = $this->currentContents();
        $out = [];
        if ($this->batch_id === null) {
            $out[] = 'Chưa chọn đợt nội dung';
        } elseif ($contents->isEmpty()) {
            $out[] = 'Đợt đang dùng chưa có tên, mô tả';
        }
        foreach ($contents as $i => $c) {
            if ($error = $this->contentProblem($c->name, $c->description)) {
                $out[] = 'Bộ '.($i + 1).": $error";
            }
        }
        if (! $this->covers_count) {
            $out[] = 'Chưa có ảnh đại diện';
        }
        if ($this->images_count < $need) {
            $out[] = "Có {$this->images_count} ảnh sản phẩm, cần ít nhất $need";
        }
        if ($this->drive_error !== '') {
            $out[] = $this->drive_error;
        }

        return $out;
    }

    /** Kiểm tra độ dài như app: tên, và mô tả cộng thành phần, quy cách. */
    public function contentProblem(string $name, string $description): string
    {
        $nameMax = config('shoppe.name_max');
        $descMax = config('shoppe.description_max');
        if (($n = self::longest($name)) > $nameMax) {
            return "tên dài $n ký tự, tối đa $nameMax";
        }
        $extra = array_filter([
            trim((string) $this->ingredients) === '' ? '' : 'Thành phần: '.trim($this->ingredients),
            trim((string) $this->pack_spec) === '' ? '' : 'Quy cách: '.trim($this->pack_spec)]);
        $full = implode("\n\n", array_filter([trim($description), implode("\n", $extra)]));
        if (($n = self::longest($full)) > $descMax) {
            return "mô tả cộng thành phần, quy cách dài $n ký tự, tối đa ".number_format($descMax, 0, ',', '.');
        }

        return '';
    }

    /** Mẫu {a|b} lấy cách viết đầu tiên, cho nơi hiện thẳng tên, mô tả. */
    public static function firstVariant(string $text): string
    {
        do {
            $text = preg_replace('/\{([^{}|]*)\|[^{}]*\}/u', '$1', $text, -1, $count);
        } while ($count);

        return $text;
    }

    /** Độ dài cách viết dài nhất của mẫu {a|b} (xem app_shoppe/variants.py). */
    public static function longest(string $text): int
    {
        $text = str_replace("\r\n", "\n", $text);
        do {
            $text = preg_replace_callback('/\{([^{}]*\|[^{}]*)\}/u', fn ($m) => collect(explode('|', $m[1]))
                ->sortByDesc(fn (string $v) => mb_strlen($v))->first(), $text, -1, $count);
        } while ($count);

        return mb_strlen($text);
    }
}
