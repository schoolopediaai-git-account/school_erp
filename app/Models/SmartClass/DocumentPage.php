<?php

namespace App\Models\SmartClass;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One page of a flip book made from a book zip
 * (docs/design/elibrary-flipbook-plan.md 3.2). page_no is the image number,
 * the page's position in the book. The WebP is on the private disk at path.
 * All rows are made when the upload starts; path NULL = not received yet.
 *
 * @property int $id
 * @property int $document_id
 * @property int $page_no
 * @property ?string $path null until the page has arrived
 * @property ?int $width
 * @property ?int $height
 * @property ?int $bytes
 * @property bool $is_contents_page the app draws its own Contents page here
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Document $document
 */
class DocumentPage extends Model
{
    protected $connection = 'smartclass';

    protected $table = 'sc_document_pages';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'document_id' => 'integer',
            'page_no' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'bytes' => 'integer',
            'is_contents_page' => 'boolean',
        ];
    }

    public function isReceived(): bool
    {
        return $this->path !== null;
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class)->withTrashed();
    }
}
