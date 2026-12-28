<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Phân loại hàng bán lẻ, ví dụ combo 1 hộp, 2 hộp. Sản phẩm có phân loại thì store_products.stock là tổng tồn kho các loại,
 * nên trừ, cộng kho phải qua take và restock. Luôn khóa store_products trước, store_variants sau để hai đơn không khóa chéo nhau.
 */
class StoreVariant extends Model
{
    public const MAX = 20;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['price' => 'integer', 'sale_price' => 'integer', 'stock' => 'integer', 'position' => 'integer'];

    /** Trừ kho khi đặt đơn. false là không đủ hàng; gọi trong transaction để bỏ được phần đã trừ. */
    public static function take(string $product, ?int $variant, int $quantity): bool
    {
        $from = fn ($query) => $query->where('stock', '>=', $quantity)->decrement('stock', $quantity) > 0;

        return $from(DB::table('store_products')->where('product_id', $product))
            && ($variant === null || $from(DB::table('store_variants')->where(['id' => $variant, 'product_id' => $product])));
    }

    /** Trả hàng về kho khi hủy đơn. false là loại khách đã mua nay không còn, nhân viên phải tự cộng kho. */
    public static function restock(string $product, ?int $variant, int $quantity): bool
    {
        if (! DB::table('store_products')->where('product_id', $product)->lockForUpdate()->exists()) {
            return true;        // đã thôi bán lẻ, không còn tồn kho để cộng
        }
        $variants = DB::table('store_variants')->where('product_id', $product);
        if ($variant === null ? $variants->exists() : ! $variants->where('id', $variant)->increment('stock', $quantity)) {
            return false;
        }
        DB::table('store_products')->where('product_id', $product)->increment('stock', $quantity);

        return true;
    }
}
