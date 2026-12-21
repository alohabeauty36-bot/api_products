<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Shop Shopee khách đã dùng để đăng: máy chủ đếm số shop theo gói, không tin số đếm của app
        Schema::create('shops', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained()->cascadeOnDelete();
            $t->string('shop_key', 40)->collation('utf8mb4_bin');      // mã người dùng Shopee của shop
            $t->string('name', 600)->default('');                      // tên profile trong app, đã mã hóa
            $t->foreignId('device_id')->nullable()->constrained()->nullOnDelete();   // máy dùng gần nhất
            $t->dateTime('first_seen');
            $t->dateTime('last_seen');
            $t->unique(['account_id', 'shop_key']);
        });

        // App báo lại từng lượt đăng. Không khóa ngoại tới sản phẩm: xóa sản phẩm vẫn giữ được thống kê
        Schema::create('posts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained()->cascadeOnDelete();
            $t->foreignId('device_id')->nullable()->constrained()->nullOnDelete();
            $t->string('ref', 40);                                      // mã lượt trên máy khách, gửi lại không bị trùng
            $t->string('shop_key', 40)->collation('utf8mb4_bin')->default('');
            $t->string('product_id', 100)->nullable();                  // mã sản phẩm kho, null = sản phẩm khách tự thêm
            $t->string('product_name', 500)->default('');
            $t->string('status', 10);                                   // posted | exists | failed
            $t->string('message', 300)->default('');
            $t->dateTime('posted_at')->index();
            $t->unique(['account_id', 'device_id', 'ref']);
            $t->index(['account_id', 'id']);
            $t->index(['product_id', 'posted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('posts');
        Schema::dropIfExists('shops');
    }
};
