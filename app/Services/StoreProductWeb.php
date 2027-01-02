<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\StoreArticle;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mô tả và câu hỏi thường gặp viết riêng cho trang sản phẩm trên website. Mô tả của bộ 1 được nhiều shop đăng lên Shopee,
 * nên web dùng lại là trùng nội dung, Google khó xếp hạng. Chữ gõ theo cùng cách với bài viết (StoreArticle::blocks).
 */
class StoreProductWeb
{
    public const MAX_FAQS = 10;

    public const RULES = ['web_description' => 'sometimes|nullable|string|max:20000', 'faqs' => 'sometimes|list|max:'.self::MAX_FAQS,
        'faqs.*.q' => 'required|string|max:200', 'faqs.*.a' => 'required|string|max:2000'];

    /** Kiểm tra link ảnh trong mô tả, trả lại phần cần lưu. Gọi trước khi lưu giá và kho. */
    public static function clean(array $data): array
    {
        $out = [];
        if (array_key_exists('web_description', $data)) {
            try {
                $out['description'] = StoreArticle::cleanBody((string) $data['web_description']);
            } catch (ApiException $e) {
                throw ValidationException::withMessages(['web_description' => $e->getMessage()]);
            }
        }
        if (array_key_exists('faqs', $data)) {
            $out['faqs'] = json_encode(array_map(fn ($f) => ['q' => trim($f['q']), 'a' => trim($f['a'])], $data['faqs']), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        return $out;
    }

    /** $clean: kết quả của clean(). Mục không gửi thì giữ nguyên. */
    public static function save(string $product, array $clean): void
    {
        if ($clean) {
            $now = (array) DB::table('store_product_web')->where('product_id', $product)->first(['description', 'faqs']);
            DB::table('store_product_web')->upsert(['product_id' => $product] + $clean + $now + ['description' => '', 'faqs' => '[]'], ['product_id'], array_keys($clean));
        }
    }

    /** Cho form quản trị. $row: dòng đã đọc sẵn. */
    public static function form(?object $row): array
    {
        return ['description' => $row->description ?? '', 'faqs' => json_decode($row->faqs ?? '[]', true)];
    }

    /** Cho website. blocks trống thì web dùng description. */
    public static function toApi(string $product): array
    {
        $web = self::form(DB::table('store_product_web')->where('product_id', $product)->first());

        return ['blocks' => StoreArticle::blocks($web['description']), 'faqs' => $web['faqs']];
    }
}
