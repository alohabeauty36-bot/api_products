<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Models\Notice;
use App\Models\Plan;
use App\Models\Setting;
use App\Services\DriveSync;
use App\Services\GoogleAccount;
use App\Services\MediaLink;
use App\Services\Store;
use App\Services\Vault;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SettingController
{
    public function show(): JsonResponse
    {
        $me = request()->attributes->get('account');
        $store = array_intersect_key(Store::config(), array_flip(['enabled', 'name', 'phone', 'point_spend', 'low_stock']));
        if ($me->isStaff()) {       // nhân viên chỉ cần đủ để vẽ trang, không thấy cài đặt chung
            return response()->json(['permissions' => $me->permissions, 'two_step' => $me->totp_secret !== null, 'store' => $store,
                'setup_open' => false, 'needs_update' => false, 'product_lines' => config('shoppe.product_lines')]);
        }
        $google = GoogleAccount::saved();

        return response()->json(Arr::except(array_merge(Setting::all(), ['offline_hours' => Plan::offlineHours()]), ['zalo_oa', 'plans_json', 'api_rules', 'security_json', 'vault_check', 'pay_json', 'store_json', 'site_json', 'notices_json', 'google_sa']) + [
            'google_api_key_set' => config('shoppe.google_api_key') !== '',
            'google_sa_email' => $google?->email,
            'google_sa_broken' => Setting::all()['google_sa'] !== '' && $google === null,
            'setup_open' => config('shoppe.setup_key') !== '',
            'permissions' => null,
            'staff_permissions' => array_map(fn ($p) => ['name' => $p['name'], 'about' => $p['about']], config('admin_access.permissions')),
            'store' => $store,
            'two_step' => $me->totp_secret !== null,
            'needs_update' => count(glob(database_path('migrations/*.php'))) > DB::table('migrations')->count(),
            'plans' => Plan::all(),
            'plans_editable' => Plan::EDITABLE,
            'log_days' => config('shoppe.log_days'),
            'config_app_version' => config('shoppe.config_app_version'),
            'product_lines' => config('shoppe.product_lines'),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $version = ['nullable', 'string', 'max:20', 'regex:/^\d+(\.\d+){1,3}$/'];
        $data = $request->validate([
            'contact' => 'nullable|string|max:200',
            'app_version' => $version,
            'app_url' => 'nullable|string|max:1000|url:https',
            'app_sha256' => ['nullable', 'string', 'regex:/^[0-9a-fA-F]{64}$/'],
            'app_notes' => 'nullable|string|max:5000',
            'min_version' => $version,
            'app_form' => 'nullable|string|max:20000',
        ]);
        if (isset($data['app_form'])) {
            $data['app_form'] = self::cleanForm($data['app_form']);
        }
        if (isset($data['app_sha256'])) {
            $data['app_sha256'] = strtolower($data['app_sha256']);
        }
        $old = Setting::all();
        $data = array_map(strval(...), $data);
        $new = $data + $old;
        if ($new['app_version'] !== '' && ($new['app_url'] === '' || $new['app_sha256'] === '')) {
            throw ApiException::invalid('Có số phiên bản mới thì phải có cả link tải và mã SHA256, thiếu thì app không cài.');
        }
        // Chặn bản cũ mà chưa có bản mới để tải thì khách bị khóa ngoài
        if ($new['min_version'] !== '' && version_compare($new['app_version'] ?: '0', $new['min_version'], '<')) {
            throw ApiException::invalid('Phiên bản tối thiểu không được cao hơn bản mới đang phát hành.');
        }
        if ($new['app_version'] !== $old['app_version']) {
            $data['app_published_at'] = $new['app_version'] === '' ? '' : now()->toIso8601String();
        }
        Setting::put($data);

        return $this->show();
    }

    /** Kho VIP: file JSON của tài khoản dịch vụ (gửi chuỗi rỗng để gỡ) và thư mục VIP gốc. */
    public function google(Request $request): JsonResponse
    {
        $data = $request->validate(['service_account' => 'sometimes|nullable|string|max:20000', 'vip_folder' => 'sometimes|nullable|string|max:300']);
        $put = [];
        if (array_key_exists('service_account', $data)) {
            $json = trim((string) $data['service_account']);
            if ($json !== '') {
                GoogleAccount::parse($json);
                // Chỉ giữ ba mục cần để đăng nhập Google, bỏ các mục khác của file
                $json = json_encode(array_intersect_key(json_decode($json, true), array_flip(['type', 'client_email', 'private_key'])));
            }
            $put['google_sa'] = $json === '' ? '' : Vault::seal($json);
        }
        if (array_key_exists('vip_folder', $data)) {
            $put['vip_folder_id'] = MediaLink::folderId((string) $data['vip_folder']);
        }
        Setting::put($put);

        return $this->show();
    }

    /** Thử đọc thư mục VIP gốc như lúc đọc sản phẩm, báo các thư mục sản phẩm thấy được. */
    public function googleCheck(DriveSync $drive): JsonResponse
    {
        return response()->json($drive->checkVip());
    }

    /** Sửa các gói. Số shop, số máy ở đây chỉ là mức điền sẵn khi tạo tài khoản hoặc đổi gói. */
    public function plans(Request $request): JsonResponse
    {
        // Mỗi lượt đăng cần 1 ảnh đại diện và đủ ảnh sản phẩm, cho ít hơn thì khách không đăng được
        $minImages = config('shoppe.gallery_need') + 1;
        $rules = ['offline_hours' => 'required|integer|min:1|max:720'];
        foreach (Plan::EDITABLE as $key) {
            $rules += ["plans.$key.name" => 'required|string|max:50',
                "plans.$key.max_shops" => 'present|nullable|integer|min:1|max:100000',
                "plans.$key.max_devices" => 'present|nullable|integer|min:1|max:1000',
                "plans.$key.max_images" => "present|nullable|integer|min:$minImages|max:10000",
                "plans.$key.max_videos" => 'present|nullable|integer|min:1|max:10000',
                "plans.$key.multi_content" => 'required|boolean',
                "plans.$key.vip_media" => 'sometimes|boolean'];
        }
        $names = ['name' => 'tên', 'max_shops' => 'số shop', 'max_devices' => 'số máy', 'max_images' => 'số ảnh',
            'max_videos' => 'số video', 'multi_content' => 'nhiều tên, mô tả', 'vip_media' => 'kho VIP'];
        $labels = ['offline_hours' => 'số giờ dùng tạm'];
        foreach (Plan::all() as $key => $plan) {
            foreach ($names as $field => $label) {
                $labels["plans.$key.$field"] = "$label của gói {$plan['name']}";
            }
        }
        $data = $request->validate($rules, [], $labels);
        Setting::put(['plans_json' => json_encode($data['plans'], JSON_UNESCAPED_UNICODE), 'offline_hours' => $data['offline_hours']]);

        return $this->show();
    }

    public function notices(): JsonResponse
    {
        return response()->json(['items' => array_map(fn ($n) => $n + ['expired' => Notice::expired($n)], Notice::all()),
            'levels' => Notice::LEVELS, 'targets' => Notice::TARGETS, 'max' => Notice::MAX]);
    }

    /** Thay cả danh sách thông báo cho khách. App nhận trong vòng 30 phút. */
    public function saveNotices(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => 'present|list|max:'.Notice::MAX,
            'items.*.id' => 'nullable|integer',
            'items.*.text' => 'required|string|max:500',
            'items.*.level' => ['required', Rule::in(array_keys(Notice::LEVELS))],
            'items.*.target' => ['required', Rule::in(array_keys(Notice::TARGETS))],
            'items.*.until' => 'nullable|date_format:Y-m-d',
        ], [], ['items.*.text' => 'nội dung thông báo', 'items.*.until' => 'ngày ẩn']);
        Notice::replace(array_map(fn ($n) => ['text' => trim($n['text'])] + $n, $data['items']));

        return $this->notices();
    }

    /** Phần đè lên cấu hình điền form Shopee (data/shopee_form.json của app). */
    private static function cleanForm(string $text): string
    {
        $form = json_decode($text);
        if (! $form instanceof \stdClass) {
            throw ApiException::invalid('Cấu hình form Shopee không phải JSON hợp lệ. Nội dung phải nằm trong cặp ngoặc { } và không có dấu phẩy thừa.');
        }

        return $text;
    }
}
