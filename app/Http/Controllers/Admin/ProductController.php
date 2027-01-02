<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Models\Batch;
use App\Models\Product;
use App\Models\ProductContent;
use App\Models\ProductMedia;
use App\Services\DriveSync;
use App\Services\MediaLink;
use App\Services\StoreProductWeb;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProductController
{
    private const PER_PAGE = 50;

    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));
        $like = '%'.addcslashes($q, '%_\\').'%';
        $status = (string) $request->query('status');
        // Thiếu gì phải tính từ nội dung và ảnh của từng sản phẩm nên lọc ở đây, không lọc được trong SQL
        $all = Product::query()->with('batch')->withCurrentContents()->withMediaCounts()
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->whereAny(['id', 'sku'], 'like', $like)
                ->orWhereHas('contents', fn ($c) => $c->where('name', 'like', $like))))
            ->orderBy('id')->get()->map($this->row(...));
        // Số lượt khách đăng trong 30 ngày, app báo lại (POST /v1/posts)
        $posted = DB::table('posts')->where('status', 'posted')->where('posted_at', '>=', now()->subDays(30))->whereNotNull('product_id')
            ->selectRaw('product_id, count(*) as n')->groupBy('product_id')->pluck('n', 'product_id');
        $all = $all->map(fn (array $row) => $row + ['posted_30d' => (int) ($posted[$row['id']] ?? 0)]);
        $found = $status === '' ? $all : $all->where('state', $status);
        $pages = max(1, (int) ceil($found->count() / self::PER_PAGE));
        $page = min($pages, max(1, $request->integer('page', 1)));

        return response()->json(['page' => $page, 'total_pages' => $pages, 'total' => $found->count(),
            'counts' => ['total' => $all->count()]
                + array_merge(['ready' => 0, 'missing' => 0, 'retail' => 0, 'hidden' => 0], $all->countBy('state')->all()),
            'items' => $found->forPage($page, self::PER_PAGE)->values()]);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json($this->detail($id));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, true);
        $product = Product::query()->create($this->columns($data));

        return response()->json($this->detail($product->id), 201);
    }

    /** Mã sản phẩm không đổi được: app dùng mã này để nhận ra sản phẩm cũ. */
    public function update(Request $request, Product $product): JsonResponse
    {
        $product->update($this->columns($this->validated($request, false)));

        return response()->json($this->detail($product->id));
    }

    public function destroy(Product $product): Response
    {
        $product->delete();

        return response()->noContent();
    }

    /** Thay toàn bộ tên, mô tả của sản phẩm trong một đợt. */
    public function contents(Request $request, Product $product, Batch $batch): JsonResponse
    {
        $rows = $request->validate([
            'contents' => 'present|list|max:200',
            'contents.*.name' => 'required|string|max:500',
            'contents.*.description' => 'required|string|max:10000',
        ])['contents'];
        foreach ($rows as $i => $row) {
            if ($error = $product->contentProblem($row['name'], $row['description'])) {
                throw ApiException::invalid('Bộ '.($i + 1).": $error.");
            }
        }
        DB::transaction(function () use ($product, $batch, $rows) {
            $product->contents()->where('batch_id', $batch->id)->delete();
            ProductContent::query()->insert(array_map(fn ($row, $i) => ['product_id' => $product->id, 'batch_id' => $batch->id, 'position' => $i,
                'name' => $row['name'], 'description' => $row['description']], $rows, array_keys($rows)));
            if ($product->batch_id === null && $rows) {
                $product->update(['batch_id' => $batch->id]);
            }
        });

        return response()->json($this->detail($product->id));
    }

    /** Thay danh sách link ảnh, video dán tay. Ảnh đọc từ thư mục Google Drive giữ nguyên. */
    public function media(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate(array_merge(...array_map(fn ($key) => [
            $key => 'present|list|max:500', "$key.*" => 'required|string|max:1000'], array_keys(ProductMedia::KINDS))));
        $rows = [];
        foreach (ProductMedia::KINDS as $key => $kind) {
            foreach ($data[$key] as $i => $url) {
                $link = MediaLink::parse($url);
                $rows["$kind|{$link->key}"] ??= ['product_id' => $product->id, 'kind' => $kind, 'source' => 'manual', 'media_key' => $link->key,
                    'name' => "$kind-".($i + 1), 'url' => $link->url, 'position' => $i];
            }
        }
        DB::transaction(function () use ($product, $rows) {
            $product->media()->where('source', 'manual')->delete();
            ProductMedia::query()->upsert(array_values($rows), ['product_id', 'kind', 'media_key']);
        });

        return response()->json($this->detail($product->id));
    }

    /** Đọc lại thư mục Google Drive của sản phẩm. */
    public function drive(Product $product, DriveSync $drive): JsonResponse
    {
        $skipped = $drive->sync($product);

        return response()->json($this->detail($product->id) + ['skipped' => $skipped]);
    }

    private function validated(Request $request, bool $creating): array
    {
        $need = $creating ? ['required'] : ['sometimes', 'required'];

        return $request->validate([
            'id' => $creating ? ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/', 'regex:/[A-Za-z0-9]/',
                'unique:products'] : 'exclude',
            'batch_id' => 'nullable|string|exists:batches,id',
            'active' => 'boolean',
            'retail_only' => 'boolean',
            'weight' => [...$need, 'string', 'max:50',
                'regex:/^\s*(?=[\d.,]*[1-9])\d+([.,]\d+)*\s*(kg|g|gr|gram|gam)?\s*$/iu'],
            'size' => ['nullable', 'string', 'max:100',
                'regex:/^\s*\d+([.,]\d+)?\s*(cm|mm)?(\s*[x×*]\s*\d+([.,]\d+)?\s*(cm|mm)?){2}\s*$/iu'],
            'price' => 'nullable|integer|min:0|max:1000000000',
            'stock' => 'nullable|integer|min:0|max:10000000',
            'ingredients' => 'nullable|string|max:3000',
            'pack_spec' => 'nullable|string|max:255',
            'sku' => 'nullable|string|max:100',
            'brand' => 'nullable|string|max:80',
            'origin' => 'nullable|string|max:80',
            'shelf_life' => 'nullable|string|max:50',
            'maker_name' => 'nullable|string|max:80',       // Shopee nhận tối đa 80 ký tự
            'maker_address' => 'nullable|string|max:80',
            'product_line' => ['nullable', Rule::in(config('shoppe.product_lines'))],
            'category' => 'nullable|string|max:255',
            'drive_folder' => 'nullable|string|max:300',
        ]);
    }

    private function columns(array $data): array
    {
        $out = collect($data)->except('drive_folder')->all();
        foreach (Product::TEXT_FIELDS as $field) {
            if (array_key_exists($field, $out)) {
                $out[$field] = trim((string) $out[$field]);
            }
        }
        if (array_key_exists('drive_folder', $data)) {
            $out['drive_folder_id'] = MediaLink::folderId((string) $data['drive_folder']);
            $out['drive_error'] = '';
        }

        return $out;
    }

    private function row(Product $p): array
    {
        $contents = $p->currentContents();
        // Hàng chỉ bán lẻ không đăng Shopee nên không cần đủ ảnh
        $problems = $p->retail_only ? ($contents->isEmpty() ? ['Chưa có tên, mô tả trong đợt đang dùng'] : []) : $p->problems();

        return ['id' => $p->id, 'name' => $contents->first()?->name ?? '', 'active' => $p->active,
            'batch' => $p->batch?->only(['id', 'name']), 'contents_count' => $contents->count(),
            'media_counts' => ['covers' => $p->covers_count, 'images' => $p->images_count, 'videos' => $p->videos_count],
            'vip_counts' => ['covers' => $p->vip_covers_count, 'images' => $p->vip_images_count, 'videos' => $p->vip_videos_count],
            'drive_folder_id' => $p->drive_folder_id, 'drive_synced_at' => $p->drive_synced_at?->toIso8601String(),
            'problems' => $problems, 'retail_only' => $p->retail_only,
            'state' => ! $p->active ? 'hidden' : ($p->retail_only ? 'retail' : ($problems ? 'missing' : 'ready'))];
    }

    private function detail(string $id): array
    {
        $p = Product::query()->with(['batch', 'contents', 'media'])->withMediaCounts()->findOrFail($id);
        $media = [];
        foreach (ProductMedia::KINDS as $key => $kind) {
            $media[$key] = $p->media->where('kind', $kind)->map->only(['source', 'vip', 'name', 'url'])->values();
        }

        return $this->row($p) + $p->only(['batch_id', 'price', 'stock', ...Product::TEXT_FIELDS]) + [
            'contents' => (object) $p->contents->groupBy('batch_id')
                ->map(fn ($rows) => $rows->map->only(['name', 'description']))->all(),
            'media' => $media,
            'retail' => ($sale = DB::table('store_products')->where('product_id', $id)->first()) ? StoreController::retail($sale) : null,
            'web' => StoreProductWeb::form(DB::table('store_product_web')->where('product_id', $id)->first())];
    }
}
