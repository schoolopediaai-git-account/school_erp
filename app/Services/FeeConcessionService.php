<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\FeeConcession;
use App\Models\FeeConcessionGrant;
use App\Models\FeeHead;
use App\Models\Student;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Concessions: the rules, and who has been given them (M08-25).
 *
 * This is the answer to the one number the legacy system could never produce -
 * **how much the school gives up in a year, and to whom.** There, every
 * concession was somebody typing into the "Less" box on the collection screen,
 * so it was indistinguishable from a waiver, an adjustment and a typo, and the
 * total was unknowable.
 *
 * Here a concession is a named rule with a reason, an approval and a validity
 * window; granting it to a student is its own record; and the register is a
 * `GROUP BY`.
 *
 * Granting or revoking never touches the ledger directly. It changes what the
 * rules say, and `FeeCalculationService::refresh()` posts the difference -
 * including, when a grant is revoked, reversing what it had already given.
 */
class FeeConcessionService
{
    /** The columns the register can be sorted by (orderRegister()). */
    public const REGISTER_SORTS = ['student', 'concession', 'reason', 'from', 'amount', 'status'];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $lookups,
        private readonly FeeCalculationService $calculator,
        private readonly ActivityLogger $activity,
    ) {}

    // ----------------------------------------------------------- the rules

    /**
     * @param  array{code: string, name: string, amount: numeric, reason_code: string, cap_amount?: ?numeric, requires_approval?: bool, head_ids?: list<int>}  $data
     */
    public function save(array $data, ?FeeConcession $concession = null): FeeConcession
    {
        $reasonCode = $data['reason_code'] ?? 'PRINCIPAL';

        if (! in_array($reasonCode, $this->lookups->codes('concession_reason'), true)) {
            throw DomainRefusal::forField('reason_code', __('There is no concession reason called ":reason".', ['reason' => $reasonCode]));
        }

        $amount = round((float) $data['amount'], 2);

        if ($amount <= 0) {
            throw DomainRefusal::forField('amount', __('A concession of nothing is not a concession.'));
        }

        $attributes = [
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            // Flat rupees, never a percentage - the owner's decision of
            // 2026-09-19 (FeeRules::CONCESSION_IS_FLAT).
            'amount' => $amount,
            'cap_amount' => isset($data['cap_amount']) && $data['cap_amount'] !== '' ? round((float) $data['cap_amount'], 2) : null,
            'reason_id' => $this->lookups->id('concession_reason', $reasonCode),
            'requires_approval' => (bool) ($data['requires_approval'] ?? true),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];

        return DB::transaction(function () use ($attributes, $data, $concession) {
            if ($concession) {
                $concession->update($attributes);
            } else {
                $concession = FeeConcession::create($attributes);
            }

            if (array_key_exists('head_ids', $data)) {
                // No heads named means every head, which is what most schools
                // mean by "a concession on the fees".
                $concession->heads()->sync(
                    FeeHead::whereIn('id', $data['head_ids'] ?? [])->pluck('id')->all(),
                );
            }

            return $concession->refresh();
        });
    }

    /** Retire a concession. Grants already given keep working until revoked. */
    public function retire(FeeConcession $concession): FeeConcession
    {
        $concession->update(['is_active' => false]);

        return $concession;
    }

    // -------------------------------------------------------------- grants

    /**
     * Give a student a concession.
     *
     * A rule that requires approval starts PENDING and reduces nobody's bill
     * until somebody with `fees.concession.approve` says so - which is the
     * difference between a register and a box on a screen.
     */
    public function grant(
        Student $student,
        FeeConcession $concession,
        Carbon|string|null $from = null,
        Carbon|string|null $to = null,
        ?string $reason = null,
    ): FeeConcessionGrant {
        $session = $this->context->session();

        if ($session === null) {
            throw new DomainRefusal(__('Pick an academic session before granting a concession.'));
        }

        $existing = FeeConcessionGrant::where('student_id', $student->id)
            ->where('academic_session_id', $session->id)
            ->where('fee_concession_id', $concession->id)
            ->first();

        if ($existing && $existing->status !== FeeConcessionGrant::REVOKED) {
            throw new DomainRefusal(__(
                ':student already has the :concession concession this session.',
                [
                    'student' => $student->fullName(),
                    'concession' => $concession->name,
                ],
            ));
        }

        $status = $concession->requires_approval
            ? FeeConcessionGrant::PENDING
            : FeeConcessionGrant::ACTIVE;

        $attributes = [
            'school_id' => $student->school_id,
            'academic_session_id' => $session->id,
            'student_id' => $student->id,
            'fee_concession_id' => $concession->id,
            'valid_from' => Carbon::parse($from ?? $session->starts_on ?? now())->toDateString(),
            'valid_to' => $to ? Carbon::parse($to)->toDateString() : null,
            'status' => $status,
            'reason' => $reason,
            'granted_by' => auth()->id(),
            'approved_by' => $status === FeeConcessionGrant::ACTIVE ? auth()->id() : null,
            'approved_at' => $status === FeeConcessionGrant::ACTIVE ? now() : null,
        ];

        $grant = $existing
            ? tap($existing)->update($attributes)
            : FeeConcessionGrant::create($attributes);

        $this->activity->log(
            'fee.concession.granted',
            sprintf(
                'Granted %s (%s) to %s%s',
                $concession->name,
                Money::rupees((float) $concession->amount),
                $student->fullName(),
                $status === FeeConcessionGrant::PENDING ? ' — awaiting approval' : '',
            ),
            $grant,
        );

        if ($status === FeeConcessionGrant::ACTIVE) {
            $this->calculator->refresh($student);
        }

        return $grant->refresh();
    }

    /** Approve a pending grant, and apply it to what is already billed. */
    public function approve(FeeConcessionGrant $grant): FeeConcessionGrant
    {
        if ($grant->status === FeeConcessionGrant::ACTIVE) {
            return $grant;
        }

        if ($grant->status === FeeConcessionGrant::REVOKED) {
            throw new DomainRefusal(__('That concession was revoked. Grant it again rather than approving it.'));
        }

        $grant->update([
            'status' => FeeConcessionGrant::ACTIVE,
            'approved_by' => auth()->id(),
            'approved_at' => now(),
        ]);

        $this->activity->log(
            'fee.concession.approved',
            sprintf(
                'Approved %s for %s',
                $grant->concession?->name,
                $grant->student?->fullName(),
            ),
            $grant,
        );

        $this->calculator->refresh($grant->student);

        return $grant->refresh();
    }

    /**
     * Take a concession away.
     *
     * The entries it has already posted are reversed by the next refresh -
     * never deleted - so the student's statement shows the concession, the
     * reversal, and why.
     */
    public function revoke(FeeConcessionGrant $grant, string $reason, bool $refresh = true): FeeConcessionGrant
    {
        if (trim($reason) === '') {
            throw DomainRefusal::forField('reason', __('Say why this concession is being taken away.'));
        }

        $grant->update([
            'status' => FeeConcessionGrant::REVOKED,
            'reason' => $reason,
        ]);

        $this->activity->log(
            'fee.concession.revoked',
            sprintf(
                'Revoked %s for %s — %s',
                $grant->concession?->name,
                $grant->student?->fullName(),
                $reason,
            ),
            $grant,
        );

        // The RTE conversion (fees:rte-sync) unwinds the entries itself, in
        // the grant's own session and without a fine run in between.
        if ($refresh) {
            $this->calculator->refresh($grant->student);
        }

        return $grant->refresh();
    }

    // ------------------------------------------------------------ register

    /**
     * Who has what, and what it costs the school - the register trustees ask
     * for at audit.
     *
     * The rows are a page; **the figures are not.** What the school has given
     * up, the split by reason and the count waiting for approval are all read
     * over everything the filters match, in their own aggregate queries. A
     * footer that changed as you turned the page would be worse than no footer,
     * and a register that loads every grant to add up four numbers stops being
     * openable in the year a school has four thousand of them.
     *
     * `sort` (one of REGISTER_SORTS) and `dir` order the rows; without them
     * the grant made last comes first.
     *
     * @return array{rows: LengthAwarePaginator<int, FeeConcessionGrant>, by_reason: array<string, array{count: int, total: float}>, total: float, pending: int, live: int}
     */
    public function register(array $filters = [], ?int $sessionId = null, int $perPage = 25): array
    {
        $base = fn () => FeeConcessionGrant::query()
            ->where('fee_concession_grants.academic_session_id', $sessionId ?? $this->context->sessionId())
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('fee_concession_grants.status', $status))
            ->when($filters['concession'] ?? null, fn ($q, $id) => $q->where('fee_concession_grants.fee_concession_id', $id))
            ->when($filters['search'] ?? null, function ($q, $term) {
                $like = '%'.$term.'%';
                $q->whereHas('student', fn ($s) => $s->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('admission_no', 'like', $like));
            });

        $rows = $base()
            ->with(['concession.reason', 'student', 'approvedBy'])
            ->tap(fn (Builder $query) => $this->orderRegister($query, $filters['sort'] ?? null, $filters['dir'] ?? 'asc'))
            ->paginate($perPage)
            ->withQueryString();

        // What is in force, by why it was given. The reason lives on the rule,
        // so this joins rather than walking the rows.
        $byReason = $base()
            ->where('fee_concession_grants.status', FeeConcessionGrant::ACTIVE)
            ->join('fee_concessions', 'fee_concessions.id', '=', 'fee_concession_grants.fee_concession_id')
            ->leftJoin('lookups', 'lookups.id', '=', 'fee_concessions.reason_id')
            ->groupBy('lookups.name')
            ->select('lookups.name')
            ->selectRaw('COUNT(*) as grant_count')
            ->selectRaw('SUM(fee_concessions.amount) as given_up')
            ->get()
            ->mapWithKeys(fn ($row) => [
                ($row->name ?? '—') => [
                    'count' => (int) $row->grant_count,
                    'total' => Money::paise((float) $row->given_up),
                ],
            ])
            ->all();

        return [
            'rows' => $rows,
            'by_reason' => $byReason,
            'total' => Money::paise((float) collect($byReason)->sum('total')),
            'pending' => $base()->where('fee_concession_grants.status', FeeConcessionGrant::PENDING)->count(),
            'live' => $base()->where('fee_concession_grants.status', FeeConcessionGrant::ACTIVE)->count(),
        ];
    }

    /**
     * The register's rows in the order a heading asks for. Everything is read
     * through subqueries, so the filters are untouched; a blank goes last
     * either way, and the grant made last breaks every tie.
     *
     * @param  Builder<FeeConcessionGrant>  $query
     */
    private function orderRegister(Builder $query, ?string $sort, string $dir): void
    {
        $dir = $dir === 'desc' ? 'desc' : 'asc';

        $blankLast = fn ($sub): Builder => $query
            ->orderByRaw('('.$sub->toSql().') IS NULL', $sub->getBindings())
            ->orderBy($sub, $dir);

        $rule = fn (string $column) => FeeConcession::query()
            ->selectRaw($column)
            ->whereColumn('fee_concessions.id', 'fee_concession_grants.fee_concession_id')
            ->limit(1);

        $student = fn (string $column) => Student::withTrashed()
            ->select($column)
            ->whereColumn('students.id', 'fee_concession_grants.student_id')
            ->limit(1);

        match (in_array($sort, self::REGISTER_SORTS, true) ? $sort : null) {
            'student' => $blankLast($student('first_name'))->orderBy($student('last_name'), $dir),
            'concession' => $blankLast($rule('name')),
            // In the order the school keeps its reasons, not A to Z.
            'reason' => $blankLast($rule('(select sort_order from lookups where lookups.id = fee_concessions.reason_id)')),
            'from' => $query->orderBy('fee_concession_grants.valid_from', $dir),
            // Money as a number.
            'amount' => $blankLast($rule('amount')),
            // Waiting first: the grants somebody still has to act on.
            'status' => $query->orderByRaw("FIELD(fee_concession_grants.status, 'PENDING', 'ACTIVE', 'REVOKED') {$dir}"),
            default => null,
        };

        $query->orderByDesc('fee_concession_grants.id');
    }
}
