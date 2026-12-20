<?php

namespace App\Console\Commands;

use App\Services\AdminAccount;
use Illuminate\Console\Command;
use PDOException;

class CreateAdmin extends Command
{
    protected $signature = 'quan-tri:tao {username? : Tên đăng nhập, bỏ trống thì lệnh sẽ hỏi}';

    protected $description = 'Tạo tài khoản quản trị cao nhất, hoặc đặt lại mật khẩu nếu tên đã có';

    public function handle(): int
    {
        if (function_exists('sapi_windows_cp_set')) {
            sapi_windows_cp_set(65001);     // hiện đúng tiếng Việt trong cmd, PowerShell
        }
        try {
            return $this->create();
        } catch (PDOException $e) {
            report($e);
            $this->error(AdminAccount::databaseError($e));

            return self::FAILURE;
        }
    }

    private function create(): int
    {
        $username = AdminAccount::normalize($this->argument('username') ?? $this->ask('Tên đăng nhập'));
        $problem = AdminAccount::usernameProblem($username) ?: AdminAccount::takenProblem($username);
        if ($problem) {
            $this->error($problem);

            return self::FAILURE;
        }
        // Chỉ hỏi, không nhận mật khẩu qua tham số: tham số bị lưu trong lịch sử lệnh
        $password = (string) $this->secret('Mật khẩu, từ 10 ký tự (gõ sẽ không hiện chữ)');
        if ($problem = AdminAccount::passwordProblem($password)) {
            $this->error($problem);

            return self::FAILURE;
        }
        if ($password !== $this->secret('Gõ lại mật khẩu')) {
            $this->error('Hai lần gõ không giống nhau. Chạy lại lệnh.');

            return self::FAILURE;
        }
        $created = AdminAccount::save($username, $password);
        $this->info($created ? "Đã tạo tài khoản quản trị $username." : "Đã đặt lại mật khẩu cho $username.");
        $this->line('Đăng nhập ở trang /quan-tri.');

        return self::SUCCESS;
    }
}
