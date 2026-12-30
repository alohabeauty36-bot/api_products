<?php

namespace App\Models;

use App\Services\MediaLink;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Bài viết ở trang Tin tức của Zalo Mini App. Không gắn với sản phẩm: bài nói chuyện chữa bệnh mà kèm món đang bán thì thành quảng cáo thực phẩm như thuốc. */
class StoreArticle extends Model
{
    public const TOPICS = ['herb' => 'Cỏ cây', 'remedy' => 'Bài thuốc dân gian', 'health' => 'Sức khỏe'];

    private const COVER_WIDTH = 800;

    private const IMAGE_WIDTH = 1200;

    protected $guarded = ['id'];

    protected $casts = ['active' => 'boolean', 'published_at' => 'datetime'];

    /** Bài khách đọc được, mới đăng nhất trước. */
    public function scopeVisible(Builder $query): void
    {
        $query->where('active', true)->orderByDesc('published_at')->orderByDesc('id');
    }

    /**
     * Đổi chữ người viết gõ thành từng khối để Mini App tự vẽ, không gửi HTML.
     * Dòng bắt đầu bằng "## " là tiêu đề mục, "- " là một ý trong danh sách, "[ảnh] " là link ảnh. Dòng trống thì sang đoạn mới.
     */
    public static function blocks(string $body): array
    {
        $blocks = [];
        $open = false;      // dòng trước còn nối tiếp được hay không
        foreach (preg_split('/\R/u', $body) as $line) {
            $line = trim($line);
            if ($line === '') {
                $open = false;

                continue;
            }
            $last = count($blocks) - 1;
            if (preg_match('/^##\s*(.+)$/u', $line, $m)) {
                $blocks[] = ['type' => 'heading', 'text' => $m[1]];
                $open = false;
            } elseif (($url = self::imageLine($line)) !== null) {
                $blocks[] = ['type' => 'image', 'image' => MediaLink::imageUrl($url, self::IMAGE_WIDTH)];
                $open = false;
            } elseif (preg_match('/^[-•]\s+(.+)$/u', $line, $m)) {
                if ($last >= 0 && $blocks[$last]['type'] === 'list') {
                    $blocks[$last]['items'][] = $m[1];
                } else {
                    $blocks[] = ['type' => 'list', 'items' => [$m[1]]];
                }
                $open = false;
            } elseif ($open) {
                $blocks[$last]['text'] .= "\n$line";
            } else {
                $blocks[] = ['type' => 'text', 'text' => $line];
                $open = true;
            }
        }

        return $blocks;
    }

    /** Phần sau chữ [ảnh], null là dòng này không phải ảnh. */
    private static function imageLine(string $line): ?string
    {
        return preg_match('/^\[(?:ảnh|anh)\]\s*(.*)$/iu', $line, $m) ? $m[1] : null;
    }

    /** Kiểm tra và viết gọn mọi link ảnh trong bài. Link sai thì ném ApiException có ghi link đó. */
    public static function cleanBody(string $body): string
    {
        return implode("\n", array_map(function (string $line) {
            $url = self::imageLine(trim($line));

            return $url === null ? rtrim($line) : '[ảnh] '.MediaLink::parse($url)->url;
        }, preg_split('/\R/u', trim($body))));
    }

    /** Một dòng trong danh sách. */
    public function card(): array
    {
        return ['id' => $this->id, 'topic' => $this->topic, 'topic_name' => self::TOPICS[$this->topic] ?? '', 'title' => $this->title, 'summary' => $this->summary,
            'image' => MediaLink::imageUrl($this->image, self::COVER_WIDTH), 'published_at' => $this->published_at?->toIso8601String()];
    }
}
