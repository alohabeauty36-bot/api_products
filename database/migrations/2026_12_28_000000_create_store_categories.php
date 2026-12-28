<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Danh mục sản phẩm trên Zalo Mini App, chủ cửa hàng tự đặt. Tách khỏi products.product_line vì app Shopee dùng cột đó.
 * Hàng đang bán được xếp sẵn theo dòng sản phẩm, banner mở một loại hàng chuyển sang mã danh mục.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_categories', function (Blueprint $t) {
            $t->id();
            $t->string('name', 40)->collation('utf8mb4_bin')->unique();     // "Cá" khác "Cà"
            $t->integer('position')->default(1);
        });
        Schema::table('store_products', fn (Blueprint $t) => $t->foreignId('category_id')->nullable()->constrained('store_categories')->nullOnDelete());

        foreach (['Trà', 'Cà phê', 'Ngũ cốc', 'Khác'] as $i => $name) {
            $id = DB::table('store_categories')->insertGetId(['name' => $name, 'position' => $i + 1]);
            DB::table('store_products')->whereIn('product_id', DB::table('products')->where('product_line', $name)->select('id'))->update(['category_id' => $id]);
            DB::table('store_banners')->where(['link_type' => 'line', 'link_value' => $name])->update(['link_value' => (string) $id]);
        }
    }

    public function down(): void
    {
        foreach (DB::table('store_categories')->pluck('name', 'id') as $id => $name) {
            DB::table('store_banners')->where(['link_type' => 'line', 'link_value' => (string) $id])->update(['link_value' => $name]);
        }
        Schema::table('store_products', fn (Blueprint $t) => $t->dropConstrainedForeignId('category_id'));
        Schema::dropIfExists('store_categories');
    }
};
