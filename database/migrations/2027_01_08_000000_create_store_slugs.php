<?php

use App\Services\StoreSlug;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Đường dẫn trên website của sản phẩm, danh mục, bài viết. Mục có sẵn được đặt theo mã sản phẩm, tên danh mục, tiêu đề bài. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_slugs', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 80)->unique();
            $t->string('kind', 10);                     // product | category | article
            $t->string('ref', 100);                     // mã sản phẩm, số danh mục, số bài viết
            $t->boolean('active')->default(true);       // false: địa chỉ cũ, web chuyển sang địa chỉ đang dùng
            $t->index(['kind', 'ref']);
        });
        foreach (DB::table('store_products')->orderBy('product_id')->pluck('product_id') as $id) {
            StoreSlug::save(StoreSlug::PRODUCT, $id, null, $id);
        }
        foreach (DB::table('store_categories')->orderBy('id')->pluck('name', 'id') as $id => $name) {
            StoreSlug::save(StoreSlug::CATEGORY, $id, null, $name);
        }
        foreach (DB::table('store_articles')->orderBy('id')->pluck('title', 'id') as $id => $title) {
            StoreSlug::save(StoreSlug::ARTICLE, $id, null, $title);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('store_slugs');
    }
};
