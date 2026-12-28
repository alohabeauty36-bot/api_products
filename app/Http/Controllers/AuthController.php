<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Http\Middleware\TokenAuth;
use App\Models\Account;
use App\Models\AppSetting;
use App\Models\Device;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Token;
use App\Services\LoginService;
use App\Services\Payment;
use App\Services\RequestSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class AuthController
{
    public function login(Request $request, LoginService $login): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'device_name' => 'nullable|string', 'app_version' => 'nullable|string', 'public_key' => 'nullable|string|max:300',
        ]);
        $key = (string) ($data['public_key'] ?? '');
        if ($key !== '' && ! RequestSignature::validKey($key)) {
            throw ApiException::invalid('App gửi khóa của máy không đúng. Cài lại app bản mới nhất rồi thử lại.');
        }
        // Ký được bằng khóa riêng thì khóa công khai gửi kèm mới đúng là của máy này
        RequestSignature::check($request, $key);
        $request->attributes->set('device', new Device(['device_id' => $data['device_id']]));       // cho nhật ký, kể cả khi bị từ chối
        $account = $login->check($request);
        $account->assertUsable();
        if ($account->isStaff()) {
            TokenAuth::checkStaff($account, $request, Token::APP);
        }

        [$token, $device] = DB::transaction(function () use ($account, $data) {
            // Khóa dòng tài khoản: hai máy đăng nhập cùng lúc không lách được giới hạn số máy
            Account::query()->whereKey($account->id)->lockForUpdate()->first();
            $device = $this->device($account, $data);
            $account->tokens()->where('device_id', $device->id)->delete();   // mỗi máy một phiên

            return [Token::issue($account, Token::APP, $device), $device];
        });

        return response()->json(['token' => $token] + $this->session($account, $device));
    }

    /** Tài khoản kèm cài đặt cho app; ghi lại máy này đã được gửi bộ cài đặt nào. */
    private function session(Account $account, ?Device $device): array
    {
        $config = AppSetting::forApp($account);
        if ($device && $device->config_version !== $config['version']) {
            $device->update(['config_version' => $config['version'], 'config_at' => now()]);
        }

        return ['account' => $account->toApi(), 'config' => $config, 'library' => Product::libraryVersion()] + (($pay = Payment::forAccount($account)) ? ['renew' => $pay] : []);
    }

    private function device(Account $account, array $data): Device
    {
        $device = $account->devices()->where('device_id', $data['device_id'])->first();
        if (! $device) {
            $max = $account->max_devices;
            if ($max !== null && $account->devices()->count() >= $max) {
                throw new ApiException(403, 'DEVICE_LIMIT',
                    "Tài khoản đã dùng đủ $max máy. Liên hệ ".Setting::contact().' để đổi máy.');
            }
            $device = $account->devices()->make(['device_id' => $data['device_id'], 'first_seen' => now()]);
        }
        $device->fill(['device_name' => mb_substr($data['device_name'] ?? '', 0, 100),
            'app_version' => mb_substr($data['app_version'] ?? '', 0, 20), 'public_key' => $data['public_key'] ?? '', 'last_seen' => now()])->save();

        return $device;
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->session($request->attributes->get('account'), $request->attributes->get('token')->device));
    }

    /** Luôn trả 204, kể cả khi phiên đã mất hay tài khoản bị khóa, để khách thoát ra được. */
    public function logout(Request $request): Response
    {
        if ($token = Token::find($request->bearerToken(), Token::APP)) {
            $request->attributes->set('account', $token->account);
            $request->attributes->set('device', $token->device);
            $token->delete();
        }

        return response()->noContent();
    }
}
