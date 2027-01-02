<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Nội dung viết riêng cho website của từng sản phẩm. Bảng riêng để thôi bán lẻ rồi bán lại vẫn còn. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_product_web', function (Blueprint $t) {
            $t->string('product_id', 100)->primary();
            $t->mediumText('description');      // chữ chủ gõ, trống thì web dùng mô tả của bộ 1
            $t->mediumText('faqs');             // JSON [{"q", "a"}], không dùng cột json vì MySQL tự đổi thứ tự khóa
            $t->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_product_web');
    }
};
