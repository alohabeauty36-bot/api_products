<?php

namespace App\Http\Controllers\Admin;

use App\Models\Account;
use App\Services\Payment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Doanh thu, khoản chuyển khoản, cài đặt thanh toán. */
class PaymentController
{
    private const PER_PAGE = 50;

    /** Doanh thu theo tháng trong 12 tháng gần nhất, tách tay / tự động. */
    public function revenue(): JsonResponse
    {
        $from = now()->startOfMonth()->subMonths(11);
        $rows = DB::table('renewals')->where('created_at', '>=', $from)->get(['created_at', 'amount', 'source', 'account_id', 'months']);
        $months = [];
        for ($m = $from->copy(); $m <= now(); $m->addMonth()) {
            $months[$m->format('Y-m')] = ['month' => $m->format('Y-m'), 'amount' => 0, 'bank' => 0, 'admin' => 0, 'count' => 0, 'accounts' => []];
        }
        foreach ($rows as $r) {
            $key = Carbon::parse($r->created_at)->format('Y-m');
            $months[$key]['amount'] += $r->amount;
            $months[$key][$r->source === 'bank' ? 'bank' : 'admin'] += $r->amount;
            $months[$key]['count']++;
            $months[$key]['accounts'][$r->account_id] = true;
        }
        $months = array_map(fn ($m) => ['accounts' => count($m['accounts'])] + $m, array_values($months));

        return response()->json(['months' => array_reverse($months),
            'unmatched' => DB::table('payments')->where('status', 'unmatched')->count(),
            'recent' => DB::table('renewals')->orderByDesc('id')->limit(30)->get()->map(fn ($r) => ['id' => $r->id, 'account_id' => $r->account_id,
                'username' => $r->username, 'months' => $r->months, 'amount' => (int) $r->amount, 'source' => $r->source, 'note' => $r->note, 'by' => $r->by,
                'at' => Carbon::parse($r->created_at)->toIso8601String()])]);
    }

    public function index(Request $request): JsonResponse
    {
        $status = (string) $request->query('status');
        $q = trim((string) $request->query('q'));
        $page = DB::table('payments')->when(in_array($status, ['applied', 'unmatched', 'ignored'], true), fn ($query) => $query->where('status', $status))
            ->when($q !== '', fn ($query) => $query->where('content', 'like', '%'.addcslashes($q, '%_\\').'%'))
            ->orderByDesc('id')->paginate(self::PER_PAGE);
        $names = Account::query()->whereIn('id', collect($page->items())->pluck('account_id')->filter())->pluck('username', 'id');
        $counts = DB::table('payments')->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return response()->json(['page' => $page->currentPage(), 'total_pages' => $page->lastPage(), 'total' => $page->total(),
            'counts' => ['total' => (int) $counts->sum(), 'applied' => (int) ($counts['applied'] ?? 0), 'unmatched' => (int) ($counts['unmatched'] ?? 0), 'ignored' => (int) ($counts['ignored'] ?? 0)],
            'items' => collect($page->items())->map(fn ($p) => ['id' => $p->id, 'amount' => (int) $p->amount, 'content' => $p->content, 'bank_ref' => $p->bank_ref,
                'account_id' => $p->account_id, 'username' => $names[$p->account_id] ?? '', 'status' => $p->status, 'note' => $p->note,
                'paid_at' => Carbon::parse($p->paid_at)->toIso8601String()])->all()]);
    }

    /** Khoản không khớp: gia hạn cho khách bạn chọn. */
    public function apply(Request $request, int $payment): JsonResponse
    {
        $data = $request->validate(['account_id' => 'required|integer|exists:accounts,id', 'months' => 'required|integer|min:1|max:60']);
        $account = Account::query()->findOrFail($data['account_id']);
        Payment::applyManually($payment, $account, (int) $data['months'], (string) $request->attributes->get('account')->username);

        return response()->json(['expires_at' => $account->fresh()->expires_at?->toIso8601String()]);
    }

    /** Bỏ qua một khoản không phải tiền gia hạn. */
    public function ignore(int $payment): Response
    {
        DB::table('payments')->where('id', $payment)->where('status', 'unmatched')->update(['status' => 'ignored']);

        return response()->noContent();
    }

    public function settings(): JsonResponse
    {
        $config = Payment::config();

        return response()->json($config + ['banks' => Payment::BANKS, 'months' => Payment::MONTHS, 'ready' => Payment::ready($config),
            'webhook_url' => url('v1/pay/sepay')]);
    }

    public function update(Request $request): JsonResponse
    {
        $rules = ['enabled' => 'required|boolean', 'prefix' => ['required', 'string', 'regex:/^[A-Za-z]{2,6}$/'],
            'bank_bin' => ['nullable', Rule::in(array_keys(Payment::BANKS))], 'account_no' => ['nullable', 'string', 'regex:/^[0-9]{4,20}$/'],
            'account_name' => ['nullable', 'string', 'max:60'], 'prices' => 'nullable|array'];
        foreach (['standard', 'vip'] as $plan) {
            foreach (Payment::MONTHS as $m) {
                $rules["prices.$plan.$m"] = 'nullable|integer|min:0|max:1000000000';
            }
        }
        $data = $request->validate($rules, [], ['prefix' => 'tiền tố mã khách', 'account_no' => 'số tài khoản', 'account_name' => 'tên chủ tài khoản', 'bank_bin' => 'ngân hàng']);
        $data['prefix'] = strtoupper($data['prefix']);
        $data['account_name'] = strtoupper(Str::ascii((string) ($data['account_name'] ?? '')));
        $data['bank_bin'] = (string) ($data['bank_bin'] ?? '');
        $data['account_no'] = (string) ($data['account_no'] ?? '');
        $data['prices'] = collect($data['prices'] ?? [])->only(['standard', 'vip'])
            ->map(fn ($list) => collect($list)->map(fn ($v) => (int) $v)->filter()->all())->all();
        if ($data['enabled'] && ! Payment::ready(array_merge(Payment::config(), $data))) {
            throw \App\Exceptions\ApiException::invalid('Muốn bật thì điền đủ ngân hàng, số tài khoản, tên chủ tài khoản.');
        }
        if (Payment::config()['webhook_key'] === '') {
            $data['webhook_key'] = bin2hex(random_bytes(24));
        }
        Payment::save($data);

        return $this->settings();
    }

    /** Đổi khóa webhook khi nghi bị lộ. Nhớ dán khóa mới vào SePay. */
    public function newKey(): JsonResponse
    {
        Payment::save(['webhook_key' => bin2hex(random_bytes(24))]);

        return $this->settings();
    }
}
