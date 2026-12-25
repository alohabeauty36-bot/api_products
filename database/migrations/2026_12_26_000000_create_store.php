<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Bán lẻ qua Zalo Mini App. Giá, tồn kho để riêng khỏi bảng products: đơn trừ kho thì app của khách không báo "Kho có sản phẩm mới". */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_products', function (Blueprint $t) {
            $t->string('product_id', 100)->primary();
            $t->unsignedBigInteger('price');
            $t->unsignedInteger('stock');
            $t->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
        });

        Schema::create('store_orders', function (Blueprint $t) {
            $t->id();
            $t->string('buyer', 64);                            // mã người dùng Zalo, riêng cho Zalo App này
            $t->string('ref', 64);                              // mã Mini App tạo, gửi lại không thành hai đơn
            $t->string('status', 10)->default('new')->index();
            $t->string('method', 10);                           // cod | bank
            $t->string('payment', 10)->default('unpaid');
            $t->json('items');                                  // chép tên, giá lúc đặt
            $t->unsignedBigInteger('shipping_fee');
            $t->unsignedBigInteger('total');
            $t->text('name');                                   // các cột của người nhận mã hóa bằng Vault
            $t->text('phone');
            $t->text('address');
            $t->text('note');
            $t->string('zalo_order_id', 100)->default('');      // Zalo báo khi khách xong bước chọn thanh toán
            $t->dateTimes();
            $t->unique(['buyer', 'ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_orders');
        Schema::dropIfExists('store_products');
    }
};
