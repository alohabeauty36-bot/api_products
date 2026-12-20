<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Models\Account;
use App\Models\AppSetting;
use App\Models\Plan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Cài đặt app của khách: cho mọi khách, theo gói hoặc riêng một tài khoản. */
class AppSettingController
{
    public function show(Request $request): JsonResponse
    {
        return $this->reply(...$this->scope((string) $request->query('scope', AppSetting::ALL)));
    }

    public function update(Request $request): JsonResponse
    {
        [$scope, $account] = $this->scope((string) $request->input('scope'));
        $items = $request->input('items');
        if (! is_array($items)) {
            throw ApiException::invalid('Dữ liệu gửi lên thiếu danh sách cài đặt. Tải lại trang rồi thử lại.');
        }
        AppSetting::replace($scope, $account?->id, $items);

        return $this->reply($scope, $account);
    }

    private function reply(string $scope, ?Account $account): JsonResponse
    {
        $layers = AppSetting::layers();
        $above = match (true) {
            $account !== null => AppSetting::scopes($account->plan),
            $scope !== AppSetting::ALL => [AppSetting::ALL],
            default => [],
        };
        $own = $layers->get($scope, []);
        $inherited = AppSetting::merge($layers, $above);
        $groups = [];
        foreach (config('app_settings') as $title => $items) {
            $groups[] = ['title' => $title, 'items' => collect($items)->map(fn (array $spec, string $name) => ['name' => $name,
                'options' => isset($spec['options']) ? collect($spec['options'])->map(fn ($text, $key) => [(string) $key, $text])->values() : null,
                'own' => $own[$name] ?? null, 'inherited' => $inherited[$name] ?? null] + $spec)->values()];
        }

        return response()->json(['scope' => $scope, 'account' => $account?->only(['id', 'username', 'plan']), 'groups' => $groups,
            'custom_accounts' => $this->customAccounts($layers)]);
    }

    /** Các tài khoản có cài đặt riêng, để người quản trị nhớ ai đang khác cài đặt chung. */
    private function customAccounts($layers): array
    {
        $counts = $layers->filter(fn ($_, $scope) => str_starts_with($scope, 'account:'))
            ->mapWithKeys(fn ($items, $scope) => [(int) substr($scope, 8) => count($items)]);

        return Account::query()->whereKey($counts->keys())->orderBy('username')->get(['id', 'username'])
            ->map(fn (Account $a) => ['id' => $a->id, 'username' => $a->username, 'count' => $counts[$a->id]])->all();
    }

    /** @return array{string, ?Account} */
    private function scope(string $scope): array
    {
        if ($scope === AppSetting::ALL || (str_starts_with($scope, 'plan:') && isset(Plan::all()[substr($scope, 5)]))) {
            return [$scope, null];
        }
        if (preg_match('/^account:([1-9]\d*)$/', $scope, $m) && $account = Account::query()->find($m[1])) {
            return [$scope, $account];
        }
        throw ApiException::notFound('Không tìm thấy gói hoặc tài khoản này. Có thể tài khoản đã bị xóa.');
    }
}
