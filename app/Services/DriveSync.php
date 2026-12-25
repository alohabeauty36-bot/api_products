<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Đọc danh sách ảnh, video trong thư mục Google Drive của sản phẩm:
 * thư mục sản phẩm / anh-dai-dien, anh-san-pham, video. Chỉ lấy danh sách, không tải file về máy chủ.
 *
 * Kho VIP: thư mục VIP gốc (riêng tư, chỉ chia sẻ cho tài khoản dịch vụ) chứa thư mục cùng tên với thư mục sản phẩm,
 * bên trong cũng chia ba thư mục như trên. Đọc bằng tài khoản dịch vụ; khách VIP tải file qua máy chủ.
 */
class DriveSync
{
    private const FOLDERS = ['anh-dai-dien' => 'cover', 'anh-san-pham' => 'image', 'video' => 'video'];

    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    private const FOLDER_TYPE = 'application/vnd.google-apps.folder';

    /**
     * Lỗi giữa chừng thì giữ nguyên danh sách cũ, chỉ ghi lỗi lại để trang quản trị hiện.
     *
     * @return list<string> các file bị bỏ qua kèm lý do
     */
    public function sync(Product $product): array
    {
        if ($product->drive_folder_id === '') {
            throw ApiException::invalid('Sản phẩm chưa có thư mục Google Drive.');
        }
        $product->timestamps = false;       // đọc lại Drive không phải sửa sản phẩm: updated_at đổi thì app báo kho mới
        try {
            [$rows, $skipped] = $this->read($product->drive_folder_id);
            [$vip, $notes] = $this->readVip($product->drive_folder_id);
            array_push($rows, ...$vip);
            array_push($skipped, ...$notes);
        } catch (ApiException $e) {
            $product->update(['drive_error' => mb_substr('Google Drive: '.$e->getMessage(), 0, 500)]);
            throw $e;
        }
        DB::transaction(function () use ($product, $rows) {
            $manual = $product->media()->where('source', 'manual')->get()->map(fn ($m) => "$m->kind|$m->media_key")->all();
            $product->media()->where('source', 'drive')->delete();
            foreach ($rows as $row) {
                $key = "{$row['kind']}|{$row['media_key']}";
                if (! in_array($key, $manual, true)) {
                    $manual[] = $key;       // cùng một file ở cả kho thường lẫn VIP thì giữ bản thường
                    $product->media()->create($row);
                }
            }
            $product->update(['drive_synced_at' => now(), 'drive_error' => '']);
        });

        return $skipped;
    }

    /** Tìm trong thư mục VIP gốc thư mục cùng tên với thư mục sản phẩm. Chưa cài kho VIP thì bỏ qua. */
    private function readVip(string $folderId): array
    {
        $root = Setting::all()['vip_folder_id'];
        $account = GoogleAccount::saved();
        if ($root === '' || $account === null) {
            return [[], []];
        }
        $name = $this->name($folderId);
        $match = collect($this->list($root, $account))->first(fn ($i) => $i['mimeType'] === self::FOLDER_TYPE
            && Str::slug($i['name']) === Str::slug($name));
        if ($match === null) {
            return [[], ["Kho VIP: chưa có thư mục \"$name\" trong thư mục VIP gốc, khách VIP chỉ nhận ảnh thường"]];
        }
        [$rows, $skipped] = $this->read($match['id'], $account);

        return [array_map(fn ($r) => ['vip' => true] + $r, $rows), array_map(fn ($s) => "VIP: $s", $skipped)];
    }

    /** Thử kho VIP ở trang quản trị: đọc được thư mục gốc chưa, có lỡ để mở bằng link không. */
    public function checkVip(): array
    {
        $account = GoogleAccount::require();
        $root = Setting::all()['vip_folder_id'];
        if ($root === '') {
            throw ApiException::invalid('Chưa có thư mục VIP gốc. Dán link thư mục rồi lưu trước.');
        }
        $folders = collect($this->list($root, $account))->where('mimeType', self::FOLDER_TYPE)->pluck('name')->sort(strnatcasecmp(...))->values();
        $open = null;
        if (config('shoppe.google_api_key') !== '') {
            try {
                $res = Http::withHeaders(['X-Goog-Api-Key' => config('shoppe.google_api_key')])->acceptJson()->timeout(20)
                    ->get(self::url()."/$root", ['fields' => 'id', 'supportsAllDrives' => 'true']);
                $open = $res->successful();
            } catch (ConnectionException) {
            }
        }

        return ['email' => $account->email, 'folders' => $folders->all(), 'link_open' => $open];
    }

    private static function url(): string
    {
        return rtrim(config('shoppe.google_api_base'), '/').'/drive/v3/files';
    }

    private function name(string $folderId): string
    {
        try {
            $res = Http::withHeaders(['X-Goog-Api-Key' => $this->key()])->acceptJson()->timeout(20)
                ->get(self::url()."/$folderId", ['fields' => 'name', 'supportsAllDrives' => 'true']);
        } catch (ConnectionException) {
            throw new ApiException(502, 'DRIVE_ERROR', 'Không kết nối được Google Drive. Thử lại sau ít phút.');
        }
        if ($res->failed()) {
            throw $this->error($res->status(), (string) $res->json('error.message'));
        }

        return (string) $res->json('name');
    }

    private function key(): string
    {
        $key = config('shoppe.google_api_key');

        return $key !== '' ? $key : throw ApiException::invalid('Máy chủ chưa có khóa Google. Điền GOOGLE_API_KEY trong file .env (xem README.md).');
    }

    private function read(string $folderId, ?GoogleAccount $account = null): array
    {
        $found = [];
        foreach ($this->list($folderId, $account) as $item) {
            $kind = self::FOLDERS[Str::slug($item['name'])] ?? null;
            if ($kind && $item['mimeType'] === self::FOLDER_TYPE) {
                $found[$kind] = $item['id'];
            }
        }
        $missing = array_keys(array_diff_key(array_flip(self::FOLDERS), $found, ['video' => 1]));
        if ($missing && $account === null) {
            $names = implode(', ', array_intersect_key(array_flip(self::FOLDERS), array_flip($missing)));
            throw ApiException::invalid("Không thấy thư mục con $names. Kiểm tra tên thư mục, và thư mục đã chia sẻ "
                .'"Bất kỳ ai có đường liên kết" chưa.');
        }

        $rows = $skipped = [];
        foreach ($found as $kind => $id) {
            $files = $this->list($id, $account);
            usort($files, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
            foreach ($files as $i => $file) {
                if ($reason = $this->unusable($kind, $file)) {
                    $skipped[] = "{$file['name']}: $reason";

                    continue;
                }
                $rows[] = ['kind' => $kind, 'source' => 'drive', 'vip' => false, 'media_key' => $file['id'],
                    'name' => mb_substr($file['name'], 0, 255), 'size' => $file['size'] ?? null, 'position' => $i,
                    'url' => MediaLink::driveUrl($file['id'], $file['resourceKey'] ?? '')];
            }
        }

        return [$rows, $skipped];
    }

    private function unusable(string $kind, array $file): string
    {
        $types = $kind === 'video' ? ['video/mp4'] : self::IMAGE_TYPES;
        if (! in_array($file['mimeType'], $types, true)) {
            return $kind === 'video' ? 'không phải video MP4' : 'không phải ảnh JPG, PNG, WEBP';
        }

        return ($file['size'] ?? 0) > config('shoppe.file_max_bytes') ? 'nặng quá 30 MB' : '';
    }

    /** Liệt kê một thư mục: bằng khóa API (thư mục mở bằng link) hoặc tài khoản dịch vụ (thư mục VIP riêng tư). */
    private function list(string $folderId, ?GoogleAccount $account = null): array
    {
        $key = $account ? '' : $this->key();
        $files = [];
        $page = null;
        do {
            try {
                // Khóa đi trong header để không lọt vào log kèm địa chỉ
                $query = array_filter([
                    'q' => "'$folderId' in parents and trashed = false",
                    'fields' => 'nextPageToken, files(id, name, mimeType, size, resourceKey)',
                    'pageSize' => 1000, 'pageToken' => $page,
                    'supportsAllDrives' => 'true', 'includeItemsFromAllDrives' => 'true',
                ]);
                $res = $account ? $account->get(self::url(), $query)
                    : Http::withHeaders(['X-Goog-Api-Key' => $key])->acceptJson()->timeout(20)->get(self::url(), $query);
            } catch (ConnectionException) {
                throw new ApiException(502, 'DRIVE_ERROR', 'Không kết nối được Google Drive. Thử lại sau ít phút.');
            }
            if ($res->failed()) {
                throw $account ? $this->vipError($res->status(), (string) $res->json('error.message'), $account)
                    : $this->error($res->status(), (string) $res->json('error.message'));
            }
            array_push($files, ...($res->json('files') ?? []));
            $page = $res->json('nextPageToken');
        } while ($page);

        return $files;
    }

    private function vipError(int $status, string $detail, GoogleAccount $account): ApiException
    {
        $message = match ($status) {
            404 => "Tài khoản dịch vụ không mở được thư mục VIP. Chia sẻ thư mục VIP gốc cho $account->email, quyền Người xem.",
            403 => "Google từ chối tài khoản dịch vụ. Kiểm tra đã bật Google Drive API trong dự án của tài khoản này chưa. ($detail)",
            429 => 'Google báo hỏi quá nhiều lần. Thử lại sau ít phút.',
            default => "Google Drive báo lỗi $status khi đọc kho VIP. ($detail)",
        };

        return new ApiException(502, 'DRIVE_ERROR', $message);
    }

    private function error(int $status, string $detail): ApiException
    {
        $message = match (true) {
            $status === 404 => 'Không mở được thư mục. Chia sẻ thư mục ở chế độ "Bất kỳ ai có đường liên kết: Người xem".',
            $status === 400 && str_contains($detail, 'API key') => 'GOOGLE_API_KEY trong file .env không đúng.',
            $status === 403 => "Google từ chối. Kiểm tra đã bật Google Drive API cho khóa chưa. ($detail)",
            $status === 429 => 'Google báo hỏi quá nhiều lần. Thử lại sau ít phút.',
            default => "Google Drive báo lỗi $status. ($detail)",
        };

        return new ApiException(502, 'DRIVE_ERROR', $message);
    }
}
