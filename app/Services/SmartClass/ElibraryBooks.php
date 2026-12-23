<?php

namespace App\Services\SmartClass;

use App\Exceptions\DomainRefusal;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentContent;
use App\Models\SmartClass\DocumentPage;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Services\Chat\ChatFiles;
use App\Support\SmartClass\ElibrarySettings;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Flip books made from a book zip (docs/design/elibrary-flipbook-plan.md 3, 4,
 * 5.2, 7, 14.1). The browser opens the zip; this checks again everything that
 * arrives - nothing from a zip is trusted:
 *
 *  1. start(): book.json checked (checkBookJson), the place and readers
 *     checked as for a PDF - plus "Whole book" on a class subject - and the
 *     book row saved: format book, book_status uploading, NOT active; one
 *     empty page row per page (path NULL) and the contents lines.
 *  2. addPages(): at most 10 pages per request, each a real WebP (by its
 *     bytes), within the settings' page size, a page of this book not yet
 *     received. Kept on the private disk at smartclass/elibrary/books/<id>/
 *     <0001>.webp. A broken upload resumes: missingPages() says what is left.
 *     The last page in -> book_status review, links suggested
 *     (ElibraryBookLinks::suggest).
 *  3. saveContents(): the Check contents table saved as the teacher left it.
 *  4. finish(): no page missing and every line checked -> ready, active, and
 *     readers told once ("New book in ...").
 *  5. addPart(): part 2 of a big book - more empty pages after the last one,
 *     its contents lines with page numbers shifted, to be checked again.
 *
 * Who may: whoever may manage the book's subject (ElibraryScope through
 * ElibraryManager). Refusals are DomainRefusal with a plain reason; the
 * Manage page shows it in a centred modal. Disk writes happen outside the
 * transaction (a disk write cannot roll back).
 */
class ElibraryBooks
{
    /** The most pages one request may carry (plan 2). */
    public const MAX_PAGES_PER_REQUEST = 10;

    /** book.json's own marks (plan 7). */
    public const FORMAT = 'school-erp-book';

    public const VERSION = 1;

    public const TITLE_MAX = 200;

    public const PRINTED_MAX = 10;

    public function __construct(
        private readonly ElibraryManager $manager,
        private readonly ElibraryFiles $files,
        private readonly ElibrarySettings $settings,
        private readonly ElibraryBookLinks $links,
    ) {}

    // ------------------------------------------------------------ book.json

    /**
     * book.json as text, read into an array - refused when it is not JSON.
     *
     * @return array<string, mixed>
     */
    public static function decodeBookJson(string $text): array
    {
        $book = json_decode($text, true);

        if (! is_array($book)) {
            throw DomainRefusal::forField('book', __('book.json could not be read. It is not valid JSON. Make the zip again with the prompt.'));
        }

        return $book;
    }

    /**
     * Check book.json (plan 7) and the number of pages that came with it.
     *
     * @param  array<string, mixed>  $book
     * @return array{title: string, author: string, language: string, contents_pages: list<int>, contents: list<array{title: string, printed_page: ?string, page: int, level: int}>}
     */
    public function checkBookJson(array $book, int $pageCount): array
    {
        if (($book['format'] ?? null) !== self::FORMAT) {
            throw DomainRefusal::forField('book', __('book.json is not from a flip book zip. Its "format" must be ":format". Make the zip again with the prompt.', ['format' => self::FORMAT]));
        }

        $version = $book['version'] ?? null;

        if ($version !== self::VERSION) {
            throw DomainRefusal::forField('book', __('This flip book zip is version :version. Only version :wanted can be uploaded. Make the zip again with the prompt.', [
                'version' => is_scalar($version) ? (string) $version : '?',
                'wanted' => self::VERSION,
            ]));
        }

        $max = $this->settings->maxBookPages();

        if ($pageCount < 1) {
            throw DomainRefusal::forField('pages', __('This flip book zip has no pages. Its pages must be in the pages folder, named 0001.webp, 0002.webp and so on.'));
        }

        if ($pageCount > $max) {
            throw DomainRefusal::forField('pages', __('This flip book has :count pages. A flip book can have at most :max pages. Upload the first :max now and the rest later with Add pages.', [
                'count' => $pageCount, 'max' => $max,
            ]));
        }

        $contentsPages = [];

        foreach ((array) ($book['contents_pages'] ?? []) as $page) {
            if (! is_int($page) || $page < 1 || $page > $pageCount) {
                throw DomainRefusal::forField('book', __('book.json says page :page is a contents page, but the flip book has pages 1 to :last only.', [
                    'page' => is_scalar($page) ? (string) $page : '?', 'last' => $pageCount,
                ]));
            }

            $contentsPages[$page] = $page;
        }

        $contents = [];
        $lines = $book['contents'] ?? [];

        if (! is_array($lines) || ! array_is_list($lines)) {
            throw DomainRefusal::forField('book', __('The contents in book.json are not a list. Make the zip again with the prompt.'));
        }

        foreach ($lines as $i => $line) {
            $contents[] = $this->checkLine($line, $i + 1, $pageCount);
        }

        return [
            'title' => self::text($book['title'] ?? null, self::TITLE_MAX),
            'author' => self::text($book['author'] ?? null, 150),
            'language' => self::text($book['language'] ?? null, 50),
            'contents_pages' => array_values($contentsPages),
            'contents' => $contents,
        ];
    }

    // ----------------------------------------------------------------- start

    /**
     * Start a book: the row (not active, uploading), every page row (empty)
     * and the contents lines. The pages follow through addPages().
     *
     * @param  array{subject_id: int, chapter_id?: ?int, topic_id?: ?int}  $target
     * @param  array{title?: ?string, author?: ?string, language?: ?string, for_staff: bool, for_parents: bool, for_students: bool}  $meta
     * @param  array<string, mixed>  $book  book.json
     */
    public function start(User $by, array $target, array $meta, array $book, int $pageCount, ?UploadedFile $cover = null): Document
    {
        [$subject, $chapterId, $topicId] = $this->manager->checkTarget($by, $target, wholeSubject: true);
        $this->manager->checkReaders($meta);

        $checked = $this->checkBookJson($book, $pageCount);

        $title = self::text($meta['title'] ?? null, self::TITLE_MAX) ?: $checked['title'];

        if ($title === '') {
            throw DomainRefusal::forField('title', __('The flip book needs a title.'));
        }

        // The cover first, outside the transaction: a disk write cannot roll back.
        $coverPath = $cover !== null ? $this->files->storeCover($cover) : null;

        return $this->write(function () use ($by, $subject, $chapterId, $topicId, $meta, $checked, $title, $pageCount, $coverPath) {
            $order = ((int) Document::query()
                ->where('subject_id', $subject->id)
                ->when($chapterId === null, fn ($q) => $q->whereNull('chapter_id'), fn ($q) => $q->where('chapter_id', $chapterId))
                ->when($topicId === null, fn ($q) => $q->whereNull('topic_id'), fn ($q) => $q->where('topic_id', $topicId))
                ->max('sort_order')) + 1;

            $document = Document::create([
                'subject_id' => $subject->id,
                'chapter_id' => $chapterId,
                'topic_id' => $topicId,
                'format' => Document::FORMAT_BOOK,
                'book_status' => Document::BOOK_UPLOADING,
                'title' => $title,
                'author' => self::text($meta['author'] ?? null, 150) ?: ($checked['author'] ?: null),
                'language' => self::text($meta['language'] ?? null, 50) ?: ($checked['language'] ?: null),
                'cover_path' => $coverPath,
                'file_path' => null,
                'file_size' => null,
                'sha256' => null,
                'original_name' => null,
                'page_count' => $pageCount,
                'for_staff' => (bool) $meta['for_staff'],
                'for_parents' => (bool) $meta['for_parents'],
                'for_students' => (bool) $meta['for_students'],
                'sort_order' => $order,
                'is_active' => false,
                'uploaded_by' => $by->id,
            ]);

            $this->makePages($document, 1, $pageCount, $checked['contents_pages']);
            $this->makeLines($document, $checked['contents'], 0, 0);

            return $document;
        });
    }

    // ----------------------------------------------------------------- pages

    /**
     * Take up to 10 pages. Every page is checked before any is kept, so one
     * wrong page keeps none of the batch.
     *
     * @param  array<int|string, UploadedFile>  $pages  page_no => file
     * @return array{received: list<int>, missing: list<int>, status: string}
     */
    public function addPages(User $by, Document $book, array $pages): array
    {
        $this->assertBook($by, $book);

        if ($pages === []) {
            // PHP drops the whole body when a batch is over the server's limit.
            throw DomainRefusal::forField('pages', __('This batch was too big for the server, so no pages arrived. Send fewer pages at once, or make the pages smaller.'));
        }

        if (count($pages) > self::MAX_PAGES_PER_REQUEST) {
            throw DomainRefusal::forField('pages', __('Up to :max pages can be sent at once. :count came.', [
                'max' => self::MAX_PAGES_PER_REQUEST, 'count' => count($pages),
            ]));
        }

        $rows = DocumentPage::query()->where('document_id', $book->id)->get()->keyBy('page_no');
        $last = (int) $rows->keys()->max();
        // The setting, capped by what this server takes in one file.
        $server = $this->settings->serverUploadLimitBytes();
        $maxBytes = $server === null ? $this->settings->maxBookPageBytes() : min($this->settings->maxBookPageBytes(), $server);
        $checked = [];

        foreach ($pages as $key => $file) {
            $pageNo = filter_var($key, FILTER_VALIDATE_INT);

            if ($pageNo === false || $pageNo < 1) {
                throw DomainRefusal::forField('pages', __('“:key” is not a page number.', ['key' => (string) $key]));
            }

            /** @var DocumentPage|null $row */
            $row = $rows->get($pageNo);

            if ($row === null) {
                throw DomainRefusal::forField('pages', __('Page :page is past the end of this flip book. It has :last pages.', ['page' => $pageNo, 'last' => $last]));
            }

            if ($row->isReceived()) {
                throw DomainRefusal::forField('pages', __('Page :page is already uploaded. Only the missing pages can be sent.', ['page' => $pageNo]));
            }

            $checked[$pageNo] = $this->checkPage($file, $pageNo, $maxBytes);
        }

        ksort($checked);

        // Files first, outside the transaction: a disk write cannot roll back.
        foreach ($checked as $pageNo => $page) {
            $stream = fopen($page['real'], 'rb');
            Storage::disk(ElibraryFiles::DISK)->writeStream(ElibraryFiles::bookPagePath($book->id, $pageNo), $stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $received = $this->write(function () use ($book, $checked) {
            $saved = [];

            foreach ($checked as $pageNo => $page) {
                // Only where still empty: the same page sent twice at once is kept once.
                $done = DocumentPage::query()
                    ->where('document_id', $book->id)
                    ->where('page_no', $pageNo)
                    ->whereNull('path')
                    ->update([
                        'path' => ElibraryFiles::bookPagePath($book->id, $pageNo),
                        'width' => $page['width'],
                        'height' => $page['height'],
                        'bytes' => $page['bytes'],
                        'updated_at' => now(),
                    ]);

                if ($done === 1) {
                    $saved[] = $pageNo;
                }
            }

            return $saved;
        });

        $missing = $this->missingPages($book);

        if ($missing === []) {
            $this->allIn($book);
        }

        return ['received' => $received, 'missing' => $missing, 'status' => (string) $book->fresh()?->book_status];
    }

    /** @return list<int> */
    public function missingPages(Document $book): array
    {
        return DocumentPage::query()
            ->where('document_id', $book->id)
            ->whereNull('path')
            ->orderBy('page_no')
            ->pluck('page_no')
            ->map(fn ($n) => (int) $n)
            ->values()
            ->all();
    }

    // -------------------------------------------------------------- contents

    /**
     * Save the Check contents table: the lines replace the old ones, in the
     * order given, and the contents-page ticks are set again.
     *
     * @param  list<array{title: string, printed_page?: ?string, page: int, level: int, chapter_id?: ?int, topic_id?: ?int, is_checked?: bool}>  $lines
     * @param  list<int>  $contentsPages
     */
    public function saveContents(User $by, Document $book, array $lines, array $contentsPages): void
    {
        $this->assertBook($by, $book);

        $last = (int) DocumentPage::query()->where('document_id', $book->id)->max('page_no');
        $rows = [];

        foreach (array_values($lines) as $i => $line) {
            $checked = $this->checkLine($line, $i + 1, $last);
            [$chapterId, $topicId] = $this->checkLink($book, $line, $i + 1);

            $rows[] = [
                ...$checked,
                'chapter_id' => $chapterId,
                'topic_id' => $topicId,
                'is_checked' => (bool) ($line['is_checked'] ?? false),
            ];
        }

        $ticks = [];

        foreach ($contentsPages as $page) {
            $page = filter_var($page, FILTER_VALIDATE_INT);

            if ($page === false || $page < 1 || $page > $last) {
                throw DomainRefusal::forField('contents_pages', __('A contents page must be one of the flip book’s pages, 1 to :last.', ['last' => $last]));
            }

            $ticks[$page] = $page;
        }

        $this->write(function () use ($book, $rows, $ticks) {
            DocumentContent::query()->where('document_id', $book->id)->delete();

            foreach ($rows as $i => $row) {
                DocumentContent::create([
                    'document_id' => $book->id,
                    'title' => $row['title'],
                    'printed_page' => $row['printed_page'],
                    'page_no' => $row['page'],
                    'level' => $row['level'],
                    'sort_order' => $i + 1,
                    'chapter_id' => $row['chapter_id'],
                    'topic_id' => $row['topic_id'],
                    'is_checked' => $row['is_checked'],
                ]);
            }

            DocumentPage::query()->where('document_id', $book->id)
                ->update(['is_contents_page' => false]);

            if ($ticks !== []) {
                DocumentPage::query()->where('document_id', $book->id)->whereIn('page_no', array_values($ticks))
                    ->update(['is_contents_page' => true]);
            }

            $book->touch();
        });
    }

    /**
     * Save: every page in and every contents line checked -> ready and
     * switched on, and readers told - once (notified_at).
     */
    public function finish(User $by, Document $book): Document
    {
        $this->assertBook($by, $book);

        $missing = $this->missingPages($book);

        if ($missing !== []) {
            throw DomainRefusal::forField('pages', __(':count pages are not uploaded yet (:pages). Use Continue upload with the same zip first.', [
                'count' => count($missing),
                'pages' => self::pageList($missing),
            ]));
        }

        $open = DocumentContent::query()->where('document_id', $book->id)->where('is_checked', false)
            ->orderBy('sort_order')->orderBy('id')->get();

        if ($open->isNotEmpty()) {
            throw DomainRefusal::forField('contents', trans_choice(
                '{1}This contents line still needs a look: :lines. Fix its link or tick it, then save.|[2,*]These :count contents lines still need a look: :lines. Fix their links or tick them, then save.',
                $open->count(),
                ['count' => $open->count(), 'lines' => self::lineList($open)],
            ));
        }

        $wasReady = $book->isReadyBook();

        $this->write(function () use ($book, $wasReady) {
            $book->forceFill([
                'book_status' => Document::BOOK_READY,
                // Made ready for the first time -> switched on. Ready again after Add pages
                // keeps the on/off the manager chose.
                'is_active' => $wasReady ? $book->is_active : true,
                'page_count' => DocumentPage::query()->where('document_id', $book->id)->count(),
            ])->save();
        });

        if ($book->is_active && $book->notified_at === null) {
            app(ElibraryNotifier::class)->added(new Collection([$book]));
        }

        return $book->refresh();
    }

    /**
     * Part 2 of a big book (plan 5.2): new empty pages after the last one,
     * its contents lines added with their page numbers shifted, not checked.
     * A ready book stays readable meanwhile.
     *
     * @param  array<string, mixed>  $bookJson
     * @return array{first_page: int, missing: list<int>}
     */
    public function addPart(User $by, Document $book, array $bookJson, int $pageCount): array
    {
        $this->assertBook($by, $book);

        if ($this->missingPages($book) !== []) {
            throw DomainRefusal::forField('book', __('This flip book still has pages to upload. Use Continue upload first, then add the next part.'));
        }

        $have = (int) DocumentPage::query()->where('document_id', $book->id)->max('page_no');
        $max = $this->settings->maxBookPages();

        if ($have + $pageCount > $max) {
            throw DomainRefusal::forField('pages', __('This flip book has :have pages. With :count more it would have :total, but a flip book can have at most :max pages.', [
                'have' => $have, 'count' => $pageCount, 'total' => $have + $pageCount, 'max' => $max,
            ]));
        }

        $checked = $this->checkBookJson($bookJson, $pageCount);

        $this->write(function () use ($book, $checked, $have, $pageCount) {
            $this->makePages($book, $have + 1, $pageCount, array_map(fn (int $p) => $p + $have, $checked['contents_pages']));

            $order = (int) DocumentContent::query()->where('document_id', $book->id)->max('sort_order');
            $this->makeLines($book, $checked['contents'], $have, $order);

            $book->forceFill([
                'page_count' => $have + $pageCount,
                // A ready book stays ready (and readable); one not ready yet waits for these pages too.
                'book_status' => $book->isReadyBook() ? Document::BOOK_READY : Document::BOOK_UPLOADING,
            ])->save();
        });

        return ['first_page' => $have + 1, 'missing' => $this->missingPages($book)];
    }

    // --------------------------------------------------------------- helpers

    /** A book this person may manage; a PDF is refused. */
    private function assertBook(User $by, Document $book): void
    {
        $this->manager->assertManagesDocument($by, $book);

        if (! $book->isBook()) {
            throw DomainRefusal::forField('document', __('This is a PDF, not a flip book.'));
        }
    }

    /**
     * Every page is in: an uploading book waits for its contents check, and
     * links are suggested for the lines without one.
     */
    private function allIn(Document $book): void
    {
        $this->write(function () use ($book) {
            Document::query()->whereKey($book->id)->where('book_status', Document::BOOK_UPLOADING)
                ->update(['book_status' => Document::BOOK_REVIEW, 'updated_at' => now()]);
        });

        $this->links->suggest($book->refresh());
    }

    /**
     * One page checked by its bytes.
     *
     * @return array{real: string, width: int, height: int, bytes: int}
     */
    private function checkPage(mixed $file, int $pageNo, int $maxBytes): array
    {
        if (! $file instanceof UploadedFile) {
            throw DomainRefusal::forField('pages', __('Page :page did not upload. Try again.', ['page' => $pageNo]));
        }

        if (! $file->isValid()) {
            throw DomainRefusal::forField('pages', in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? __('Page :page is too big for this server. Make the pages smaller and try again.', ['page' => $pageNo])
                : __('Page :page did not upload. Try again.', ['page' => $pageNo]));
        }

        $name = $file->getClientOriginalName();
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if ($extension !== '' && $extension !== 'webp') {
            throw DomainRefusal::forField('pages', __('“:name” is not a WebP page. Only WebP pages and book.json are allowed in a flip book zip.', ['name' => $name]));
        }

        $real = (string) $file->getRealPath();
        $bytes = (int) ($file->getSize() ?: 0);

        if ($bytes <= 0) {
            throw DomainRefusal::forField('pages', __('Page :page is empty.', ['page' => $pageNo]));
        }

        if (! ElibraryFiles::isWebp($real)) {
            throw DomainRefusal::forField('pages', __('Page :page is not a WebP picture. Only WebP pages can be uploaded.', ['page' => $pageNo]));
        }

        if ($bytes > $maxBytes) {
            throw DomainRefusal::forField('pages', __('Page :page is :size. A page can be at most :max.', [
                'page' => $pageNo, 'size' => ChatFiles::sizeLabel($bytes), 'max' => ChatFiles::sizeLabel($maxBytes),
            ]));
        }

        $size = @getimagesize($real);

        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw DomainRefusal::forField('pages', __('Page :page could not be read as a picture.', ['page' => $pageNo]));
        }

        return ['real' => $real, 'width' => (int) $size[0], 'height' => (int) $size[1], 'bytes' => $bytes];
    }

    /**
     * One contents line, from book.json or the Check contents table.
     *
     * @return array{title: string, printed_page: ?string, page: int, level: int}
     */
    private function checkLine(mixed $line, int $n, int $last): array
    {
        if (! is_array($line)) {
            throw DomainRefusal::forField('contents', __('Contents line :n is not a line. Make the zip again with the prompt.', ['n' => $n]));
        }

        $title = self::text($line['title'] ?? null, self::TITLE_MAX);

        if ($title === '') {
            throw DomainRefusal::forField('contents', __('Contents line :n has no title.', ['n' => $n]));
        }

        $page = $line['page'] ?? null;
        $page = is_int($page) ? $page : (is_string($page) && ctype_digit($page) ? (int) $page : null);

        if ($page === null || $page < 1 || $page > $last) {
            throw DomainRefusal::forField('contents', __('Contents line “:title” opens page :page, but the flip book has pages 1 to :last only.', [
                'title' => $title, 'page' => is_scalar($line['page'] ?? null) ? (string) $line['page'] : '?', 'last' => $last,
            ]));
        }

        $level = (int) ($line['level'] ?? DocumentContent::CHAPTER);

        if (! in_array($level, [DocumentContent::CHAPTER, DocumentContent::PART], true)) {
            throw DomainRefusal::forField('contents', __('Contents line “:title” has level :level. Only 1 (chapter) and 2 (a part under it) are allowed.', [
                'title' => $title, 'level' => $level,
            ]));
        }

        $printed = $line['printed_page'] ?? null;
        $printed = is_scalar($printed) ? trim((string) $printed) : '';

        if (mb_strlen($printed) > self::PRINTED_MAX) {
            throw DomainRefusal::forField('contents', __('The printed page of “:title” is too long. Keep it to :max letters.', ['title' => $title, 'max' => self::PRINTED_MAX]));
        }

        return ['title' => $title, 'printed_page' => $printed === '' ? null : $printed, 'page' => $page, 'level' => $level];
    }

    /**
     * A line's chapter/topic link, checked: inside the book's subject, and
     * inside its chapter for a book that sits on a chapter or topic.
     *
     * @param  array<string, mixed>  $line
     * @return array{0: ?int, 1: ?int}
     */
    private function checkLink(Document $book, array $line, int $n): array
    {
        $chapterId = isset($line['chapter_id']) && $line['chapter_id'] !== '' ? (int) $line['chapter_id'] : null;
        $topicId = isset($line['topic_id']) && $line['topic_id'] !== '' ? (int) $line['topic_id'] : null;

        if ($topicId !== null) {
            $topic = Topic::query()->find($topicId);

            if ($topic === null || ($chapterId !== null && $topic->chapter_id !== $chapterId)) {
                throw DomainRefusal::forField('contents', __('Contents line :n links to a topic that is not of its chapter.', ['n' => $n]));
            }

            $chapterId = $topic->chapter_id;
        }

        if ($chapterId === null) {
            return [null, null];
        }

        $chapter = Chapter::query()->find($chapterId);

        if ($chapter === null || $chapter->subject_id !== $book->subject_id) {
            throw DomainRefusal::forField('contents', __('Contents line :n links to a chapter of another book. Choose a chapter of the book this flip book is on.', ['n' => $n]));
        }

        if ($book->chapter_id !== null && $chapter->id !== $book->chapter_id) {
            throw DomainRefusal::forField('contents', __('Contents line :n links outside this flip book’s chapter. A flip book on a chapter can link only inside that chapter.', ['n' => $n]));
        }

        return [$chapter->id, $topicId];
    }

    /** @param  list<int>  $contentsPages */
    private function makePages(Document $book, int $from, int $count, array $contentsPages): void
    {
        $now = now();
        $ticks = array_flip($contentsPages);
        $rows = [];

        for ($n = $from; $n < $from + $count; $n++) {
            $rows[] = [
                'document_id' => $book->id,
                'page_no' => $n,
                'path' => null,
                'is_contents_page' => isset($ticks[$n]),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 250) as $chunk) {
            DocumentPage::query()->insert($chunk);
        }
    }

    /** @param  list<array{title: string, printed_page: ?string, page: int, level: int}>  $lines */
    private function makeLines(Document $book, array $lines, int $shift, int $afterOrder): void
    {
        foreach ($lines as $i => $line) {
            DocumentContent::create([
                'document_id' => $book->id,
                'title' => $line['title'],
                'printed_page' => $line['printed_page'],
                'page_no' => $line['page'] + $shift,
                'level' => $line['level'],
                'sort_order' => $afterOrder + $i + 1,
                'is_checked' => false,
            ]);
        }
    }

    /**
     * "3, 7, 9" - or the first ten and "and 40 more".
     *
     * @param  list<int>  $pages
     */
    private static function pageList(array $pages): string
    {
        $shown = implode(', ', array_slice($pages, 0, 10));

        return count($pages) > 10 ? __(':pages and :more more', ['pages' => $shown, 'more' => count($pages) - 10]) : $shown;
    }

    /** @param  Collection<int, DocumentContent>  $lines */
    private static function lineList(Collection $lines): string
    {
        $shown = $lines->take(5)->map(fn (DocumentContent $l) => '“'.$l->title.'”')->implode(', ');

        return $lines->count() > 5 ? __(':lines and :more more', ['lines' => $shown, 'more' => $lines->count() - 5]) : $shown;
    }

    private static function text(mixed $value, int $max): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, $max) : '';
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function write(callable $work): mixed
    {
        return DB::connection('smartclass')->transaction($work);
    }
}
