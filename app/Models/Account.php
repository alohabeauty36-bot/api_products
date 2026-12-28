<?php

namespace App\Models;

use App\Casts\Sealed;
use App\Exceptions\ApiException;
use App\Services\Payment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Account extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['password_hash', 'totp_secret', 'totp_pending', 'recovery_codes'];

    protected $attributes = ['full_name' => '', 'plan' => 'standard', 'locked' => false, 'note' => ''];

    protected $casts = ['max_shops' => 'integer', 'max_devices' => 'integer', 'locked' => 'boolean',
        'expires_at' => 'datetime', 'full_name' => Sealed::class, 'note' => Sealed::class,
        'totp_secret' => Sealed::class, 'totp_pending' => Sealed::class, 'recovery_codes' => 'array',
        'permissions' => 'array'];

    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    public function shops(): HasMany
    {
        return $this->hasMany(Shop::class)->orderBy('first_seen')->orderBy('id');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(Token::class);
    }

    public function plan(): array
    {
        return Plan::get($this->plan);
    }

    public function isAdmin(): bool
    {
        return $this->plan === 'admin';
    }

    /** Tài khoản nhân viên: vào trang quản trị nhưng chỉ làm được các việc trong permissions (config/admin_access.php). */
    public function isStaff(): bool
    {
        return $this->isAdmin() && $this->permissions !== null;
    }

    public function expired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** Khóa hoặc hết hạn thì ngắt quyền. */
    public function assertUsable(): void
    {
        if ($this->locked) {
            throw new ApiException(403, 'ACCOUNT_LOCKED', "Tài khoản đang bị khóa. Liên hệ ".Setting::contact().'.');
        }
        if ($this->expired()) {
            // Đã bật tự gia hạn: khách đang ở trang đăng nhập vẫn đọc được cách chuyển khoản
            $pay = Payment::forAccount($this);
            $self = $pay ? ' Tự gia hạn: chuyển '.number_format($pay['prices'][0]['amount'], 0, ',', '.')."đ ({$pay['prices'][0]['months']} tháng) "
                ."tới {$pay['bank']} {$pay['account_no']} {$pay['account_name']}, nội dung {$pay['code']}, rồi đăng nhập lại sau ít phút. Hoặc liên hệ "
                : ' Liên hệ ';
            throw new ApiException(403, 'ACCOUNT_EXPIRED',
                'Tài khoản đã hết hạn từ '.$this->expires_at->format('d/m/Y').'.'.$self.Setting::contact().' để gia hạn.');
        }
    }

    /** Phần "account" trong docs/API.md. */
    public function toApi(): array
    {
        $plan = $this->plan();

        return [
            'id' => (string) $this->id,
            'username' => $this->username,
            'full_name' => $this->full_name,
            'plan' => $this->plan,
            'plan_name' => $plan['name'],
            'expires_at' => $this->expires_at?->toIso8601String(),
            'offline_hours' => Plan::offlineHours(),
            'limits' => [
                'max_shops' => $this->max_shops,
                'max_images' => $plan['max_images'],
                'max_videos' => $plan['max_videos'],
                'multi_content' => $plan['multi_content'],
            ],
        ];
    }
}
