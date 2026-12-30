<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Trang Tin tức trên Zalo Mini App: cỏ cây, bài thuốc dân gian, sức khỏe. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_articles', function (Blueprint $t) {
            $t->id();
            $t->string('topic', 10);                            // herb, remedy, health
            $t->string('title', 150);
            $t->string('summary', 300)->default('');
            $t->string('image', 500)->default('');              // ảnh bìa
            $t->mediumText('body');                                   // chữ thường, cách ghi tiêu đề, gạch đầu dòng, ảnh ở StoreArticle::blocks
            $t->string('source', 300)->default('');             // sách, bài viết hoặc người đã tham khảo
            $t->boolean('active')->default(false);
            $t->dateTime('published_at')->nullable();           // lần đầu đăng, trống là chưa đăng bao giờ
            $t->dateTimes();
            $t->index(['active', 'published_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_articles');
    }
};
