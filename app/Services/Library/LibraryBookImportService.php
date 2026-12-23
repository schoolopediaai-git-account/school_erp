<?php

namespace App\Services\Library;

use App\Exceptions\DomainRefusal;
use App\Exceptions\RowNotImported;
use App\Jobs\ImportLibraryBooks;
use App\Models\Library\Library;
use App\Models\Library\LibraryBook;
use App\Models\Library\LibraryBookImport;
use App\Models\Library\LibraryCopy;
use App\Models\User;
use App\Services\Imports\SheetImporter;
use App\Services\LookupService;
use App\Support\Imports\LookupMatcher;
use App\Support\Imports\NotImported;
use App\Support\Imports\Sheet;
use App\Support\Imports\SheetExport;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Queue\WebQueueRunner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Books from Excel (LIBRARY_PLAN.md §5; L-10). The upload, the chunked save
 * and the "Not imported" workbook are SheetImporter's, as for students and
 * staff; what is new here is the **preview** in between:
 *
 *   upload -> CHECKING -> PREVIEW -> (Save) -> QUEUED -> RUNNING -> DONE
 *
 * - **Checked before anything is saved.** check() reads every line on the
 *   queue and records what would happen: the good lines, the bad ones with a
 *   plain reason ("Title is empty."), the categories and languages that are
 *   not on the school's lists (with a "did you mean"), and the lines that
 *   only add copies to a book already there.
 * - **A value not on a list can be added from the preview** (addToList()),
 *   and the sheet is checked again.
 * - **Same book, more copies.** A line with the ISBN of a book already in the
 *   library - or its title and author - adds its copies to that book; so does
 *   a second line of the same book in the sheet.
 * - **Save writes the good lines only**, each in its own transaction, through
 *   LibraryBookService - the same save and the same book numbers as the Books
 *   screen. Each line is checked again as it is saved; anything that went
 *   wrong in between goes to the "Not imported" workbook with its reason.
 */
class LibraryBookImportService extends SheetImporter implements SheetExport
{
    /** The sheet's columns, in order, by English heading => what it is. */
    private const COLUMNS = [
        'Title' => 'title',
        'Author' => 'author',
        'Publisher' => 'publisher',
        'Edition' => 'edition',
        'Year' => 'published_year',
        'Category' => 'category_code',
        'Language' => 'language_code',
        'ISBN' => 'isbn',
        'Copies' => 'copies',
        'Rack' => 'rack',
        'Price' => 'price',
        'Book number' => 'book_numbers',
    ];

    /** Longest value each text column holds (the library_books columns). */
    private const LENGTHS = [
        'title' => 255,
        'author' => 191,
        'publisher' => 191,
        'edition' => 60,
        'isbn' => 20,
        'rack' => 60,
    ];

    /** The lists a value is matched on, by field. */
    private const LISTS = [
        'category_code' => 'library_category',
        'language_code' => 'library_language',
    ];

    /** Books that only gain copies, kept in the preview for showing - not all of them. */
    private const MATCHES_SHOWN = 50;

    private LookupMatcher $matcher;

    public function __construct(
        private readonly LibraryBookService $books,
        private readonly LookupCatalogue $catalogue,
        private readonly LookupService $lookupService,
    ) {
        $this->matcher = new LookupMatcher($catalogue);
    }

    // ============================================================ the sheet

    /** @return list<string> */
    public function labels(): array
    {
        return array_keys(self::COLUMNS);
    }

    /** @return list<string> */
    public function headings(): array
    {
        return array_map(fn (string $label) => __($label), $this->labels());
    }

    /** @return list<int> Title, the one column a book cannot be without. */
    public function requiredPositions(): array
    {
        return [0];
    }

    /** The sample workbook: the headings, Title marked as needed. */
    public function sample(): StreamedResponse
    {
        return $this->template();
    }

    // ============================================================ the steps

    /**
     * Take an uploaded sheet for a library and queue its check. Any preview
     * this person left unsaved is thrown away first.
     */
    public function start(UploadedFile $file, User $user, Library $library): LibraryBookImport
    {
        LibraryBookImport::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [LibraryBookImport::CHECKING, LibraryBookImport::PREVIEW])
            ->get()
            ->each(fn (LibraryBookImport $old) => $this->discard($old));

        $import = $this->begin($file, $user, [
            'library_id' => $library->id,
            'status' => LibraryBookImport::CHECKING,
        ]);
        assert($import instanceof LibraryBookImport);

        return $import;
    }

    /**
     * Read the whole sheet and write the preview: nothing is saved but the
     * bad lines (as rejects, to show and to download) and the counts.
     */
    public function check(LibraryBookImport $import): void
    {
        $library = Library::query()->find($import->library_id);

        if ($library === null) {
            $this->failed($import, __('The library for this file has been removed.'));

            return;
        }

        $this->matcher = new LookupMatcher($this->catalogue);
        $existing = $this->existingIndex($library);

        $headings = [];
        $columns = [];
        $rows = [];

        foreach (Sheet::rows($this->localFile($import)) as $number => $cells) {
            if ($number === 0) {
                $headings = array_map(fn ($cell) => (string) Sheet::text($cell), $cells);
                $columns = $this->columnsOf($cells);

                continue;
            }

            if (Sheet::isBlankRow($cells)) {
                continue;
            }

            $rows[$number] = ['cells' => $cells, ...$this->readRow($columns, $cells)];
        }

        // Book numbers already used anywhere in the school, asked once.
        $given = collect($rows)->pluck('numbers')->flatten()->unique()->values();
        $taken = $given->isEmpty() ? collect() : $given->chunk(500)->flatMap(
            fn (Collection $chunk) => LibraryCopy::query()->whereIn('accession_no', $chunk->all())->with('book:id,title')->get()
        )->keyBy(fn (LibraryCopy $c) => mb_strtolower($c->accession_no));

        $good = 0;
        $newBooks = 0;
        $addsCopies = 0;
        $copies = 0;
        $unknown = [];
        $matches = [];
        $rejects = [];
        $seenNumbers = [];
        $inSheet = ['isbn' => [], 'name' => []];

        foreach ($rows as $number => $row) {
            $problems = $row['problems'];

            foreach ($row['numbers'] as $n) {
                $key = mb_strtolower($n);

                if (isset($taken[$key])) {
                    $problems[] = __('Book number :no is already used for “:title”.', ['no' => $n, 'title' => $taken[$key]->book?->title ?? '—']);
                } elseif (isset($seenNumbers[$key])) {
                    $problems[] = __('Book number :no is also on line :line.', ['no' => $n, 'line' => $seenNumbers[$key] + 1]);
                }
            }

            foreach ($row['unknown'] as [$type, $value, $suggestion]) {
                $key = $type.'|'.Sheet::normal($value);
                $unknown[$key] ??= ['type' => $type, 'value' => $value, 'suggestion' => $suggestion, 'lines' => 0];
                $unknown[$key]['lines']++;
            }

            if ($problems !== []) {
                $rejects[] = [$number, implode("\n", $problems), $row['cells']];

                continue;
            }

            foreach ($row['numbers'] as $n) {
                $seenNumbers[mb_strtolower($n)] = $number;
            }

            $good++;
            $copies += $row['copies'];
            [$isbnKey, $nameKey] = $this->keys($row['data']);
            $match = ($isbnKey !== null ? ($existing['isbn'][$isbnKey] ?? null) : null) ?? ($existing['name'][$nameKey] ?? null);
            $sheetLine = ($isbnKey !== null ? ($inSheet['isbn'][$isbnKey] ?? null) : null) ?? ($inSheet['name'][$nameKey] ?? null);

            if ($match !== null || $sheetLine !== null) {
                $addsCopies++;

                if (count($matches) < self::MATCHES_SHOWN) {
                    $matches[] = [
                        'line' => $number + 1,
                        'title' => $row['data']['title'],
                        'copies' => $row['copies'],
                        'to' => $match ?? $row['data']['title'],
                        'line_of' => $match === null ? $sheetLine + 1 : null,
                    ];
                }
            } else {
                $newBooks++;

                if ($isbnKey !== null) {
                    $inSheet['isbn'][$isbnKey] = $number;
                }

                $inSheet['name'][$nameKey] = $number;
            }
        }

        $width = max(count($headings), 1);

        DB::transaction(function () use ($import, $rejects, $width, $good, $newBooks, $addsCopies, $copies, $unknown, $matches, $columns) {
            $import->rejects()->delete();

            foreach (array_chunk($rejects, 500) as $chunk) {
                $now = now();
                $import->rejects()->insert(array_map(fn (array $r) => [
                    'library_book_import_id' => $import->id,
                    'row_number' => $r[0],
                    'reason' => Str::limit($r[1], 495),
                    'cells' => json_encode(array_slice(array_map(fn ($cell) => Sheet::text($cell), array_pad($r[2], $width, null)), 0, $width)),
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }

            $import->update([
                'status' => LibraryBookImport::PREVIEW,
                'total_rows' => $good + count($rejects),
                'error' => null,
                'preview' => [
                    'good' => $good,
                    'bad' => count($rejects),
                    'new_books' => $newBooks,
                    'adds_copies' => $addsCopies,
                    'copies' => $copies,
                    'unknown' => array_values($unknown),
                    'matches' => $matches,
                    'title_position' => ($p = array_search('Title', $columns, true)) === false ? null : $p,
                ],
            ]);
        });
    }

    /** Check the sheet again - after a value was added to a list. */
    public function recheck(LibraryBookImport $import): void
    {
        if ($import->status !== LibraryBookImport::PREVIEW) {
            throw new DomainRefusal(__('This file is not waiting to be saved any more.'));
        }

        $import->update(['status' => LibraryBookImport::CHECKING]);
        $this->dispatchRun($import->id);
    }

    /**
     * "Add ‘Comics’ to the list?" - put a value from the sheet on the
     * school's list, then check the sheet again.
     */
    public function addToList(LibraryBookImport $import, string $type, string $value): void
    {
        if (! in_array($type, self::LISTS, true)) {
            throw new DomainRefusal(__('Books cannot use that list.'));
        }

        if ($this->matcher->code($type, $value) === null) {
            $this->lookupService->addSchoolValue($type, Str::limit(trim($value), 100, ''));
            $this->catalogue->forget();
            $this->matcher = new LookupMatcher($this->catalogue);
        }

        $this->recheck($import);
    }

    /** Save the good lines: the import goes on the queue. */
    public function confirm(LibraryBookImport $import): void
    {
        DB::transaction(function () use ($import) {
            $locked = LibraryBookImport::query()->whereKey($import->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== LibraryBookImport::PREVIEW) {
                throw new DomainRefusal(__('This file is not waiting to be saved any more.'));
            }

            if ((int) ($locked->preview['good'] ?? 0) === 0) {
                throw new DomainRefusal(__('No line of this file can be saved yet. Fix the lines in red and upload it again.'));
            }

            if (LibraryBookImport::query()->whereIn('status', [LibraryBookImport::QUEUED, LibraryBookImport::RUNNING])->exists()) {
                throw new DomainRefusal(__('Another file of books is still being saved. Wait for it to finish, then save this one.'));
            }

            // The preview's red lines are rebuilt by the save itself.
            $locked->rejects()->delete();
            $locked->update(['status' => LibraryBookImport::QUEUED, 'next_row' => 1, 'processed_rows' => 0]);
        });

        $import->refresh();
        $this->dispatchRun($import->id);
    }

    /** Throw a preview away: the row, its lines and the uploaded file. */
    public function discard(LibraryBookImport $import): void
    {
        if (! $import->isPreviewing()) {
            throw new DomainRefusal(__('Only a file that is not saved yet can be cancelled.'));
        }

        Storage::disk($import->disk)->delete($import->path);
        $import->rejects()->delete();
        $import->delete();
    }

    /**
     * The preview's red lines as the "not imported" workbook (NotImported):
     * the sheet's own columns and a "Why not imported" column - to correct
     * and upload again.
     */
    public function badLines(LibraryBookImport $import): StreamedResponse
    {
        $headings = $this->headingsOf($import);

        return NotImported::stream($this->baseName($import), $this->sheetName(), $headings, $this->rejectedRows($import, count($headings)));
    }

    /** The "Not imported" workbook of a finished import. */
    public function notImported(LibraryBookImport $import): StreamedResponse
    {
        if (! $import->hasRejectsFile()) {
            throw new DomainRefusal(__('Every line of this file was saved.'));
        }

        return Storage::disk($import->disk)->download((string) $import->rejects_path, $this->baseName($import).'-not-imported.xlsx');
    }

    /** The sheet this person is previewing in these libraries, if any. @param list<int> $libraryIds */
    public function pending(User $user, array $libraryIds): ?LibraryBookImport
    {
        return LibraryBookImport::query()
            ->where('user_id', $user->id)
            ->whereIn('library_id', $libraryIds ?: [0])
            ->whereIn('status', [LibraryBookImport::CHECKING, LibraryBookImport::PREVIEW])
            ->latest('id')
            ->first();
    }

    /**
     * The latest saved (or saving) imports of these libraries.
     *
     * @param  list<int>  $libraryIds
     * @return Collection<int, LibraryBookImport>
     */
    public function recentFor(array $libraryIds, int $limit = 10): Collection
    {
        return LibraryBookImport::query()
            ->with(['user', 'library'])
            ->whereIn('library_id', $libraryIds ?: [0])
            ->whereNotIn('status', [LibraryBookImport::CHECKING, LibraryBookImport::PREVIEW])
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    // ===================================================== SheetImporter

    protected function export(): SheetExport
    {
        return $this;
    }

    protected function importModel(): string
    {
        return LibraryBookImport::class;
    }

    protected function dispatchRun(int $importId): void
    {
        ImportLibraryBooks::dispatch($importId)->onQueue(self::QUEUE)->onConnection(WebQueueRunner::connection());
    }

    protected function folder(): string
    {
        return 'imports/library-books';
    }

    protected function sheetName(): string
    {
        return __('Books');
    }

    protected function templateName(): string
    {
        return 'library-books-sample.xlsx';
    }

    protected function noHeadingsMessage(string $headings): string
    {
        return __('The first row must have the column names, like :headings. Start from the sample file.', ['headings' => $headings]);
    }

    protected function noRowsMessage(): string
    {
        return __('This file has column names but no books under them.');
    }

    protected function columnFor(string $label): ?string
    {
        return self::COLUMNS[$label] ?? null;
    }

    /**
     * @param  LibraryBookImport  $import
     * @param  list<string>  $headings
     * @param  array<int, string>  $columns
     * @param  list<mixed>  $cells
     * @return 'created'|'updated'
     */
    protected function saveRow(Model $import, array $headings, array $columns, array $cells): string
    {
        $row = $this->readRow($columns, $cells);

        if ($row['problems'] !== []) {
            throw new RowNotImported(implode("\n", $row['problems']));
        }

        $libraryId = $import->library_id;
        $book = $this->findExisting($libraryId, $row['data']);
        $outcome = $book === null ? 'created' : 'updated';

        try {
            if ($book === null) {
                $book = $this->books->save(null, [...$row['data'], 'library_id' => $libraryId]);

                if ($book->created_by === null && $import->user_id !== null) {
                    $book->forceFill(['created_by' => $import->user_id, 'updated_by' => $import->user_id])->saveQuietly();
                }
            }

            $made = $this->books->addCopies($book, $row['copies'], $row['numbers']);
        } catch (ValidationException $e) {
            throw new RowNotImported(collect($e->errors())->flatten()->implode(' '));
        } catch (DomainRefusal $e) {
            throw new RowNotImported($e->getMessage());
        }

        // scope-exempt: the import's own row, by id - the queue has no school in context.
        LibraryBookImport::query()->withoutGlobalScopes()->whereKey($import->id)->increment('copies_count', $made->count());

        return $outcome;
    }

    // ============================================================ internals

    /**
     * One line of the sheet, read: the book's fields, its copies and book
     * numbers, and every problem with it in plain words. Values not on a
     * list are also returned on their own, for the preview's "add it?".
     *
     * @param  array<int, string>  $columns
     * @param  list<mixed>  $cells
     * @return array{data: array<string, string|null>, copies: int, numbers: list<string>, problems: list<string>, unknown: list<array{0: string, 1: string, 2: string|null}>}
     */
    private function readRow(array $columns, array $cells): array
    {
        $data = ['title' => null];
        $copies = 1;
        $numbers = [];
        $problems = [];
        $unknown = [];
        $titleTooLong = false;

        foreach ($columns as $position => $label) {
            $field = self::COLUMNS[$label] ?? null;
            $raw = $cells[$position] ?? null;
            $value = Sheet::text($raw);

            if ($field === null || $value === null) {
                continue;
            }

            switch ($field) {
                case 'category_code':
                case 'language_code':
                    $type = self::LISTS[$field];
                    $code = $this->matcher->code($type, $value);

                    if ($code === null) {
                        $suggestion = $this->suggest($type, $value);
                        $unknown[] = [$type, $value, $suggestion];
                        $problems[] = $suggestion !== null
                            ? __(':column “:value” is not on your list. Did you mean “:suggestion”?', ['column' => __($label), 'value' => $value, 'suggestion' => $suggestion])
                            : __(':column “:value” is not on your list yet.', ['column' => __($label), 'value' => $value]);
                    } else {
                        $data[$field] = $code;
                    }
                    break;

                case 'published_year':
                    $year = Sheet::number($raw, 1500, (int) date('Y') + 1);

                    if ($year === null) {
                        $problems[] = __('Year “:value” is wrong. Type a year from 1500 to :max.', ['value' => $value, 'max' => (int) date('Y') + 1]);
                    } else {
                        $data[$field] = $year;
                    }
                    break;

                case 'price':
                    $price = Sheet::money($raw);

                    if ($price === null || (float) $price > 9999999) {
                        $problems[] = __('Price “:value” is wrong. Type an amount, like 250.', ['value' => $value]);
                    } else {
                        $data[$field] = $price;
                    }
                    break;

                case 'copies':
                    $n = Sheet::number($raw, 1, LibraryBookService::MAX_COPIES);

                    if ($n === null) {
                        $problems[] = __('Copies “:value” is wrong. Type a whole number from 1 to :max.', ['value' => $value, 'max' => LibraryBookService::MAX_COPIES]);
                    } else {
                        $copies = (int) $n;
                    }
                    break;

                case 'book_numbers':
                    $numbers = array_values(array_filter(array_map('trim', preg_split('/[,;\r\n]+/', $value) ?: []), fn ($n) => $n !== ''));
                    $seen = [];

                    foreach ($numbers as $n) {
                        if (mb_strlen($n) > 30) {
                            $problems[] = __('Book number :no is too long. Use 30 letters or fewer.', ['no' => $n]);
                        } elseif (isset($seen[mb_strtolower($n)])) {
                            $problems[] = __('Book number :no is typed twice.', ['no' => $n]);
                        }

                        $seen[mb_strtolower($n)] = true;
                    }
                    break;

                default:
                    $max = self::LENGTHS[$field] ?? 255;

                    if (mb_strlen($value) > $max) {
                        $titleTooLong = $titleTooLong || $field === 'title';
                        $problems[] = __(':column is too long. Use :max letters or fewer.', ['column' => __($label), 'max' => $max]);
                    } else {
                        $data[$field] = $value;
                    }
            }
        }

        if (($data['title'] ?? null) === null && ! $titleTooLong) {
            array_unshift($problems, __('Title is empty. Every book needs a title.'));
        }

        if (count($numbers) > $copies) {
            $copies = count($numbers);
        }

        if ($copies > LibraryBookService::MAX_COPIES) {
            $problems[] = __('You can add up to :max copies at one time.', ['max' => LibraryBookService::MAX_COPIES]);
        }

        return ['data' => $data, 'copies' => $copies, 'numbers' => $numbers, 'problems' => $problems, 'unknown' => $unknown];
    }

    /** The list value a misspelling most likely meant - "Sciense" => "Science". */
    private function suggest(string $type, string $value): ?string
    {
        $needle = Sheet::normal($value);
        $best = null;
        $bestDistance = PHP_INT_MAX;

        foreach ($this->catalogue->options($type) as $name) {
            $distance = levenshtein($needle, Sheet::normal($name));

            if ($distance < $bestDistance) {
                [$best, $bestDistance] = [$name, $distance];
            }
        }

        return $best !== null && $bestDistance <= max(2, (int) floor(mb_strlen($needle) / 4)) ? $best : null;
    }

    /**
     * How a book is recognised: its ISBN without dashes or spaces, and its
     * title with its author.
     *
     * @param  array<string, string|null>  $data
     * @return array{0: string|null, 1: string}
     */
    private function keys(array $data): array
    {
        $isbn = $this->isbnKey($data['isbn'] ?? null);

        return [$isbn, Sheet::normal((string) ($data['title'] ?? '')).'|'.Sheet::normal((string) ($data['author'] ?? ''))];
    }

    private function isbnKey(?string $isbn): ?string
    {
        $key = strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', (string) $isbn));

        return $key === '' ? null : $key;
    }

    /**
     * The library's books, by ISBN and by title + author, for the preview.
     *
     * @return array{isbn: array<string, string>, name: array<string, string>}
     */
    private function existingIndex(Library $library): array
    {
        $index = ['isbn' => [], 'name' => []];

        LibraryBook::query()
            ->where('library_id', $library->id)
            ->select(['id', 'title', 'author', 'isbn'])
            ->lazyById(1000)
            ->each(function (LibraryBook $book) use (&$index) {
                [$isbn, $name] = $this->keys(['title' => $book->title, 'author' => $book->author, 'isbn' => $book->isbn]);

                if ($isbn !== null) {
                    $index['isbn'][$isbn] ??= $book->title;
                }

                $index['name'][$name] ??= $book->title;
            });

        return $index;
    }

    /** @param  array<string, string|null>  $data */
    private function findExisting(int $libraryId, array $data): ?LibraryBook
    {
        $base = fn (): Builder => LibraryBook::query()->where('library_id', $libraryId);
        $isbn = $this->isbnKey($data['isbn'] ?? null);

        if ($isbn !== null) {
            // Raw for the comparison only: ISBNs are written with and without dashes.
            $found = $base()->whereRaw("UPPER(REPLACE(REPLACE(isbn, '-', ''), ' ', '')) = ?", [$isbn])->orderBy('id')->first();

            if ($found !== null) {
                return $found;
            }
        }

        $author = $data['author'] ?? null;

        return $base()
            ->where('title', $data['title'])
            ->where(fn (Builder $q) => $author === null ? $q->whereNull('author')->orWhere('author', '') : $q->where('author', $author))
            ->orderBy('id')
            ->first();
    }

    /** @return list<string> the uploaded sheet's own heading row */
    private function headingsOf(LibraryBookImport $import): array
    {
        foreach (Sheet::rows($this->localFile($import)) as $cells) {
            return array_map(fn ($cell) => (string) Sheet::text($cell), $cells);
        }

        return $this->headings();
    }

    private function localFile(LibraryBookImport $import): string
    {
        $disk = Storage::disk($import->disk);

        if (! $disk->exists($import->path)) {
            throw new DomainRefusal(__('The file you uploaded is gone. Please upload it again.'));
        }

        return $disk->path($import->path);
    }

    private function baseName(LibraryBookImport $import): string
    {
        return Str::slug(pathinfo($import->original_name, PATHINFO_FILENAME)) ?: 'books';
    }
}
