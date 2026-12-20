<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_settings', function (Blueprint $t) {
            $t->id();
            $t->string('scope', 40);                            // all | plan:vip | account:15
            $t->foreignId('account_id')->nullable()->constrained()->cascadeOnDelete();  // để xóa theo tài khoản
            $t->string('name', 50);
            $t->string('mode', 10);                             // free | preset | locked
            $t->text('value')->nullable();                      // JSON
            $t->unique(['scope', 'name']);
        });

        Schema::table('devices', function (Blueprint $t) {
            $t->string('config_version', 20)->default('');      // bộ cài đặt đã gửi lần gần nhất
            $t->dateTime('config_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('devices', fn (Blueprint $t) => $t->dropColumn(['config_version', 'config_at']));
        Schema::dropIfExists('app_settings');
    }
};
