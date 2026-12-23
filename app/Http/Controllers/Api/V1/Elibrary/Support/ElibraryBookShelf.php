<?php

namespace App\Http\Controllers\Api\V1\Elibrary\Support;

use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentContent;
use App\Models\SmartClass\DocumentPage;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Services\SmartClass\ElibraryCatalogue;
use App\Services\SmartClass\ElibraryFiles;
use App\Support\Access\ElibraryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Storage;

/**
 * Read-only queries behind the app's flip books
 * (docs/design/elibrary-flipbook-plan.md 8, 14.4): a ready book the reader
 * may open, the pages and contents lines it may be served, one page's file,
 * and the "Open in book" links of a subject's chapters and topics.
 *
 * Only what is complete is ever served: received pages (path filled) and
 * checked contents lines that open a received page. A book still uploading
 * or waiting for its contents check is not found, as one that never existed.
 * Who may open a book is ElibraryCatalogue::openableDocument() - the same
 * rule as the PDF file route.
 */
class ElibraryBookShelf
{
    public function __construct(
        private readonly ElibraryCatalogue $catalogue,
        private readonly ElibraryScope $scope,
    ) {}

    /**
     * A ready book this person may open, or not found: a PDF, a book not
     * ready yet, a removed one and one they may not read all answer the same.
     *
     * @throws ModelNotFoundException
     */
    public function readyBook(User $user, int $documentId): Document
    {
        $document = $this->catalogue->openableDocument($user, $documentId);

        if (! $document->isReadyBook()) {
            throw (new ModelNotFoundException)->setModel(Document::class, [$documentId]);
        }

        return $document;
    }

    /**
     * The book's received pages, in order.
     *
     * @return Collection<int, DocumentPage>
     */
    public function pages(Document $book): Collection
    {
        return $book->pages()->whereNotNull('path')->get();
    }

    /**
     * The checked contents lines that open one of these pages, in order.
     *
     * @param  list<int>  $pageNumbers
     * @return Collection<int, DocumentContent>
     */
    public function contents(Document $book, array $pageNumbers): Collection
    {
        if ($pageNumbers === []) {
            return new Collection;
        }

        return $book->contents()
            ->where('is_checked', true)
            ->whereIn('page_no', $pageNumbers)
            ->get();
    }

    /**
     * Where one received page of the book is on this server, or not found.
     *
     * @throws ModelNotFoundException
     */
    public function pagePath(Document $book, int $pageNo): string
    {
        $page = DocumentPage::query()
            ->where('document_id', $book->id)
            ->where('page_no', $pageNo)
            ->whereNotNull('path')
            ->first();

        $disk = Storage::disk(ElibraryFiles::DISK);

        if ($page === null || $page->path === null || ! $disk->exists($page->path)) {
            throw (new ModelNotFoundException)->setModel(DocumentPage::class, [$pageNo]);
        }

        return $disk->path($page->path);
    }

    /**
     * Put `book_links` on each chapter and each of its topics: the ready,
     * active books this person may read whose checked contents link there,
     * each with the page it opens. A chapter takes lines linked to it but to
     * none of its topics; a topic the lines linked to it. One line per book
     * per chapter / topic - the first in the book. One query for the lot.
     *
     * @param  Collection<int, Chapter>  $chapters  with their topics loaded
     * @return Collection<int, Chapter>
     */
    public function withBookLinks(User $user, Collection $chapters): Collection
    {
        $chapterIds = $chapters->modelKeys();
        $topicIds = $chapters->flatMap(fn (Chapter $chapter) => $chapter->topics->modelKeys())->all();

        $byChapter = [];
        $byTopic = [];

        if ($chapterIds !== []) {
            foreach ($this->linkRows($user, $chapterIds, $topicIds) as $row) {
                $link = ['document_id' => (int) $row->document_id, 'title' => (string) $row->title, 'page' => (int) $row->page_no];

                if ($row->topic_id !== null) {
                    $byTopic[(int) $row->topic_id][$link['document_id']] ??= $link;
                } elseif ($row->chapter_id !== null) {
                    $byChapter[(int) $row->chapter_id][$link['document_id']] ??= $link;
                }
            }
        }

        return $chapters->each(function (Chapter $chapter) use ($byChapter, $byTopic) {
            $chapter->setAttribute('book_links', array_values($byChapter[$chapter->id] ?? []));
            $chapter->topics->each(
                fn (Topic $topic) => $topic->setAttribute('book_links', array_values($byTopic[$topic->id] ?? [])),
            );
        });
    }

    /**
     * @param  list<int>  $chapterIds
     * @param  list<int>  $topicIds
     * @return \Illuminate\Support\Collection<int, object{document_id: int, chapter_id: ?int, topic_id: ?int, page_no: int, title: string}>
     */
    private function linkRows(User $user, array $chapterIds, array $topicIds): \Illuminate\Support\Collection
    {
        /** @var Builder<Document> $books */
        $books = $this->scope->readableDocuments(Document::query(), $user)
            // scopeActive already keeps only ready books among the books.
            ->where('sc_documents.format', Document::FORMAT_BOOK)
            ->select('sc_documents.id');

        /** @var \Illuminate\Support\Collection<int, object{document_id: int, chapter_id: ?int, topic_id: ?int, page_no: int, title: string}> */
        return DocumentContent::query()
            ->join('sc_documents', 'sc_documents.id', '=', 'sc_document_contents.document_id')
            ->whereIn('sc_document_contents.document_id', $books)
            ->where('sc_document_contents.is_checked', true)
            ->where(fn (Builder $q) => $q->whereIn('sc_document_contents.chapter_id', $chapterIds)
                ->when($topicIds !== [], fn (Builder $t) => $t->orWhereIn('sc_document_contents.topic_id', $topicIds)))
            ->whereExists(fn (QueryBuilder $q) => $q->selectRaw('1')
                ->from('sc_document_pages')
                ->whereColumn('sc_document_pages.document_id', 'sc_document_contents.document_id')
                ->whereColumn('sc_document_pages.page_no', 'sc_document_contents.page_no')
                ->whereNotNull('sc_document_pages.path'))
            ->orderBy('sc_documents.sort_order')
            ->orderBy('sc_documents.id')
            ->orderBy('sc_document_contents.page_no')
            ->orderBy('sc_document_contents.sort_order')
            ->toBase()
            ->get([
                'sc_document_contents.document_id',
                'sc_document_contents.chapter_id',
                'sc_document_contents.topic_id',
                'sc_document_contents.page_no',
                'sc_documents.title',
            ]);
    }
}
