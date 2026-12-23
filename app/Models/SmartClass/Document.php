<?php

namespace App\Models\SmartClass;

use App\Models\Concerns\SoftDeletesKeepingKeys;
use Database\Factories\SmartClass\DocumentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One E-library PDF (docs/design/smart-class-elibrary-plan.md 3.3, 6.2).
 *
 *  - Class subject: chapter_id is filled; topic_id is the topic, or NULL for
 *    a "Whole chapter" PDF (Q11). Its class is its subject's E-library class.
 *  - General subject: no class. The PDF sits on the subject (no chapter), on
 *    a chapter (no topic), or on a topic.
 *
 * for_staff / for_parents / for_students say who may read it (Q5); who
 * actually may is Support\Access\ElibraryScope. notified_at is set once the
 * "new PDF" notification has gone (plan 10A.1).
 *
 * format (docs/design/elibrary-flipbook-plan.md 3.1): FORMAT_PDF - the file
 * columns hold the PDF - or FORMAT_BOOK, a flip book made from a book zip: no
 * PDF, its pages in sc_document_pages, its contents in sc_document_contents,
 * book_status BOOK_UPLOADING -> BOOK_REVIEW -> BOOK_READY. A book may also sit
 * on a class subject itself ("Whole book": no chapter, no topic).
 *
 * @property int $id
 * @property int $subject_id
 * @property ?int $chapter_id
 * @property ?int $topic_id
 * @property string $title
 * @property ?string $author
 * @property ?string $language
 * @property string $format pdf | book
 * @property ?string $book_status uploading | review | ready; null for a PDF
 * @property ?string $cover_path
 * @property ?string $file_path
 * @property ?int $file_size
 * @property ?int $page_count
 * @property ?string $sha256
 * @property ?string $original_name
 * @property bool $for_staff
 * @property bool $for_parents
 * @property bool $for_students
 * @property int $sort_order
 * @property bool $is_active
 * @property ?Carbon $notified_at
 * @property ?int $uploaded_by
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property ?Carbon $deleted_at
 * @property-read Subject $subject
 * @property-read ?Chapter $chapter
 * @property-read ?Topic $topic
 * @property-read Collection<int, DocumentPage> $pages
 * @property-read Collection<int, DocumentContent> $contents
 */
class Document extends Model
{
    /** @use HasFactory<DocumentFactory> */
    use HasFactory, SoftDeletesKeepingKeys;

    public const FORMAT_PDF = 'pdf';

    public const FORMAT_BOOK = 'book';

    public const BOOK_UPLOADING = 'uploading';

    public const BOOK_REVIEW = 'review';

    public const BOOK_READY = 'ready';

    protected $connection = 'smartclass';

    protected $table = 'sc_documents';

    protected $attributes = [
        'format' => self::FORMAT_PDF,
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'chapter_id' => 'integer',
            'topic_id' => 'integer',
            'file_size' => 'integer',
            'page_count' => 'integer',
            'for_staff' => 'boolean',
            'for_parents' => 'boolean',
            'for_students' => 'boolean',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'notified_at' => 'datetime',
            'uploaded_by' => 'integer',
        ];
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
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

    /** @return HasMany<DocumentOpen, $this> */
    public function opens(): HasMany
    {
        return $this->hasMany(DocumentOpen::class);
    }

    /**
     * A book's pages, in order.
     *
     * @return HasMany<DocumentPage, $this>
     */
    public function pages(): HasMany
    {
        return $this->hasMany(DocumentPage::class)->orderBy('page_no');
    }

    /**
     * A book's contents lines, in order.
     *
     * @return HasMany<DocumentContent, $this>
     */
    public function contents(): HasMany
    {
        return $this->hasMany(DocumentContent::class)->orderBy('sort_order')->orderBy('id');
    }

    /** A flip book made from a book zip (not a PDF). */
    public function isBook(): bool
    {
        return $this->format === self::FORMAT_BOOK;
    }

    /** A book whose pages and contents are complete and saved. */
    public function isReadyBook(): bool
    {
        return $this->isBook() && $this->book_status === self::BOOK_READY;
    }

    /** A book sitting on its subject itself - no chapter, no topic ("Whole book"). */
    public function isWholeBook(): bool
    {
        return $this->isBook() && $this->chapter_id === null && $this->topic_id === null;
    }

    /** A general subject's PDF: its subject has no class. A removed subject still answers. */
    public function isGeneral(): bool
    {
        return $this->subjectRow()?->sc_class_id === null;
    }

    /** On a chapter but not on one of its topics - a class subject's "Whole chapter" PDF (Q11). */
    public function isWholeChapter(): bool
    {
        return $this->chapter_id !== null && $this->topic_id === null;
    }

    /**
     * The E-library class (sc_classes.id) this PDF is for - its subject's -
     * or null for a general subject's PDF. A subject removed since still
     * names it.
     */
    public function classId(): ?int
    {
        return $this->subjectRow()?->sc_class_id;
    }

    /**
     * PDFs of class subjects.
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function scopeClassSubjects(Builder $query): Builder
    {
        return $query->whereHas('subject', fn (Builder $q) => $q->whereNotNull('sc_class_id'));
    }

    /**
     * PDFs of general subjects (no class).
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function scopeGeneral(Builder $query): Builder
    {
        return $query->whereHas('subject', fn (Builder $q) => $q->whereNull('sc_class_id'));
    }

    /**
     * PDFs of the class subjects of one E-library class.
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function scopeInClass(Builder $query, int $elibraryClassId): Builder
    {
        return $query->whereHas('subject', fn (Builder $q) => $q->where('sc_class_id', $elibraryClassId));
    }

    /**
     * Shown to readers: the PDF and everything above it switched on - its
     * subject, the subject's E-library class, and its chapter and topic.
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('sc_documents.is_active', true)
            // A book still uploading or waiting for its contents check is never shown.
            ->where(fn (Builder $q) => $q->where('sc_documents.format', self::FORMAT_PDF)
                ->orWhere('sc_documents.book_status', self::BOOK_READY))
            ->whereHas('subject', fn (Builder $q) => $q->where('is_active', true)
                ->where(fn (Builder $c) => $c->whereNull('sc_class_id')
                    ->orWhereHas('elibraryClass', fn (Builder $k) => $k->where('is_active', true))))
            ->where(fn (Builder $q) => $q->whereNull('sc_documents.chapter_id')
                ->orWhereHas('chapter', fn (Builder $c) => $c->where('is_active', true)))
            ->where(fn (Builder $q) => $q->whereNull('sc_documents.topic_id')
                ->orWhereHas('topic', fn (Builder $t) => $t->where('is_active', true)));
    }

    /**
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sc_documents.sort_order')->orderBy('sc_documents.id');
    }

    /** The subject, removed or not - loaded once if the relation is not. */
    private function subjectRow(): ?Subject
    {
        if ($this->relationLoaded('subject') && $this->subject !== null) {
            return $this->subject;
        }

        return Subject::withTrashed()->find($this->subject_id);
    }
}
