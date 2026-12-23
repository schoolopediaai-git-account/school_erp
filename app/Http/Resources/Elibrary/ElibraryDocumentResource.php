<?php

namespace App\Http\Resources\Elibrary;

use App\Models\SmartClass\Document;
use App\Support\SmartClass\ElibrarySettings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One E-library PDF on the app (docs/design/smart-class-elibrary-plan.md
 * 10B). Every word next to the data - size_label, added_label - is made here,
 * in the reader's language, so the app has none of its own.
 *
 * cover_url is always given: it answers 404 when the PDF has no cover, and
 * the app shows a PDF icon then.
 *
 * format (docs/design/elibrary-flipbook-plan.md 8, 14.4): a PDF has file_url
 * and book_url null; a flip book has book_url (its manifest), file_url and
 * size_label null, and can_download always false. Lists hold only ready
 * books (Document::scopeActive).
 *
 * @mixin Document
 */
class ElibraryDocumentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $isBook = $this->resource->isBook();

        return [
            'id' => $this->id,
            'title' => $this->title,
            'author' => $this->author,
            'language' => $this->language,
            'format' => $isBook ? Document::FORMAT_BOOK : Document::FORMAT_PDF,
            'cover_url' => route('api.elibrary.documents.cover', ['document' => $this->id]),
            'page_count' => $this->page_count,
            // A book has no one file to size.
            'size_label' => $isBook ? null : self::sizeLabel((int) $this->file_size),
            'added_label' => $this->created_at === null
                ? null
                : __('Added on :date', ['date' => $this->created_at->copy()->timezone(config('app.timezone'))->format('j M Y')]),
            'file_url' => $isBook ? null : route('api.elibrary.documents.file', ['document' => $this->id]),
            'book_url' => $isBook ? route('api.elibrary.documents.book', ['document' => $this->id]) : null,
            // A book's pages are never downloaded, whatever the setting.
            'can_download' => ! $isBook && self::canDownload($request),
        ];
    }

    /** The school's "allow download" setting, read once per request, not once per PDF. */
    private static function canDownload(Request $request): bool
    {
        if (! $request->attributes->has('elibrary.can_download')) {
            $request->attributes->set('elibrary.can_download', app(ElibrarySettings::class)->allowDownload());
        }

        return (bool) $request->attributes->get('elibrary.can_download');
    }

    /** "2.4 MB", "850 KB", "120 bytes". */
    public static function sizeLabel(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 * 1024 => __(':size MB', ['size' => number_format($bytes / (1024 * 1024), 1)]),
            $bytes >= 1024 => __(':size KB', ['size' => (string) max(1, (int) round($bytes / 1024))]),
            default => __(':size bytes', ['size' => (string) $bytes]),
        };
    }
}
