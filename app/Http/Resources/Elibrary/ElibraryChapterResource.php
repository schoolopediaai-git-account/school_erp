<?php

namespace App\Http\Resources\Elibrary;

use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Topic;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A subject's chapter on the app (class or general), with its topics (docs/design/smart-
 * class-elibrary-plan.md 10B). label ("Ch 3 · Fractions") is made here;
 * whole_chapter_count is the PDFs straight under the chapter, with no topic.
 *
 * book_links, on the chapter and on each topic (docs/design/elibrary-
 * flipbook-plan.md 5.3, 14.4): the ready flip books this reader may open
 * whose contents link here - {document_id, title, page}, "Open in book ·
 * page 18". Put on the models by ElibraryBookShelf::withBookLinks().
 *
 * @mixin Chapter
 */
class ElibraryChapterResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'name' => $this->name,
            'label' => self::label($this->resource),
            'whole_chapter_count' => (int) $this->getAttribute('whole_chapter_count'),
            'book_links' => (array) ($this->getAttribute('book_links') ?? []),
            'topics' => $this->topics->map(fn (Topic $topic) => [
                'id' => $topic->id,
                'name' => $topic->name,
                'documents_count' => (int) $topic->getAttribute('documents_count'),
                'book_links' => (array) ($topic->getAttribute('book_links') ?? []),
            ])->values()->all(),
        ];
    }

    /** "Ch 3 · Fractions", or the name alone when the chapter has no number. */
    public static function label(Chapter $chapter): string
    {
        return $chapter->number !== null && $chapter->number !== ''
            ? __('Ch :number', ['number' => $chapter->number]).' · '.$chapter->name
            : $chapter->name;
    }
}
