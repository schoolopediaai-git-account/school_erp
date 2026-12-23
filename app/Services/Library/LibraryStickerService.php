<?php

namespace App\Services\Library;

use App\Exceptions\DomainRefusal;
use App\Models\Library\Library;
use App\Models\Library\LibraryCopy;
use App\Support\Barcode\Code128;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Book-number stickers (LIBRARY_PLAN.md §4.2; L-11): an A4 sheet of 24
 * stickers, 3 across and 8 down (70 x 37 mm - the common "24 labels" sheet),
 * each with the library's name, the title cut short, and the book number as
 * a Code 128 barcode with the number printed under it. Any barcode scanner
 * reads Code 128 as typed text, so the counter's search box takes a scan
 * exactly as it takes typing.
 *
 * The barcode is drawn by App\Support\Barcode\Code128 (shared with the ID
 * cards), as a small PNG with GD: no barcode package, and a PNG keeps a sheet
 * of hundreds of stickers quick for dompdf.
 *
 * Which copies: those added today, a range of book numbers, the books ticked
 * on the list, or chosen copies. Lost and withdrawn copies are left out
 * unless chosen one by one - they are not on the shelf to stick anything on.
 */
class LibraryStickerService
{
    public const MODE_TODAY = 'today';

    public const MODE_RANGE = 'range';

    public const MODE_BOOKS = 'books';

    public const MODE_COPIES = 'copies';

    public const MODES = [self::MODE_TODAY, self::MODE_RANGE, self::MODE_BOOKS, self::MODE_COPIES];

    public const PER_SHEET = 24;

    public const COLUMNS = 3;

    /** Stickers in one PDF, at most - 40 sheets. */
    public const MAX = 960;

    /**
     * The copies a choice means, in book-number order.
     *
     * @param  array{mode?: string, from?: string, to?: string, books?: list<int>, copies?: list<int>}  $choice
     * @return Collection<int, LibraryCopy>
     */
    public function copies(Library $library, array $choice): Collection
    {
        $mode = $choice['mode'] ?? self::MODE_TODAY;
        $query = LibraryCopy::query()->where('library_id', $library->id)->with('book');

        if ($mode !== self::MODE_COPIES) {
            $query->whereNotIn('status', [LibraryCopy::STATUS_LOST, LibraryCopy::STATUS_WITHDRAWN]);
        }

        switch ($mode) {
            case self::MODE_TODAY:
                // Today in India - the clock the rows are written in (no UTC).
                $start = Carbon::now('Asia/Kolkata')->startOfDay();
                $query->whereBetween('created_at', [$start, $start->copy()->endOfDay()]);
                break;

            case self::MODE_BOOKS:
                $query->whereIn('library_book_id', array_map('intval', $choice['books'] ?? []) ?: [0]);
                break;

            case self::MODE_COPIES:
                $query->whereIn('id', array_map('intval', $choice['copies'] ?? []) ?: [0]);
                break;

            case self::MODE_RANGE:
                return $this->limit($this->inRange($query, (string) ($choice['from'] ?? ''), (string) ($choice['to'] ?? '')));

            default:
                throw DomainRefusal::forField('mode', __('Choose which books to print.'));
        }

        return $this->limit($this->ordered($query->get()));
    }

    /**
     * The sticker sheet as a PDF. $start is the first unused sticker on a
     * sheet somebody has already peeled a few from (1 = a fresh sheet).
     *
     * @param  Collection<int, LibraryCopy>  $copies
     */
    public function pdf(Library $library, Collection $copies, int $start = 1): \Barryvdh\DomPDF\PDF
    {
        $start = max(1, min(self::PER_SHEET, $start));
        $slots = array_fill(0, $start - 1, null);

        foreach ($copies as $copy) {
            $slots[] = [
                'number' => $copy->accession_no,
                'title' => Str::limit((string) $copy->book?->title, 38),
                'rack' => $copy->book?->rack,
                'barcode' => Code128::png($copy->accession_no),
            ];
        }

        return Pdf::loadView('pdf.library-stickers', [
            'library' => $library,
            'sheets' => array_chunk($slots, self::PER_SHEET),
            'columns' => self::COLUMNS,
        ])->setPaper('a4', 'portrait');
    }

    /**
     * Book numbers from one to the other, both with the same prefix -
     * P-0010 to P-0050, or 101 to 150 for a school's plain numbers.
     *
     * @param  Builder<LibraryCopy>  $query
     * @return Collection<int, LibraryCopy>
     */
    private function inRange(Builder $query, string $from, string $to): Collection
    {
        $from = trim($from);
        $to = trim($to) === '' ? $from : trim($to);

        if ($from === '') {
            throw DomainRefusal::forField('from', __('Type the first book number.'));
        }

        [$prefixFrom, $low] = $this->split($from);
        [$prefixTo, $high] = $this->split($to);

        if ($low === null || $high === null || mb_strtolower($prefixFrom) !== mb_strtolower($prefixTo)) {
            throw DomainRefusal::forField('from', __('Both book numbers must start the same way and end in a number, like P-0010 to P-0050.'));
        }

        if ($low > $high) {
            [$low, $high] = [$high, $low];
        }

        if ($prefixFrom !== '') {
            $query->where('accession_no', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $prefixFrom).'%');
        }

        return $this->ordered($query->get()->filter(function (LibraryCopy $copy) use ($prefixFrom, $low, $high) {
            [$prefix, $number] = $this->split($copy->accession_no);

            return $number !== null && mb_strtolower($prefix) === mb_strtolower($prefixFrom) && $number >= $low && $number <= $high;
        }));
    }

    /** "P-0012" => ["P-", 12]; "101" => ["", 101]; "ABC" => ["ABC", null]. @return array{0: string, 1: int|null} */
    private function split(string $number): array
    {
        return preg_match('/^(.*?)(\d+)$/u', $number, $m) === 1 ? [$m[1], (int) $m[2]] : [$number, null];
    }

    /**
     * @param  Collection<int, LibraryCopy>  $copies
     * @return Collection<int, LibraryCopy>
     */
    private function ordered(Collection $copies): Collection
    {
        return $copies->sortBy([
            fn (LibraryCopy $a, LibraryCopy $b) => strlen($a->accession_no) <=> strlen($b->accession_no),
            fn (LibraryCopy $a, LibraryCopy $b) => strnatcasecmp($a->accession_no, $b->accession_no),
        ])->values();
    }

    /**
     * @param  Collection<int, LibraryCopy>  $copies
     * @return Collection<int, LibraryCopy>
     */
    private function limit(Collection $copies): Collection
    {
        if ($copies->count() > self::MAX) {
            throw DomainRefusal::forField('from', __(':count stickers are too many for one print. You can print up to :max at a time. Choose fewer books.', ['count' => $copies->count(), 'max' => self::MAX]));
        }

        return $copies;
    }
}
