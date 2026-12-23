<?php

namespace App\Http\Resources\Elibrary;

use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentContent;
use App\Models\SmartClass\DocumentPage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A flip book's manifest for the app (docs/design/elibrary-flipbook-plan.md
 * 8, 14.4): its received pages - each with the address of its WebP, its size
 * so the app keeps the space before the picture loads, and whether the app
 * draws its own Contents page there - and its checked contents lines, each
 * opening an image number (`page`). page_count is the pages served.
 *
 * Built by ElibraryBookController with the pages and lines already chosen
 * (ElibraryBookShelf); nothing here queries.
 *
 * @property Document $resource
 */
class ElibraryBookResource extends JsonResource
{
    /**
     * @param  Collection<int, DocumentPage>  $pages
     * @param  Collection<int, DocumentContent>  $contents
     */
    public function __construct(Document $book, private readonly Collection $pages, private readonly Collection $contents)
    {
        parent::__construct($book);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $book = $this->resource;

        return [
            'id' => $book->id,
            'title' => $book->title,
            'page_count' => $this->pages->count(),
            'pages' => $this->pages->map(fn (DocumentPage $page) => [
                'n' => $page->page_no,
                'url' => route('api.elibrary.documents.page', ['document' => $book->id, 'page' => $page->page_no]),
                'width' => $page->width,
                'height' => $page->height,
                'is_contents_page' => $page->is_contents_page,
            ])->values()->all(),
            'contents' => $this->contents->map(fn (DocumentContent $line) => [
                'title' => $line->title,
                'printed_page' => $line->printed_page,
                'page' => $line->page_no,
                'level' => $line->level,
            ])->values()->all(),
        ];
    }
}
