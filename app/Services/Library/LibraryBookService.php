<?php

namespace App\Services\Library;

use App\Exceptions\DomainRefusal;
use App\Models\Library\Library;
use App\Models\Library\LibraryBook;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryIssue;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Books and their copies (LIBRARY_PLAN.md §4): a title, the physical copies
 * of it on the shelf, and each copy's book number (accession number).
 *
 * **Book numbers.** A copy gets the library's prefix and the next number -
 * P-0001, P-0002 - or the number the school already wrote in its register.
 * Either way a number is unique across the school, so a scan at any counter
 * finds one copy. The next number is one past the highest number of that
 * prefix ever given, removed copies included, so a number is never handed
 * out twice; it is worked out while the library's row is locked, so two
 * people adding copies at once queue rather than collide.
 *
 * Which library a caller may touch is LibraryScope's question, asked by the
 * screen or endpoint before it calls in here; the Excel import runs as a job
 * with no login and calls the same methods.
 */
class LibraryBookService
{
    /** Copies added in one go, at most - a typo of 5000 for 50 should not fill a shelf. */
    public const MAX_COPIES = 500;

    /** Digits after the prefix: P-0001. More appear by themselves past 9999. */
    private const PAD = 4;

    public function __construct(private readonly LookupCatalogue $lookups) {}

    /**
     * A book's fields, unprefixed.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'library_id' => ['required', 'integer', Rule::exists('libraries', 'id')->whereNull('deleted_at')],
            'title' => ['required', 'string', 'max:255'],
            'author' => ['nullable', 'string', 'max:191'],
            'publisher' => ['nullable', 'string', 'max:191'],
            'edition' => ['nullable', 'string', 'max:60'],
            'published_year' => ['nullable', 'integer', 'min:1500', 'max:'.((int) date('Y') + 1)],
            'isbn' => ['nullable', 'string', 'max:20'],
            'category_code' => ['nullable', Rule::in($this->lookups->codes('library_category'))],
            'language_code' => ['nullable', Rule::in($this->lookups->codes('library_language'))],
            'rack' => ['nullable', 'string', 'max:60'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Add or change a book. Moving a book to the other library moves its
     * copies with it - refused while one of them is out.
     *
     * @param  array<string, mixed>  $data  the fields of rules()
     */
    public function save(?LibraryBook $book, array $data): LibraryBook
    {
        $values = Validator::make($data, $this->rules(), [], [
            'library_id' => __('library'),
            'category_code' => __('category'),
            'language_code' => __('language'),
            'published_year' => __('year'),
        ])->validate();

        $values = array_map(fn ($v) => is_string($v) && trim($v) === '' ? null : (is_string($v) ? trim($v) : $v), $values);
        $values['library_id'] = (int) $values['library_id'];

        return DB::transaction(function () use ($book, $values) {
            if ($book !== null && $book->library_id !== $values['library_id']) {
                $out = LibraryIssue::query()->open()
                    ->whereIn('library_copy_id', $book->copies()->select('id'))
                    ->count();

                if ($out > 0) {
                    throw DomainRefusal::forField('library_id', __('A copy of this book is given out. Take it back first, then move the book to another library.'));
                }

                $book->copies()->update(['library_id' => $values['library_id']]);
            }

            $book ??= new LibraryBook(['created_by' => auth()->id()]);
            $book->fill([...$values, 'updated_by' => auth()->id()])->save();

            return $book;
        });
    }

    /**
     * Put copies of a book on the shelf. The given book numbers are used
     * first, as written; the rest of $count get the next automatic numbers.
     *
     * @param  list<string>  $accessionNos  numbers from the school's own register
     * @return Collection<int, LibraryCopy>
     */
    public function addCopies(LibraryBook $book, int $count, array $accessionNos = [], ?string $acquiredOn = null): Collection
    {
        $given = array_values(array_filter(array_map(fn ($n) => trim((string) $n), $accessionNos), fn ($n) => $n !== ''));
        $count = max($count, count($given));

        if ($count < 1) {
            throw DomainRefusal::forField('copies', __('Add at least one copy.'));
        }

        if ($count > self::MAX_COPIES) {
            throw DomainRefusal::forField('copies', __('You can add up to :max copies at one time.', ['max' => self::MAX_COPIES]));
        }

        $this->refuseBadNumbers($given);

        try {
            return DB::transaction(function () use ($book, $count, $given, $acquiredOn) {
                // The library's row is the lock: two people adding copies to
                // the same library take numbers one after the other.
                $library = Library::query()->whereKey($book->library_id)->lockForUpdate()->firstOrFail();

                $this->refuseTakenNumbers($given);

                $make = fn (string $number) => LibraryCopy::create([
                    'library_id' => $library->id,
                    'library_book_id' => $book->id,
                    'accession_no' => $number,
                    'status' => LibraryCopy::STATUS_AVAILABLE,
                    'acquired_on' => $acquiredOn,
                ]);

                // The given numbers first, so a typed P-0120 moves the
                // series on before the automatic ones are counted.
                $copies = collect($given)->map($make);
                $next = $this->highestNumber($library) + 1;

                for ($i = count($given); $i < $count; $i++) {
                    $copies->push($make($this->format($library, $next++)));
                }

                return $copies;
            });
        } catch (UniqueConstraintViolationException) {
            throw DomainRefusal::forField('accession_nos', __('Someone just used one of these book numbers. Please try again.'));
        }
    }

    /** The number the next automatic copy would get - for a screen to show. */
    public function nextAccessionNo(Library $library): string
    {
        return $this->format($library, $this->highestNumber($library) + 1);
    }

    /**
     * Mark a copy lost, damaged or withdrawn, or back on the shelf. A copy
     * that is out changes only at the counter, where its issue is closed.
     */
    public function setCopyStatus(LibraryCopy $copy, string $status): LibraryCopy
    {
        if (! in_array($status, LibraryCopy::STATUSES, true)) {
            throw DomainRefusal::forField('status', __('Please choose a correct option for this book.'));
        }

        if ($status === LibraryCopy::STATUS_ISSUED) {
            throw DomainRefusal::forField('status', __('To mark a book as given out, give it at the Counter.'));
        }

        return DB::transaction(function () use ($copy, $status) {
            $locked = LibraryCopy::query()->whereKey($copy->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === LibraryCopy::STATUS_ISSUED) {
                throw DomainRefusal::forField('status', __('Book :no is given out. Take it back at the Counter first. You can mark it lost or damaged there.', ['no' => $locked->accession_no]));
            }

            $locked->update(['status' => $status]);

            return $copy->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** Remove one copy (soft). Refused while it is out. */
    public function removeCopy(LibraryCopy $copy): void
    {
        DB::transaction(function () use ($copy) {
            $locked = LibraryCopy::query()->whereKey($copy->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === LibraryCopy::STATUS_ISSUED) {
                throw new DomainRefusal(__('Book :no is given out. Take it back before removing it.', ['no' => $locked->accession_no]));
            }

            $locked->delete();
        });
    }

    /** Remove a book and all its copies (soft). Refused while a copy is out. */
    public function removeBook(LibraryBook $book): void
    {
        DB::transaction(function () use ($book) {
            $copies = LibraryCopy::query()->where('library_book_id', $book->id)->lockForUpdate()->get();
            $out = $copies->where('status', LibraryCopy::STATUS_ISSUED)->count();

            if ($out > 0) {
                throw new DomainRefusal(trans_choice(
                    '{1}A copy of this book is given out. Take it back before removing the book.|[2,*]:count copies of this book are given out. Take them back before removing the book.',
                    $out,
                    ['count' => $out],
                ));
            }

            $copies->each->delete();
            $book->delete();
        });
    }

    /**
     * The copy with this book number, in any library of the school - the
     * counter scans it and then tells the librarian if it is the other
     * library's. Removed copies are not found.
     */
    public function findCopy(string $accessionNo): ?LibraryCopy
    {
        $accessionNo = trim($accessionNo);

        return $accessionNo === '' ? null : LibraryCopy::query()->where('accession_no', $accessionNo)->first();
    }

    /**
     * One library's books for a list (Books screen, L-09): each with its
     * copies counted - all of them, and those on the shelf.
     *
     * The search box takes a title, an author, an ISBN or a book number.
     * Title and author are matched two ways at once: LIKE, so "Ra" finds
     * Ramayana, and the FULLTEXT index for words of three letters and more,
     * so "Premchand Godan" finds Godan by Premchand in either order.
     *
     * @param  array{search?: string, category?: string, language?: string, status?: string}  $filters
     * @return Builder<LibraryBook>
     */
    public function catalogue(Library $library, array $filters = []): Builder
    {
        $query = LibraryBook::query()
            ->where('library_id', $library->id)
            ->withCount([
                'copies',
                'copies as available_count' => fn (Builder $q) => $q->where('status', LibraryCopy::STATUS_AVAILABLE),
            ]);

        $term = trim((string) ($filters['search'] ?? ''));

        if ($term !== '') {
            $like = str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $term);
            $words = array_values(array_filter(
                preg_split('/[^\p{L}\p{N}]+/u', $term) ?: [],
                fn (string $w) => mb_strlen($w) >= 3,
            ));

            $query->where(function (Builder $q) use ($term, $like, $words) {
                $q->where('title', 'like', "%{$like}%")
                    ->orWhere('author', 'like', "%{$like}%")
                    ->orWhere('isbn', $term)
                    ->orWhereIn('id', LibraryCopy::query()->select('library_book_id')->where('accession_no', 'like', "{$like}%"));

                if ($words !== []) {
                    $q->orWhereFullText(['title', 'author'], implode(' ', array_map(fn (string $w) => '+'.$w.'*', $words)), ['mode' => 'boolean']);
                }
            });
        }

        if (($filters['category'] ?? '') !== '') {
            $query->where('category_id', $this->lookups->id('library_category', $filters['category']) ?? 0);
        }

        if (($filters['language'] ?? '') !== '') {
            $query->where('language_id', $this->lookups->id('library_language', $filters['language']) ?? 0);
        }

        if (in_array($filters['status'] ?? '', LibraryCopy::STATUSES, true)) {
            $query->whereHas('copies', fn (Builder $q) => $q->where('status', $filters['status']));
        }

        return $query->orderBy('title')->orderBy('id');
    }

    private function format(Library $library, int $number): string
    {
        return $library->code.'-'.str_pad((string) $number, self::PAD, '0', STR_PAD_LEFT);
    }

    /**
     * The highest number given under this library's prefix, removed copies
     * included, so none is reused. A typed number of the same shape (P-0120)
     * counts too: the series carries on after it.
     *
     * One indexed MAX() on the parts each copy keeps of its number
     * (LibraryCopy::numberParts) - cheap however many copies there are, so a
     * 5,000-book import does not slow down row by row. Called under the
     * library's row lock when numbers are handed out (addCopies).
     */
    private function highestNumber(Library $library): int
    {
        // scope-exempt: removed copies keep their numbers out of the series;
        // the where() pins it to this school.
        return (int) LibraryCopy::query()
            ->withoutGlobalScopes()
            ->where('school_id', $library->school_id)
            ->where('number_prefix', mb_strtolower($library->code.'-'))
            ->max('number_seq');
    }

    /** @param  list<string>  $given */
    private function refuseBadNumbers(array $given): void
    {
        foreach ($given as $number) {
            if (mb_strlen($number) > 30) {
                throw DomainRefusal::forField('accession_nos', __('Book number :no is too long. Use 30 letters or fewer.', ['no' => $number]));
            }
        }

        $seen = [];

        foreach ($given as $number) {
            $key = mb_strtolower($number);

            if (isset($seen[$key])) {
                throw DomainRefusal::forField('accession_nos', __('Book number :no is typed twice.', ['no' => $number]));
            }

            $seen[$key] = true;
        }
    }

    /** @param  list<string>  $given */
    private function refuseTakenNumbers(array $given): void
    {
        if ($given === []) {
            return;
        }

        $taken = LibraryCopy::query()->whereIn('accession_no', $given)->with('book')->first();

        if ($taken !== null) {
            throw DomainRefusal::forField('accession_nos', __('Book number :no is already used for “:title”.', [
                'no' => $taken->accession_no,
                'title' => $taken->book?->title ?? '—',
            ]));
        }
    }
}
