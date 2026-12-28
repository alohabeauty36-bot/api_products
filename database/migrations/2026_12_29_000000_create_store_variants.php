<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Bán lẻ: một sản phẩm bán theo nhiều phân loại (combo 1 hộp, 2 hộp...), mỗi loại một giá và tồn kho. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_products', fn (Blueprint $t) => $t->string('variant_name', 30)->default(''));     // tên nhóm phân loại, ví dụ Combo

        Schema::create('store_variants', function (Blueprint $t) {
            $t->id();
            $t->string('product_id', 100);
            $t->string('name', 40);
            $t->unsignedBigInteger('price');
            $t->unsignedBigInteger('sale_price')->nullable();   // hết hạn theo store_products.sale_until
            $t->unsignedInteger('stock');
            $t->unsignedInteger('position');
            $t->foreign('product_id')->references('product_id')->on('store_products')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_variants');
        Schema::table('store_products', fn (Blueprint $t) => $t->dropColumn('variant_name'));
    }
};
