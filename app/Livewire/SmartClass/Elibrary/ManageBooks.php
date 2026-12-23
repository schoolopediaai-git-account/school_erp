<?php

namespace App\Livewire\SmartClass\Elibrary;

use App\Exceptions\DomainRefusal;
use App\Models\SmartClass\Document;
use App\Services\SmartClass\ElibraryBookLinks;
use App\Services\SmartClass\ElibraryBooks;
use App\Services\SmartClass\ElibraryTree;
use App\Support\SmartClass\ElibrarySettings;

/**
 * The book zip part of Manage E-library (docs/design/elibrary-flipbook-plan.md
 * 5.2-5.4, 14): the Upload book zip drawer (also Continue upload and Add
 * pages), the Check contents step and the centred boxes that say why
 * something was refused.
 *
 * The zip itself never reaches Livewire: resources/js/elibrary-book-upload.js
 * opens it in the browser, checks it and sends the pages to the JSON routes
 * (plan 14.3). It calls back here only to show a refusal (showBookProblem),
 * after the last page (bookUploaded) and on Cancel (bookStopped).
 *
 * Thin (ADR-002): pages, contents, linking and Save are ElibraryBooks' and
 * ElibraryBookLinks'; this keeps the table being edited and says what they
 * answered.
 */
trait ManageBooks
{
    /** The Upload book zip drawer's job: new (a new book), resume (Continue upload) or part (Add pages). */
    public ?string $bookMode = null;

    /** Why a zip or a save was refused - shown in a centred box until Cancel. */
    public ?string $bookProblem = null;

    /**
     * The Check contents table.
     *
     * @var list<array{key: string, title: string, printed_page: string, page: int|string, level: int|string, link: string, is_checked: bool}>
     */
    public array $bookLines = [];

    /** The contents page numbers, typed as "3, 4". */
    public string $contentsPagesText = '';

    /** @var list<string> the lines still needing a look when Save was pressed (the centred box) */
    public array $bookLeft = [];

    // ------------------------------------------------------------- opening

    /** Upload book zip, into the open folder: a subject itself (Whole book), a chapter or a topic. */
    public function startBook(): void
    {
        $this->closeDrawer();

        if ($this->bookTarget() === null) {
            $this->toastError(__('Open a book, a chapter or a topic first. The flip book goes there.'));

            return;
        }

        $this->drawer = 'book';
        $this->bookMode = 'new';
    }

    /** Continue upload: pick the same zip again; only the missing pages go. */
    public function continueBook(int $id): void
    {
        $book = $this->ownBook($id);
        $this->closeDrawer();
        $this->drawer = 'book';
        $this->bookMode = 'resume';
        $this->editingId = $book->id;
    }

    /** Add pages: part 2 of a big book, from another zip. */
    public function addBookPages(int $id): void
    {
        $book = $this->ownBook($id);

        if ($book->book_status === Document::BOOK_UPLOADING || app(ElibraryBooks::class)->missingPages($book) !== []) {
            $this->toastError(__('This flip book still has pages to upload. Use Continue upload first, then add the next part.'));

            return;
        }

        $this->closeDrawer();
        $this->drawer = 'book';
        $this->bookMode = 'part';
        $this->editingId = $book->id;
    }

    /** From the browser: the zip (or the server) said no. */
    public function showBookProblem(string $message): void
    {
        $this->bookProblem = mb_substr(trim($message), 0, 600);
    }

    public function closeBookProblem(): void
    {
        $this->bookProblem = null;
        $this->bookLeft = [];
    }

    /** From the browser: every page is in - on to Check contents. */
    public function bookUploaded(int $id, ElibraryBooks $books): void
    {
        $book = $this->ownBook($id);
        $this->pushTree = true;

        if ($books->missingPages($book) !== []) {
            $this->continueBook($id);
            $this->showBookProblem(__('Some pages did not reach the server. Pick the same zip again: only the missing pages are sent.'));

            return;
        }

        $this->toast(__('All pages are uploaded. Now check the contents.'));
        $this->checkContents($id);
    }

    /** From the browser: Cancel while sending. The book waits on its row with Continue upload. */
    public function bookStopped(int $id): void
    {
        $this->ownBook($id);
        $this->closeDrawer();
        $this->pushTree = true;
        $this->toastInfo(__('Upload stopped. The pages sent so far are kept. Use Continue upload on the flip book to finish it.'));
    }

    // ------------------------------------------------------- Check contents

    /** Check contents (a new book) or Edit contents (a ready one). */
    public function checkContents(int $id): void
    {
        $book = $this->ownBook($id);

        if ($book->book_status === Document::BOOK_UPLOADING || app(ElibraryBooks::class)->missingPages($book) !== []) {
            $this->toastError(__('This flip book still has pages to upload. Use Continue upload first.'));

            return;
        }

        $this->closeDrawer();
        $this->drawer = 'contents';
        $this->editingId = $book->id;
        $this->loadBookLines($book);
    }

    private function loadBookLines(Document $book): void
    {
        $this->bookLines = $book->contents()->get()->map(fn ($line) => [
            'key' => 'l'.$line->id,
            'title' => $line->title,
            'printed_page' => (string) $line->printed_page,
            'page' => $line->page_no,
            'level' => $line->level,
            'link' => $line->topic_id !== null ? 't'.$line->topic_id : ($line->chapter_id !== null ? 'c'.$line->chapter_id : ''),
            'is_checked' => $line->is_checked,
        ])->values()->all();

        $this->contentsPagesText = $book->pages()->where('is_contents_page', true)->pluck('page_no')->implode(', ');
    }

    /** A link picked (or changed) is a line looked at: it is ticked. */
    public function updatedBookLines(mixed $value, string $key): void
    {
        [$index, $field] = array_pad(explode('.', $key, 2), 2, null);

        if ($field === 'link' && isset($this->bookLines[(int) $index])) {
            $this->bookLines[(int) $index]['is_checked'] = true;
        }
    }

    public function tickLine(int $index): void
    {
        if (isset($this->bookLines[$index])) {
            $this->bookLines[$index]['is_checked'] = ! $this->bookLines[$index]['is_checked'];
        }
    }

    public function addLine(): void
    {
        $last = $this->bookLines === [] ? null : $this->bookLines[count($this->bookLines) - 1];

        $this->bookLines[] = [
            'key' => 'n'.bin2hex(random_bytes(4)),
            'title' => '',
            'printed_page' => '',
            'page' => $last['page'] ?? 1,
            'level' => $last['level'] ?? 1,
            'link' => '',
            'is_checked' => true,
        ];
    }

    public function removeLine(int $index): void
    {
        unset($this->bookLines[$index]);
        $this->bookLines = array_values($this->bookLines);
        $this->resetErrorBag();
    }

    public function moveLine(int $index, int $step): void
    {
        $to = $index + ($step < 0 ? -1 : 1);

        if (! isset($this->bookLines[$index], $this->bookLines[$to])) {
            return;
        }

        [$this->bookLines[$index], $this->bookLines[$to]] = [$this->bookLines[$to], $this->bookLines[$index]];
        $this->resetErrorBag();
    }

    /**
     * Save: the table goes to ElibraryBooks, then - when every line is
     * checked - the book is finished (ready, switched on, readers told).
     * A line still needing a look keeps the book where it is, and a centred
     * box lists those lines.
     */
    public function saveContents(): void
    {
        $this->saveBookContents(true);
    }

    /** Save for later: the table is kept; the book stays waiting. */
    public function saveContentsForLater(): void
    {
        $this->saveBookContents(false);
    }

    private function saveBookContents(bool $finish): void
    {
        $books = app(ElibraryBooks::class);
        $book = $this->ownBook((int) $this->editingId);

        if (! $this->storeContents($books, $book)) {
            return;
        }

        if (! $finish) {
            $this->toast(__('Contents saved. The flip book stays waiting until you press Save.'));
            $this->closeDrawer();
            $this->pushTree = true;

            return;
        }

        $left = [];
        foreach ($this->bookLines as $i => $line) {
            if (! $line['is_checked']) {
                $left[] = __('Line :n: :title', ['n' => $i + 1, 'title' => $line['title']]);
            }
        }

        if ($left !== []) {
            $this->bookLeft = $left;

            return;
        }

        try {
            $ready = $books->finish($this->me(), $book);
        } catch (DomainRefusal $e) {
            $this->showBookProblem($e->getMessage());

            return;
        }

        $this->toast($ready->is_active
            ? __('“:title” is ready. Readers can open it in the mobile app.', ['title' => $ready->title])
            : __('“:title” is ready. It is hidden from readers until you switch it on.', ['title' => $ready->title]));
        $this->closeDrawer();
        $this->pushTree = true;
    }

    /** Make chapters from contents: level-1 lines become chapters, level-2 their topics. */
    public function makeChaptersFromContents(ElibraryBooks $books, ElibraryBookLinks $links): void
    {
        $book = $this->ownBook((int) $this->editingId);

        if (! $this->storeContents($books, $book)) {
            return;
        }

        try {
            $made = $links->makeChapters($this->me(), $book);
        } catch (DomainRefusal $e) {
            $this->showBookProblem($e->getMessage());

            return;
        }

        $this->loadBookLines($book->refresh());
        $this->pushTree = true;
        $this->toast(trans_choice('{0}No chapter was made.|{1}1 chapter made from the contents and linked.|[2,*]:count chapters made from the contents and linked.', $made, ['count' => $made]));
    }

    /** The table, checked and handed to ElibraryBooks::saveContents. False when it was refused. */
    private function storeContents(ElibraryBooks $books, Document $book): bool
    {
        $last = max(1, (int) $book->pages()->count());

        $this->validate(self::contentsRules($last), [], self::contentsAttributes());

        $pages = [];
        $text = trim($this->contentsPagesText);

        if ($text !== '') {
            foreach (preg_split('/[\s,]+/', $text) ?: [] as $part) {
                if ($part === '') {
                    continue;
                }

                $page = filter_var($part, FILTER_VALIDATE_INT);

                if ($page === false || $page < 1 || $page > $last) {
                    $this->addError('contentsPagesText', __('Type page numbers from 1 to :last, like 3, 4.', ['last' => $last]));

                    return false;
                }

                $pages[] = $page;
            }
        }

        $options = $this->linkOptions($book);
        $lines = [];

        foreach ($this->bookLines as $line) {
            $link = (string) $line['link'];
            $chapterId = null;
            $topicId = null;

            if (str_starts_with($link, 't') && isset($options['topics'][(int) substr($link, 1)])) {
                $topicId = (int) substr($link, 1);
                $chapterId = $options['topics'][$topicId];
            } elseif (str_starts_with($link, 'c') && isset($options['chapters'][(int) substr($link, 1)])) {
                $chapterId = (int) substr($link, 1);
            }

            $lines[] = [
                'title' => trim((string) $line['title']),
                'printed_page' => trim((string) $line['printed_page']) === '' ? null : trim((string) $line['printed_page']),
                'page' => (int) $line['page'],
                'level' => (int) $line['level'],
                'chapter_id' => $chapterId,
                'topic_id' => $topicId,
                'is_checked' => (bool) $line['is_checked'],
            ];
        }

        try {
            $books->saveContents($this->me(), $book, $lines, array_values(array_unique($pages)));
        } catch (DomainRefusal $e) {
            $this->showBookProblem($e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * The Check contents table's rules - the same as ElibraryBooks checks again.
     *
     * @return array<string, list<string>>
     */
    public static function contentsRules(int $lastPage): array
    {
        return [
            'bookLines' => ['array'],
            'bookLines.*.title' => ['required', 'string', 'max:'.ElibraryBooks::TITLE_MAX],
            'bookLines.*.printed_page' => ['nullable', 'string', 'max:'.ElibraryBooks::PRINTED_MAX],
            'bookLines.*.page' => ['required', 'integer', 'min:1', 'max:'.$lastPage],
            'bookLines.*.level' => ['required', 'integer', 'in:1,2'],
            'bookLines.*.link' => ['nullable', 'string', 'max:20'],
            'bookLines.*.is_checked' => ['boolean'],
            'contentsPagesText' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public static function contentsAttributes(): array
    {
        return [
            'bookLines.*.title' => __('title'),
            'bookLines.*.printed_page' => __('printed page'),
            'bookLines.*.page' => __('opens page'),
            'bookLines.*.level' => __('level'),
            'contentsPagesText' => __('contents pages'),
        ];
    }

    // ------------------------------------------------------------- reading

    /** Only a book (a zip), and only one this person may manage. */
    private function ownBook(int $id): Document
    {
        $book = $this->ownDocument($id);
        abort_unless($book->isBook(), 404);

        return $book;
    }

    /**
     * Where a new book goes: the open subject itself (Whole book, class or
     * general subject), its chapter, or a topic.
     *
     * @return array{subject_id: int, chapter_id: ?int, topic_id: ?int}|null
     */
    private function bookTarget(): ?array
    {
        $subject = $this->chosenSubject();

        if ($subject === null || ! ($this->tab === self::TAB_GENERAL ? $this->canGeneralContent() : $this->canClassContent())) {
            return null;
        }

        $chapter = $this->chosenChapter();

        if ($chapter === null) {
            return $this->chapter === null ? ['subject_id' => $subject->id, 'chapter_id' => null, 'topic_id' => null] : null;
        }

        return ['subject_id' => $subject->id, 'chapter_id' => $chapter->id, 'topic_id' => $this->topic];
    }

    /**
     * The chapters and topics a line of this book may link to: the book's
     * subject's - only its own chapter's for a book on a chapter or topic.
     *
     * @return array{groups: list<array{value: string, label: string, topics: list<array{value: string, label: string}>}>, chapters: array<int, true>, topics: array<int, int>}
     */
    private function linkOptions(Document $book): array
    {
        $nodes = app(ElibraryTree::class)->build($book->isGeneral(), true, null, [$book->subject_id]);
        $subject = Manage::findNode($nodes, 'subject', $book->subject_id);

        $groups = [];
        $chapters = [];
        $topics = [];

        foreach ($subject['kids'] ?? [] as $chapter) {
            if ($chapter['type'] !== 'chapter' || ($book->chapter_id !== null && $chapter['id'] !== $book->chapter_id)) {
                continue;
            }

            $chapters[(int) $chapter['id']] = true;
            $kids = [];

            foreach ($chapter['kids'] as $topic) {
                $topics[(int) $topic['id']] = (int) $chapter['id'];
                $kids[] = ['value' => 't'.$topic['id'], 'label' => (string) $topic['name']];
            }

            $groups[] = ['value' => 'c'.$chapter['id'], 'label' => (string) $chapter['name'], 'topics' => $kids];
        }

        return ['groups' => $groups, 'chapters' => $chapters, 'topics' => $topics];
    }

    /**
     * What the book drawers need, for render().
     *
     * @return array<string, mixed>
     */
    private function bookViewData(): array
    {
        $book = in_array($this->drawer, ['book', 'contents'], true) && $this->editingId !== null
            ? Document::query()->find($this->editingId)
            : null;

        $data = [
            'bookTarget' => $this->bookTarget(),
            'contentsBook' => null,
            'linkGroups' => [],
            'canMakeChapters' => false,
            'bookPageCount' => 0,
            'bookDrawerBook' => $book,
        ];

        if ($this->drawer === 'book') {
            $settings = app(ElibrarySettings::class);
            $data['maxBookPages'] = $settings->maxBookPages();
            $data['maxBookPageBytes'] = $settings->maxBookPageBytes();
            $server = $settings->serverUploadLimitBytes();
            // 10% headroom for the form's other fields and the multipart wrapping.
            $data['maxBatchBytes'] = $server === null ? null : (int) floor($server * 0.9);
            $data['bookPrompt'] = self::bookPrompt();
        }

        if ($this->drawer === 'contents' && $book !== null && $book->isBook()) {
            $data['contentsBook'] = $book;
            $data['linkGroups'] = $this->linkOptions($book)['groups'];
            $data['canMakeChapters'] = app(ElibraryBookLinks::class)->canMakeChapters($book);
            $data['bookPageCount'] = (int) $book->pages()->count();
        }

        return $data;
    }

    /**
     * How many pages each book in the list still lacks - a new book being
     * uploaded, or a ready one whose next part (Add pages) is half sent.
     *
     * @param  iterable<Document>|null  $docs
     * @return array<int, int> document id => missing pages
     */
    private function bookMissingCounts(?iterable $docs): array
    {
        $books = app(ElibraryBooks::class);
        $missing = [];

        foreach ($docs ?? [] as $doc) {
            if ($doc->isBook()) {
                $missing[$doc->id] = count($books->missingPages($doc));
            }
        }

        return $missing;
    }

    /** The prompt for claude.ai (plan 7.1): the part of the file above its "---" line. */
    public static function bookPrompt(): string
    {
        $file = resource_path('elibrary/book-zip-prompt.md');
        $text = is_file($file) ? (string) file_get_contents($file) : '';
        $cut = preg_split('/^---\s*$/m', $text, 2);

        return trim($cut[0] ?? $text);
    }
}
