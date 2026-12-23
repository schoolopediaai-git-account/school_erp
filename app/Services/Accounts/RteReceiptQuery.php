<?php

namespace App\Services\Accounts;

use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;

/**
 * What the government has paid towards RTE claims, read from the books
 * (RTE claims plan, docs/design/rte-claim-received-plan.md §1-2).
 *
 * The one door the fee side (Student fees -> RTE claims) uses to see the
 * money: it never reads the voucher tables itself (ADR-008).
 *
 * A **counted line** is a voucher line on the RTE fee income ledger (found
 * by system_key, never by name) whose voucher is a Receipt (RV), posted, and
 * not a reversal. A cancelled receipt is no longer posted, and its reversal
 * is a reversal, so neither counts. A Journal on the ledger does not count.
 * A line's amount is credit - debit. The session is the line's
 * academic_session_id - "RTE claim for session" on the receipt; null on an
 * RTE receipt entered before the field existed.
 *
 * Scoped to the current school (SchoolContext). Amounts are two-decimal
 * strings, summed with bcmath.
 */
class RteReceiptQuery
{
    public function __construct(private readonly SchoolContext $context) {}

    /**
     * Net received per session; only sessions with counted lines.
     *
     * @return array<int, string> academic_session_id => "12345.00"
     */
    public function receivedBySession(): array
    {
        $out = [];

        foreach ($this->rows() as $row) {
            if ($row['session'] === null) {
                continue;
            }
            $out[$row['session']] = bcadd($out[$row['session']] ?? '0.00', $row['amount'], 2);
        }

        ksort($out);

        return $out;
    }

    /** Net amount on counted lines with no session, "0.00" when none. */
    public function unlinkedTotal(): string
    {
        $total = '0.00';

        foreach ($this->rows() as $row) {
            if ($row['session'] === null) {
                $total = bcadd($total, $row['amount'], 2);
            }
        }

        return $total;
    }

    /**
     * One row per voucher, newest date first. $sessionId null: the receipts
     * with lines not linked to a session.
     *
     * @return list<array{voucher_id: int, number: string, date: string, amount: string, narration: ?string}>
     */
    public function receipts(?int $sessionId): array
    {
        $byVoucher = [];

        foreach ($this->rows() as $row) {
            if ($row['session'] !== $sessionId) {
                continue;
            }

            $id = $row['voucher_id'];
            $byVoucher[$id] ??= [
                'voucher_id' => $id,
                'number' => $row['number'],
                'date' => $row['date'],
                'amount' => '0.00',
                'narration' => $row['narration'],
            ];
            $byVoucher[$id]['amount'] = bcadd($byVoucher[$id]['amount'], $row['amount'], 2);
        }

        $list = array_values($byVoucher);
        usort($list, fn (array $a, array $b) => [$b['date'], $b['voucher_id']] <=> [$a['date'], $a['voucher_id']]);

        return $list;
    }

    /**
     * Every counted line, one query.
     *
     * @return list<array{voucher_id: int, number: string, date: string, narration: ?string, session: ?int, amount: string}>
     */
    private function rows(): array
    {
        $ledgerId = $this->ledgerId();
        if ($ledgerId === null) {
            return [];
        }

        return VoucherLine::query()
            ->join('vouchers', 'vouchers.id', '=', 'voucher_lines.voucher_id')
            ->where('vouchers.company_id', app(AccountsContext::class)->companyId())
            ->where('voucher_lines.ledger_id', $ledgerId)
            ->where('vouchers.school_id', $this->context->schoolId())
            ->where('vouchers.type', Voucher::RECEIPT)
            ->where('vouchers.status', Voucher::POSTED)
            ->whereNull('vouchers.reversal_of_id')
            ->orderBy('voucher_lines.id')
            ->toBase()
            ->get([
                'vouchers.id as voucher_id', 'vouchers.number', 'vouchers.voucher_date', 'vouchers.narration',
                'voucher_lines.academic_session_id', 'voucher_lines.debit_amount', 'voucher_lines.credit_amount',
            ])
            ->map(fn (object $r) => [
                'voucher_id' => (int) $r->voucher_id,
                'number' => (string) $r->number,
                'date' => CarbonImmutable::parse($r->voucher_date)->toDateString(),
                'narration' => $r->narration !== null ? (string) $r->narration : null,
                'session' => $r->academic_session_id !== null ? (int) $r->academic_session_id : null,
                'amount' => bcsub((string) $r->credit_amount, (string) $r->debit_amount, 2),
            ])
            ->values()
            ->all();
    }

    /** The school's RTE fee income ledger (removed or not: its money still counts). */
    private function ledgerId(): ?int
    {
        $id = Ledger::query()
            ->withTrashed()
            ->where('school_id', $this->context->schoolId())
            ->where('system_key', VoucherEntryService::RTE_LEDGER)
            ->value('id');

        return $id !== null ? (int) $id : null;
    }
}
