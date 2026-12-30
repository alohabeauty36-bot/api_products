<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Models\Account;
use App\Models\Device;
use App\Models\Plan;
use App\Models\Shop;
use App\Services\AdminAccount;
use App\Services\Payment;
use App\Services\Renewal;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AccountController
{
    private const PER_PAGE = 50;

    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));
        $page = Account::query()->withCount(['devices', 'shops'])
            ->when($q !== '', fn ($query) => $query->whereKey($this->search($q)))
            ->when($request->query('status'), fn ($query, $status) => match ($status) {
                'locked' => $query->where('locked', true),
                'expired' => $query->where('expires_at', '<=', now()),
                'soon' => $query->whereBetween('expires_at', [now(), now()->addDays(7)]),
                default => $query,
            })
            // Sắp hết hạn, đã hết hạn: ai gần ngày nhất lên trước
            ->when(in_array($request->query('status'), ['soon', 'expired'], true),
                fn ($query) => $query->orderBy('expires_at', $request->query('status') === 'soon' ? 'asc' : 'desc'))
            ->orderByDesc('id')->paginate(self::PER_PAGE);

        return response()->json(['page' => $page->currentPage(), 'total_pages' => $page->lastPage(),
            'total' => $page->total(), 'counts' => $this->counts(),
            'items' => collect($page->items())->map(self::toApi(...))->all()]);
    }

    /** Họ tên, ghi chú lưu dạng mã hóa nên phải giải mã rồi mới tìm. */
    private function search(string $q): array
    {
        $q = mb_strtolower($q);

        return Account::query()->get(['id', 'username', 'full_name', 'note'])
            ->filter(fn (Account $a) => str_contains(mb_strtolower("$a->username\n$a->full_name\n$a->note"), $q))->modelKeys();
    }

    /** Số tài khoản theo từng trạng thái, hiện trên các tab lọc và trang Tổng quan. */
    private function counts(): array
    {
        return array_map(intval(...), (array) Account::query()->toBase()->selectRaw("count(*) as total,
            sum(plan <> 'admin' and locked = 0 and (expires_at is null or expires_at > ?)) as active,
            sum(expires_at between ? and ?) as soon, sum(expires_at <= ?) as expired, sum(locked) as locked",
            [now(), now(), now()->addDays(7), now()])->first());
    }

    public function show(Account $account): JsonResponse
    {
        // Số lượt đã đăng của mọi shop trong một truy vấn
        $posted = $account->posts()->where('status', 'posted')->selectRaw('shop_key, count(*) as n')->groupBy('shop_key')->pluck('n', 'shop_key');

        return response()->json(self::toApi($account->loadCount(['devices', 'shops'])) + [
            'devices' => $account->devices()->orderBy('id')->get()->map(fn (Device $d) => [
                'id' => $d->id, 'code' => $d->shortCode(), 'name' => $d->device_name, 'app_version' => $d->app_version,
                'first_seen' => $d->first_seen->toIso8601String(), 'last_seen' => $d->last_seen->toIso8601String()]),
            // Gói N shop thì N shop dùng trước được đăng, các shop sau bị chặn tới khi xóa bớt
            'shops' => $account->shops()->with('device')->get()->values()->map(fn (Shop $s, int $i) => $s->toApi() + [
                'id' => $s->id, 'device' => $s->device?->shortCode() ?? '', 'allowed' => $account->max_shops === null || $i < $account->max_shops,
                'posted' => (int) ($posted[$s->shop_key] ?? 0)]),
            'renewals' => DB::table('renewals')->where('account_id', $account->id)->orderByDesc('id')->limit(50)->get()
                ->map(fn ($r) => ['id' => $r->id, 'reverted' => $r->reverted_at !== null, 'months' => $r->months, 'amount' => (int) $r->amount, 'source' => $r->source, 'note' => $r->note, 'by' => $r->by,
                    'expires_after' => Carbon::parse($r->expires_after)->toIso8601String(), 'at' => Carbon::parse($r->created_at)->toIso8601String()]),
            'pay' => Payment::forAccount($account),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->merge(['username' => AdminAccount::normalize($request->input('username'))]);
        $data = $this->validated($request, null);
        if ($data['plan'] === 'admin') {
            self::confirmOwner($request);
        }
        $plan = Plan::get($data['plan']);
        $account = new Account(array_merge(
            ['max_shops' => $plan['max_shops'], 'max_devices' => $plan['max_devices']], $this->columns($data)));
        $this->normalize($account)->save();

        return response()->json(self::toApi($account->loadCount(['devices', 'shops'])), 201);
    }

    public function update(Request $request, Account $account): JsonResponse
    {
        if ($request->has('username')) {
            $request->merge(['username' => AdminAccount::normalize($request->input('username'))]);
        }
        $data = $this->validated($request, $account);
        if ($account->is($request->attributes->get('account'))
            && (($data['locked'] ?? false) || ($data['plan'] ?? 'admin') !== 'admin' || isset($data['permissions']))) {
            throw ApiException::invalid('Không thể khóa, đổi gói hoặc bớt quyền tài khoản bạn đang dùng.');
        }
        if (self::raisesAdmin($account, $data)) {
            self::confirmOwner($request);
        }
        // Đổi gói mà không nói rõ số shop, số máy thì lấy mức của gói mới
        if (isset($data['plan']) && $data['plan'] !== $account->plan) {
            $plan = Plan::get($data['plan']);
            $data += ['max_shops' => $plan['max_shops'], 'max_devices' => $plan['max_devices']];
        }
        DB::transaction(function () use ($account, $data) {
            $this->normalize($account->fill($this->columns($data)))->save();
            if (isset($data['password'])) {
                $account->tokens()->delete();       // đổi mật khẩu thì mọi máy phải đăng nhập lại
            }
        });

        return response()->json(self::toApi($account->loadCount(['devices', 'shops'])));
    }

    /** Lần sửa này cho ai đó đường vào trang quản trị: đặt mật khẩu cho tài khoản quản trị, nâng lên quản trị, đổi quyền nhân viên. */
    private static function raisesAdmin(Account $account, array $data): bool
    {
        if (($data['plan'] ?? $account->plan) !== 'admin') {
            return false;
        }
        $sorted = fn (?array $list) => $list === null ? null : collect($list)->sort()->values()->all();

        return ! $account->isAdmin() || isset($data['password'])
            || (array_key_exists('permissions', $data) && $sorted($data['permissions']) !== $sorted($account->permissions));
    }

    /** Chiếm được phiên của chủ thôi thì không tự tạo được đường vào khác, rồi dùng nó qua bước gõ lại mật khẩu lúc sao lưu. */
    private static function confirmOwner(Request $request): void
    {
        $data = $request->validate(['confirm_password' => 'required|string|max:200', 'otp' => 'nullable|string|max:20'],
            ['confirm_password.required' => 'Gõ mật khẩu bạn đang dùng để đăng nhập trang này. Không thấy ô đó thì tải lại trang.'], ['confirm_password' => 'mật khẩu của bạn']);
        SessionController::confirmPassword($request, $data['confirm_password'], (string) ($data['otp'] ?? ''));
    }

    /** Gia hạn thêm số tháng, tính từ ngày hết hạn cũ; đã hết hạn thì tính từ hôm nay. Ghi lại số tiền để tính doanh thu. */
    public function renew(Request $request, Account $account): JsonResponse
    {
        $data = $request->validate(['months' => 'required|integer|min:1|max:60', 'amount' => 'nullable|integer|min:0|max:1000000000',
            'note' => 'nullable|string|max:300']);
        $amount = $data['amount'] ?? Payment::price($account, (int) $data['months']) ?? 0;
        Renewal::apply($account, (int) $data['months'], (int) $amount, 'admin', (string) ($data['note'] ?? ''),
            by: (string) $request->attributes->get('account')->username);

        return response()->json(self::toApi($account->loadCount(['devices', 'shops'])));
    }

    /** Hủy lần gia hạn gần nhất khi bấm nhầm: trả lại ngày hết hạn cũ, bỏ khỏi doanh thu, khoản chuyển khoản về lại Cần xử lý. */
    public function undoRenewal(Request $request, Account $account, int $renewal): JsonResponse
    {
        Renewal::undo($account, $renewal, (string) $request->attributes->get('account')->username);

        return response()->json(self::toApi($account->refresh()->loadCount(['devices', 'shops'])));
    }

    public function destroy(Request $request, Account $account): Response
    {
        if ($account->is($request->attributes->get('account'))) {
            throw ApiException::invalid('Không thể xóa tài khoản bạn đang dùng.');
        }
        $account->delete();

        return response()->noContent();
    }

    /** Xóa máy cũ để khách dùng máy mới. Phiên trên máy đó mất theo. */
    public function removeDevice(Account $account, int $device): Response
    {
        $account->devices()->findOrFail($device)->delete();

        return response()->noContent();
    }

    /** Xóa shop khách không dùng nữa để khách đăng được shop khác. Lượt đăng cũ vẫn giữ trong thống kê. */
    public function removeShop(Account $account, int $shop): Response
    {
        $account->shops()->findOrFail($shop)->delete();

        return response()->noContent();
    }

    private function validated(Request $request, ?Account $account): array
    {
        $need = $account ? 'sometimes|required' : 'required';
        $min = $request->input('plan', $account?->plan) === 'admin' ? 10 : 8;

        return $request->validate([
            'username' => [...explode('|', $need), 'string', 'max:100', 'regex:/^[a-z0-9._@+-]+$/',
                Rule::unique('accounts')->ignore($account)],
            'password' => ($account ? 'nullable' : 'required')."|string|min:$min|max:72",
            'plan' => [...explode('|', $need), Rule::in(array_keys(config('shoppe.plans')))],
            'full_name' => 'nullable|string|max:150',
            'max_shops' => 'nullable|integer|min:1|max:100000',
            'max_devices' => 'nullable|integer|min:1|max:1000',
            'expires_at' => 'nullable|date',
            'locked' => 'boolean',
            'note' => 'nullable|string|max:1000',
            'permissions' => 'sometimes|nullable|list|min:1',
            'permissions.*' => ['distinct', Rule::in(array_keys(config('admin_access.permissions')))],
        ], ['permissions' => 'Tích ít nhất một quyền cho nhân viên, hoặc chọn Toàn quyền.']);
    }

    private function columns(array $data): array
    {
        $out = collect($data)->only(['username', 'plan', 'max_shops', 'max_devices', 'locked', 'permissions'])->all();
        foreach (['full_name', 'note'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = (string) $data[$key];
            }
        }
        if (isset($data['password'])) {
            $out['password_hash'] = Hash::make($data['password']);
        }
        if (array_key_exists('expires_at', $data)) {
            $out['expires_at'] = $data['expires_at'] === null ? null : self::parseExpiry($data['expires_at']);
        }

        return $out;
    }

    private function normalize(Account $account): Account
    {
        if ($account->isAdmin()) {
            $account->fill(['max_shops' => null, 'max_devices' => null, 'expires_at' => null]);
        } else {
            $account->permissions = null;
        }

        return $account;
    }

    /** Chỉ ghi ngày thì dùng được hết ngày đó. */
    private static function parseExpiry(string $text): CarbonInterface
    {
        $date = Carbon::parse($text)->setTimezone(config('app.timezone'));

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) ? Renewal::endOfDay($date) : $date;
    }

    private static function toApi(Account $a): array
    {
        return $a->toApi() + ['max_devices' => $a->max_devices, 'devices_count' => $a->devices_count, 'shops_count' => $a->shops_count,
            'permissions' => $a->permissions, 'locked' => $a->locked, 'expired' => $a->expired(), 'note' => $a->note,
            'created_at' => $a->created_at->toIso8601String()];
    }
}
