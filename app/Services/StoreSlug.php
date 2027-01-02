<?php

namespace App\Services;

use App\Models\StoreArticle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Đường dẫn một cấp trên website: tra-dinh-lang là trang /tra-dinh-lang.html. Sản phẩm, danh mục, bài viết dùng chung một bảng
 * nên không trùng nhau. Đổi đường dẫn thì dòng cũ giữ lại với active = false để web chuyển khách và Google sang địa chỉ mới.
 */
class StoreSlug
{
    public const PRODUCT = 'product';

    public const CATEGORY = 'category';

    public const ARTICLE = 'article';

    private const MAX = 80;

    /** Trang có sẵn của web. Khớp PAGES ở src/lib/utils/urls.ts bên web-tra-moc-tam. */
    private const PAGES = ['index', '404', 'san-pham', 'giam-gia', 'tim-kiem', 'tin-tuc', 'gio-hang', 'don-hang', 'xem-don-hang', 'dang-nhap', 'tai-khoan',
        'diem-va-qua', 'ma-giam-gia', 'vong-quay', 'yeu-thich', 'danh-gia-cua-toi', 'dia-chi-nhan-hang', 'gioi-thieu-ban-be'];

    private const OWNERS = [self::PRODUCT => 'một sản phẩm khác', self::CATEGORY => 'một danh mục', self::ARTICLE => 'một bài viết'];

    /** "Trà đinh lăng.html" thành "tra-dinh-lang". */
    public static function clean(string $text): string
    {
        $text = strtolower(Str::ascii(preg_replace('/\.html?$/i', '', trim($text))));

        return trim(substr(trim(preg_replace('/[^a-z0-9]+/', '-', $text), '-'), 0, self::MAX), '-');
    }

    /** @return array<string, string> mã => đường dẫn đang dùng */
    public static function all(string $kind): array
    {
        return once(fn () => DB::table('store_slugs')->where(['kind' => $kind, 'active' => true])->pluck('slug', 'ref')->all());
    }

    public static function of(string $kind, string|int $ref): string
    {
        return self::all($kind)[$ref] ?? self::clean((string) $ref);
    }

    /**
     * typed: null là không gửi, giữ đường dẫn đang có. Trống, hoặc mục chưa có đường dẫn, thì tự đặt theo text.
     * Gọi trong transaction cùng với việc lưu mục đó.
     */
    public static function save(string $kind, string|int $ref, ?string $typed, string $text, string $field = 'slug'): void
    {
        $now = DB::table('store_slugs')->where(['kind' => $kind, 'ref' => (string) $ref, 'active' => true])->value('slug');
        if ($typed === null && $now !== null) {
            return;
        }
        $slug = self::clean((string) $typed);
        if ($slug === '') {
            if (trim((string) $typed) !== '') {
                throw ValidationException::withMessages([$field => 'Đường dẫn phải có chữ hoặc số, ví dụ tra-dinh-lang.']);
            }
            $slug = self::free($kind, $ref, self::clean($text) ?: "$kind-$ref");
        } elseif ($problem = self::problem($kind, $ref, $slug)) {
            throw ValidationException::withMessages([$field => $problem]);
        }
        if ($slug === $now) {
            return;
        }
        $mine = DB::table('store_slugs')->where(['kind' => $kind, 'ref' => (string) $ref]);
        $mine->clone()->update(['active' => false]);
        DB::table('store_slugs')->where('slug', $slug)->delete();       // đường dẫn cũ của chính mục này, hoặc của mục khác đã đổi đi
        DB::table('store_slugs')->insert(['slug' => $slug, 'kind' => $kind, 'ref' => (string) $ref, 'active' => true]);
        Once::flush();
    }

    public static function forget(string $kind, string|int $ref): void
    {
        DB::table('store_slugs')->where(['kind' => $kind, 'ref' => (string) $ref])->delete();
        Once::flush();
    }

    /** Địa chỉ cũ và địa chỉ đang dùng, để web chuyển hướng. Gồm cả mã sản phẩm, vì đơn hàng và đánh giá chỉ có mã. */
    public static function moved(): array
    {
        $rows = DB::table('store_slugs')->orderBy('id')->get();
        $now = $rows->where('active', true);
        $to = $now->keyBy(fn ($r) => "$r->kind|$r->ref");
        $moved = $rows->where('active', false)->mapWithKeys(fn ($r) => [$r->slug => $to["$r->kind|$r->ref"]?->slug ?? null])
            ->union($now->where('kind', self::PRODUCT)->mapWithKeys(fn ($r) => [self::clean($r->ref) => $r->slug]));
        $used = $now->pluck('slug')->flip();

        return $moved->filter(fn ($slug, $from) => $slug !== null && ! isset($used[$from]))->map(fn ($slug, $from) => ['from' => (string) $from, 'to' => $slug])->values()->all();
    }

    private static function problem(string $kind, string|int $ref, string $slug): ?string
    {
        $pages = [...self::PAGES, ...array_map(self::clean(...), array_values(StoreArticle::TOPICS))];
        if (in_array($slug, $pages, true) || preg_match('/^chinh-sach-|-trang-\d+$/', $slug)) {
            return "Đường dẫn $slug là trang có sẵn của website. Thêm vài chữ cho khác, ví dụ $slug-tra-moc-tam.";
        }
        $taken = DB::table('store_slugs')->where(['slug' => $slug, 'active' => true])->whereNot(fn ($q) => $q->where(['kind' => $kind, 'ref' => (string) $ref]))->value('kind');
        // Mã của sản phẩm khác cũng là một địa chỉ của sản phẩm đó
        $taken ??= DB::table('store_products')->where('product_id', $slug)->when($kind === self::PRODUCT, fn ($q) => $q->where('product_id', '<>', $ref))->exists() ? self::PRODUCT : null;

        return $taken ? "Đường dẫn $slug đang dùng cho ".self::OWNERS[$taken].'. Đặt đường dẫn khác.' : null;
    }

    /** Thêm số vào sau tới khi không trùng. */
    private static function free(string $kind, string|int $ref, string $base): string
    {
        $busy = fn (string $slug) => self::problem($kind, $ref, $slug)
            || DB::table('store_slugs')->where('slug', $slug)->whereNot(fn ($q) => $q->where(['kind' => $kind, 'ref' => (string) $ref]))->exists();      // địa chỉ cũ của mục khác vẫn đang chuyển hướng
        for ($n = 1, $slug = $base; $busy($slug); $slug = $base.'-'.++$n);

        return $slug;
    }
}
