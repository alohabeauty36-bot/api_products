<?php

use App\Services\Vault;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Cột chứa thông tin của khách, từ bản này lưu dạng mã hóa. */
    private const SEALED = ['accounts' => ['full_name', 'note'], 'devices' => ['device_name']];

    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $t) {
            $t->string('full_name', 900)->default('')->change();        // chuỗi mã hóa dài hơn chữ gốc
            $t->text('note')->nullable()->change();
            $t->string('totp_secret', 300)->nullable();                 // xác minh 2 bước, đã mã hóa
            $t->string('totp_pending', 300)->nullable();
            $t->unsignedBigInteger('totp_step')->default(0);            // mã đã dùng thì không dùng lại được
            $t->text('recovery_codes')->nullable();                     // mã băm
        });
        Schema::table('devices', function (Blueprint $t) {
            $t->string('device_name', 600)->default('')->change();
            $t->string('public_key', 300)->default('');                 // khóa công khai của máy, kiểm tra chữ ký
        });
        Schema::table('tokens', function (Blueprint $t) {
            $t->string('ip', 45)->default('');
            $t->string('agent', 200)->default('');
            $t->dateTime('last_used_at')->nullable();
        });
        Schema::create('ip_blocks', function (Blueprint $t) {
            $t->id();
            $t->string('ip', 45)->unique();
            $t->boolean('auto')->default(false);
            $t->string('reason', 200)->default('');
            $t->dateTime('until')->nullable();                          // null = tới khi bỏ chặn
            $t->dateTime('created_at');
        });
        Schema::create('request_nonces', function (Blueprint $t) {
            $t->char('nonce', 40)->primary();
            $t->dateTime('created_at')->index();
        });
        $this->convert(fn (string $v) => str_starts_with($v, Vault::PREFIX) ? $v : Vault::seal($v));
        // Phiên cũ không có chữ ký và không có hạn: đăng nhập lại một lần
        DB::table('tokens')->delete();
    }

    public function down(): void
    {
        $this->convert(fn (string $v) => Vault::open($v));
        Schema::dropIfExists('request_nonces');
        Schema::dropIfExists('ip_blocks');
        Schema::table('tokens', fn (Blueprint $t) => $t->dropColumn(['ip', 'agent', 'last_used_at']));
        Schema::table('devices', function (Blueprint $t) {
            $t->dropColumn('public_key');
            $t->string('device_name', 100)->default('')->change();
        });
        Schema::table('accounts', function (Blueprint $t) {
            $t->dropColumn(['totp_secret', 'totp_pending', 'totp_step', 'recovery_codes']);
            $t->string('full_name', 150)->default('')->change();
        });
    }

    private function convert(Closure $change): void
    {
        foreach (self::SEALED as $table => $columns) {
            DB::table($table)->orderBy('id')->each(fn ($row) => DB::table($table)->where('id', $row->id)
                ->update(array_map(fn ($c) => $change((string) $row->$c), array_combine($columns, $columns))));
        }
    }
};
