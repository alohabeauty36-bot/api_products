<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Bán lẻ: đánh giá sao và bình luận của khách đã nhận hàng. Mỗi khách một đánh giá cho mỗi sản phẩm. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_reviews', function (Blueprint $t) {
            $t->id();
            $t->string('product_id', 100);
            $t->string('buyer', 64)->index();                   // mã người dùng Zalo, không gửi ra Mini App
            $t->foreignId('order_id')->constrained('store_orders')->cascadeOnDelete();     // đơn đã giao có món này
            $t->unsignedTinyInteger('stars');
            $t->string('comment', 500)->default('');
            $t->string('name', 20)->default('');                // tên đã che, ví dụ L***n; trống là khách ẩn tên
            $t->string('variant', 40)->default('');             // loại đã mua, ví dụ 2 Hộp
            $t->dateTime('hidden_at')->nullable();              // cửa hàng ẩn vì vi phạm, phải có lý do
            $t->string('hidden_by', 100)->default('');
            $t->string('hidden_reason', 200)->default('');      // khách viết đánh giá thấy
            $t->dateTimes();
            $t->unique(['product_id', 'buyer']);
            $t->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_reviews');
    }
};
