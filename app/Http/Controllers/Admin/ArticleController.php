<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Models\StoreArticle;
use App\Services\MediaLink;
use App\Services\StoreSlug;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Soạn bài cho trang Tin tức của Zalo Mini App. */
class ArticleController
{
    private const PER_PAGE = 50;

    private const MAX_BODY = 20000;

    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));
        $status = (string) $request->query('status');
        $page = StoreArticle::query()->when($status === 'on' || $status === 'draft', fn ($query) => $query->where('active', $status === 'on'))
            ->when(isset(StoreArticle::TOPICS[$status]), fn ($query) => $query->where('topic', $status))
            ->when($q !== '', fn ($query) => $query->whereAny(['title', 'summary'], 'like', '%'.addcslashes($q, '%_\\').'%'))
            ->orderByDesc('id')->paginate(self::PER_PAGE);
        $topics = StoreArticle::query()->selectRaw('topic, count(*) as n')->groupBy('topic')->pluck('n', 'topic');
        $counts = array_map(fn ($topic) => (int) ($topics[$topic] ?? 0), array_combine(array_keys(StoreArticle::TOPICS), array_keys(StoreArticle::TOPICS)));
        $on = StoreArticle::query()->where('active', true)->count();
        $total = array_sum($counts);

        return response()->json(['page' => $page->currentPage(), 'total_pages' => $page->lastPage(), 'total' => $page->total(),
            'counts' => $counts + ['total' => $total, 'on' => $on, 'draft' => $total - $on], 'items' => collect($page->items())->map($this->row(...))->all()]);
    }

    /** Bài Cỏ cây để chọn cho sản phẩm. Nhân viên lo hàng bán lẻ cũng gọi được nên chỉ trả tên bài. */
    public function plants(): JsonResponse
    {
        return response()->json(['items' => StoreArticle::query()->where('topic', StoreArticle::PLANTS)->orderByDesc('id')->get(['id', 'title', 'plant', 'active'])]);
    }

    public function save(Request $request, ?int $article = null): JsonResponse
    {
        $row = $article ? $this->find($article) : new StoreArticle;
        $data = $request->validate(['topic' => ['required', Rule::in(array_keys(StoreArticle::TOPICS))], 'title' => 'required|string|max:150', 'plant' => 'nullable|string|max:40', 'summary' => 'nullable|string|max:300',
            'image' => 'nullable|string|max:500', 'body' => 'required|string|max:'.self::MAX_BODY, 'source' => 'nullable|string|max:300', 'active' => 'required|boolean', 'slug' => 'sometimes|nullable|string|max:120'],
            ['topic' => 'Chọn mục cho bài viết.', 'title.required' => 'Điền tiêu đề bài viết.', 'body.required' => 'Điền nội dung bài viết.'],
            ['title' => 'tiêu đề', 'slug' => 'đường dẫn', 'plant' => 'tên cây', 'summary' => 'tóm tắt', 'image' => 'link ảnh bìa', 'body' => 'nội dung', 'source' => 'nguồn tham khảo']);
        $data = array_merge($data, ['plant' => trim((string) ($data['plant'] ?? '')), 'summary' => (string) ($data['summary'] ?? ''), 'source' => (string) ($data['source'] ?? ''),
            'image' => $this->checked('image', fn () => empty($data['image']) ? '' : MediaLink::parse($data['image'])->url),
            'body' => $this->checked('body', fn () => StoreArticle::cleanBody($data['body']))]);
        $slug = array_key_exists('slug', $data) ? (string) $data['slug'] : null;
        $row->fill(array_diff_key($data, ['slug' => 0]));
        if ($row->active) {
            $row->published_at ??= now();       // ẩn rồi đăng lại vẫn giữ ngày đăng đầu tiên
        }
        DB::transaction(function () use ($row, $slug) {
            $row->save();
            StoreSlug::save(StoreSlug::ARTICLE, $row->id, $slug, $row->title);
        });

        // Google lấy tóm tắt làm mô tả của trang, hai bài giống nhau thì khó phân biệt. Chỉ nhắc, không chặn
        $same = $row->summary === '' ? null : StoreArticle::query()->where('id', '<>', $row->id)->where('summary', $row->summary)->value('title');

        return response()->json($this->row($row) + ['same_summary' => $same]);
    }

    /** Vẽ thử nội dung đang gõ, không lưu. */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate(['body' => 'required|string|max:'.self::MAX_BODY], ['body.required' => 'Điền nội dung bài viết rồi xem thử.'], ['body' => 'nội dung']);

        return response()->json(['blocks' => StoreArticle::blocks($this->checked('body', fn () => StoreArticle::cleanBody($data['body'])))]);
    }

    public function delete(int $article): JsonResponse
    {
        $this->find($article)->delete();
        StoreSlug::forget(StoreSlug::ARTICLE, $article);

        return response()->json(['ok' => true]);
    }

    private function find(int $id): StoreArticle
    {
        return StoreArticle::query()->find($id) ?? throw ApiException::notFound('Bài viết này đã bị xóa. Tải lại trang để xem danh sách mới.');
    }

    /** Link ảnh sai thì báo ở đúng ô. */
    private function checked(string $field, callable $read): string
    {
        try {
            return $read();
        } catch (ApiException $e) {
            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }
    }

    /** cover: ảnh bìa như khách thấy, image: link đã dán. */
    private function row(StoreArticle $a): array
    {
        $card = $a->card();

        return ['plant' => $a->plant, 'cover' => $card['image'], 'image' => $a->image, 'body' => $a->body, 'source' => $a->source, 'active' => $a->active] + $card;
    }
}
