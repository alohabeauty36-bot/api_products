<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Mục Thảo mộc trong sản phẩm trên Mini App: mỗi sản phẩm bán lẻ gắn vài bài Cỏ cây. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_articles', fn (Blueprint $t) => $t->string('plant', 40)->default('')->after('title'));      // tên cây ngắn, hiện trên thẻ ở trang sản phẩm

        Schema::create('store_product_articles', function (Blueprint $t) {
            $t->string('product_id', 100);
            $t->foreignId('article_id')->constrained('store_articles')->cascadeOnDelete();
            $t->unsignedInteger('position');
            $t->primary(['product_id', 'article_id']);
            $t->foreign('product_id')->references('product_id')->on('store_products')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_product_articles');
        Schema::table('store_articles', fn (Blueprint $t) => $t->dropColumn('plant'));
    }
};
