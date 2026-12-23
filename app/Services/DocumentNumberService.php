<?php

namespace App\Services;

use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The next number in a document series (ADR-010, M01-16).
 *
 * One counter row per (school, series, session), taken with SELECT ... FOR
 * UPDATE. Two clerks issuing at the same moment queue on the row, so they get
 * two different numbers - and because the counter moves inside the caller's
 * transaction, a document that fails to save rolls its number back with it:
 * the series has no gaps.
 *
 * That is also why it refuses to run outside a transaction. A lock taken in
 * autocommit mode is released the instant the SELECT ends, which is exactly
 * the MAX(id)+1 race this service exists to prevent.
 *
 * The transfer certificate register was the first series on it, the
 * character certificate register the second. Fee receipts
 * and admission numbers still keep their own locked copies of the pattern
 * (FeeCollectionService, StudentService) and move here in their own change.
 */
class DocumentNumberService
{
    public const TC = 'TC';

    /** Character certificates (M14-04): one register across sessions, like the TC's. */
    public const CHARACTER = 'CC';

    public function __construct(private readonly SchoolContext $context) {}

    /**
     * Take the next number. Null session: one series across every session.
     *
     * @throws LogicException when called outside a transaction
     */
    public function next(string $series, ?int $sessionId = null, ?int $schoolId = null): int
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('DocumentNumberService::next() must run inside the transaction that saves the document.');
        }

        $key = [
            'school_id' => $schoolId ?? $this->context->schoolId(),
            'series' => $series,
            'session_key' => $sessionId ?? 0,
        ];

        // The first number of a series makes its row. insertOrIgnore, so two
        // first numbers at once make one row between them and then queue on
        // its lock like any other pair.
        DB::table('document_sequences')->insertOrIgnore($key + [
            'last_value' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $row = DB::table('document_sequences')->where($key)->lockForUpdate()->first(['id', 'last_value']);

        $next = ((int) $row->last_value) + 1;

        DB::table('document_sequences')->where('id', $row->id)->update([
            'last_value' => $next,
            'updated_at' => now(),
        ]);

        return $next;
    }

    /** The number the next call would give - for a screen to show, never to use. */
    public function peek(string $series, ?int $sessionId = null, ?int $schoolId = null): int
    {
        return ((int) DB::table('document_sequences')->where([
            'school_id' => $schoolId ?? $this->context->schoolId(),
            'series' => $series,
            'session_key' => $sessionId ?? 0,
        ])->value('last_value')) + 1;
    }
}
