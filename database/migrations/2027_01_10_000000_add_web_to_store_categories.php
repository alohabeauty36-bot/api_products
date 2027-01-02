<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Nội dung viết cho trang danh mục trên website. Trống thì web tự ghi theo tên và hàng trong danh mục. */
return new class extends Migration
{
    private const COLUMNS = ['web_title', 'web_description', 'web_intro'];

    public function up(): void
    {
        Schema::table('store_categories', function (Blueprint $t) {
            $t->string('web_title', 60)->default('');
            $t->string('web_description', 200)->default('');
            $t->text('web_intro')->nullable();      // chữ chủ gõ, đổi thành khối như bài viết
        });
    }

    public function down(): void
    {
        Schema::table('store_categories', fn (Blueprint $t) => $t->dropColumn(self::COLUMNS));
    }
};
