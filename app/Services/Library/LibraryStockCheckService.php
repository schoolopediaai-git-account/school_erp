<?php

namespace App\Services\Library;

use App\Exceptions\DomainRefusal;
use App\Models\Library\Library;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryStockCheck;
use App\Models\Library\LibraryStockCheckScan;
use App\Support\Imports\Sheet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The year-end stock check (L-22, LIBRARY_PLAN.md §11.8).
 *
 * The librarian starts a check for the library, then scans (or types) the
 * book number of every copy on the shelves - over as many days as it takes;
 * every scan is kept. The copies the check expects to find are those that
 * should be in the library: available or damaged, not removed. A copy that
 * is out on loan, already lost or withdrawn is not looked for (a lost one
 * that turns up is reported as found again).
 *
 * At the end, the copies expected and never scanned are the "not found"
 * list; the check can mark them lost as it finishes.
 *
 * Like every library service it does not check LibraryScope; the screen does.
 */
class LibraryStockCheckService
{
    /** What a check looks for: the copies that should be on the shelf. */
    public const EXPECTED = [LibraryCopy::STATUS_AVAILABLE, LibraryCopy::STATUS_DAMAGED];

    public function __construct(private readonly LibraryBookService $books) {}

    /** The library's check still open, if one is. */
    public function current(Library $library): ?LibraryStockCheck
    {
        return LibraryStockCheck::query()->where('library_id', $library->id)->whereNull('finished_at')->latest('id')->first();
    }

    /** The last check finished, for "last stock check: 31/03/2026". */
    public function lastFinished(Library $library): ?LibraryStockCheck
    {
        return LibraryStockCheck::query()->where('library_id', $library->id)->whereNotNull('finished_at')->latest('finished_at')->first();
    }

    /** Start a check - or carry on with the one already open. */
    public function start(Library $library): LibraryStockCheck
    {
        $open = $this->current($library);

        if ($open !== null) {
            return $open;
        }

        try {
            return LibraryStockCheck::create([
                'school_id' => $library->school_id,
                'library_id' => $library->id,
                'started_at' => now(),
                'started_by' => auth()->id(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Started at another desk a moment ago: that one.
            return $this->current($library) ?? throw new DomainRefusal(__('A book count is already going on for this library.'));
        }
    }

    /**
     * One book number scanned. Never refuses: the answer says what it was.
     *
     * @return array{result: string, no: string, title: ?string, status: ?string}
     *                                                                            result: found · again · was_lost · out · not_expected · other_library · removed · unknown
     */
    public function scan(LibraryStockCheck $check, string $bookNo): array
    {
        $bookNo = trim($bookNo);

        if (! $check->isOpen()) {
            throw new DomainRefusal(__('This book count is finished. Start a new count to scan again.'));
        }

        $copy = $bookNo === '' ? null : LibraryCopy::query()->withTrashed()->where('accession_no', $bookNo)->with(['book' => fn ($q) => $q->withTrashed(), 'library'])->first();

        $answer = fn (string $result) => [
            'result' => $result,
            'no' => $copy->accession_no ?? $bookNo,
            'title' => $copy?->book?->title,
            'status' => $copy?->status,
            'library' => $copy?->library?->name,
        ];

        if ($copy === null) {
            return $answer('unknown');
        }

        if ($copy->library_id !== $check->library_id) {
            return $answer('other_library');
        }

        if ($copy->trashed()) {
            return $answer('removed');
        }

        $made = LibraryStockCheckScan::query()->insertOrIgnore([
            'school_id' => $check->school_id,
            'library_stock_check_id' => $check->id,
            'library_copy_id' => $copy->id,
            'scanned_by' => auth()->id(),
            'scanned_at' => now(),
        ]);

        if ($made === 0) {
            return $answer('again');
        }

        return $answer(match ($copy->status) {
            LibraryCopy::STATUS_LOST => 'was_lost',
            LibraryCopy::STATUS_ISSUED => 'out',
            LibraryCopy::STATUS_WITHDRAWN => 'not_expected',
            default => 'found',
        });
    }

    /**
     * How far the check has got: copies expected, how many of them were
     * found, and the other scans.
     *
     * @return array{expected: int, found: int, missing: int, scans: int, out: int}
     */
    public function progress(LibraryStockCheck $check): array
    {
        $expected = $this->expectedQuery($check)->count();
        $found = $this->expectedQuery($check)->whereIn('library_copies.id', $this->scannedIds($check))->count();

        return [
            'expected' => $expected,
            'found' => $found,
            'missing' => $expected - $found,
            'scans' => LibraryStockCheckScan::query()->where('library_stock_check_id', $check->id)->count(),
            // Out on loan now: not looked for, and not missing.
            'out' => LibraryCopy::query()->where('library_id', $check->library_id)->where('status', LibraryCopy::STATUS_ISSUED)->count(),
        ];
    }

    /**
     * The copies expected and not scanned, by book number.
     *
     * @return Builder<LibraryCopy>
     */
    public function missingQuery(LibraryStockCheck $check): Builder
    {
        return $this->expectedQuery($check)
            ->whereNotIn('library_copies.id', $this->scannedIds($check))
            ->with(['book' => fn ($q) => $q->withTrashed()])
            ->orderBy('library_copies.accession_no');
    }

    /**
     * Finish the check. With $markLost, every copy still not found is marked
     * lost (refused for none; a copy lent out meanwhile is left alone).
     */
    public function finish(LibraryStockCheck $check, bool $markLost = false): LibraryStockCheck
    {
        return DB::transaction(function () use ($check, $markLost) {
            $locked = LibraryStockCheck::query()->whereKey($check->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isOpen()) {
                throw new DomainRefusal(__('This book count is already finished.'));
            }

            $marked = 0;

            if ($markLost) {
                foreach ($this->missingQuery($locked)->setEagerLoads([])->get() as $copy) {
                    $this->books->setCopyStatus($copy, LibraryCopy::STATUS_LOST);
                    $marked++;
                }
            }

            $locked->update([
                'finished_at' => now(),
                'finished_by' => auth()->id(),
                'marked_lost' => $marked,
            ]);

            return $locked;
        });
    }

    /** The not-found list as an Excel workbook. */
    public function download(LibraryStockCheck $check, string $fileName): StreamedResponse
    {
        $query = $this->missingQuery($check);

        $rows = (function () use ($query) {
            foreach ($query->lazy(500) as $copy) {
                yield [
                    $copy->accession_no,
                    (string) $copy->book?->title,
                    (string) $copy->book?->author,
                    (string) $copy->book?->rack,
                    LibraryCopy::statusLabel($copy->status),
                    $copy->book?->price !== null ? (float) $copy->book->price : null,
                ];
            }
        })();

        return Sheet::download($fileName, __('Not found on the shelf'), [
            __('Book number'), __('Title'), __('Author'), __('Shelf'), __('Status now'), __('Price'),
        ], $rows, letterhead: true);
    }

    /** @return Builder<LibraryCopy> */
    private function expectedQuery(LibraryStockCheck $check): Builder
    {
        return LibraryCopy::query()
            ->where('library_copies.library_id', $check->library_id)
            ->whereIn('library_copies.status', self::EXPECTED);
    }

    /** @return \Illuminate\Database\Query\Builder */
    private function scannedIds(LibraryStockCheck $check)
    {
        return DB::table('library_stock_check_scans')->where('library_stock_check_id', $check->id)->select('library_copy_id');
    }
}
