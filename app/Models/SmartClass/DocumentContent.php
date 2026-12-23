<?php

namespace App\Models\SmartClass;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One line of a flip book's contents (docs/design/elibrary-flipbook-plan.md
 * 3.3). page_no is the image number it opens; printed_page what the book
 * prints. chapter_id / topic_id link the line to an E-library chapter /
 * topic, where the app then offers "Open in book" (§5.3).
 *
 * @property int $id
 * @property int $document_id
 * @property string $title
 * @property ?string $printed_page
 * @property int $page_no
 * @property int $level 1 = chapter, 2 = part under it
 * @property int $sort_order
 * @property ?int $chapter_id
 * @property ?int $topic_id
 * @property bool $is_checked proved / ticked (true) or needs a look (false)
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Document $document
 * @property-read ?Chapter $chapter
 * @property-read ?Topic $topic
 */
class DocumentContent extends Model
{
    public const CHAPTER = 1;

    public const PART = 2;

    protected $connection = 'smartclass';

    protected $table = 'sc_document_contents';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'document_id' => 'integer',
            'page_no' => 'integer',
            'level' => 'integer',
            'sort_order' => 'integer',
            'chapter_id' => 'integer',
            'topic_id' => 'integer',
            'is_checked' => 'boolean',
        ];
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class)->withTrashed();
    }

    /** @return BelongsTo<Chapter, $this> */
    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    /** @return BelongsTo<Topic, $this> */
    public function topic(): BelongsTo
    {
        return $this->belongsTo(Topic::class);
    }
}
