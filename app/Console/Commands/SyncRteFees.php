<?php

namespace App\Console\Commands;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeLedgerEntry;
use App\Models\Student;
use App\Services\FeeCalculationService;
use App\Services\RteService;
use App\Support\Activity\ActivityContext;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Bring every student's RTE fees in line with today's setup (design §5.10,
 * tasks M08-37 / M08-38).
 *
 * For each RTE student on the session's roll - and anybody with a claim who
 * is no longer RTE - it moves the instalments ticked for them on Collect
 * fees (student_rte_demands) onto the government's claim, or back to the
 * parent. A student with nothing ticked is listed as needing marking, and an
 * old RTE concession of theirs is left alone; with ticks, the concession is
 * converted and only the ticked instalments go to the claim (any it covered
 * that are not ticked become the parent's - the "Parent owes now" column). An RTE student still
 * on an old RTE *concession* ("Purana data") has it converted: the grant
 * revoked, its entries reversed, the covered fees transferred instead.
 *
 * Each student is one transaction, accounts' vouchers included; a refusal (a
 * locked month) leaves that student exactly as they were and is listed.
 *
 * `--dry-run` does every student's work for real inside a transaction and
 * rolls it back, so the figures and the refusals are the ones the real run
 * would produce - and nothing is kept. Running for real twice changes
 * nothing the second time.
 */
class SyncRteFees extends Command
{
    protected $signature = 'fees:rte-sync
        {--session= : An academic session id, otherwise the school default}
        {--dry-run : Work everything out and keep nothing}';

    protected $description = 'Move RTE students\' covered fees to the government claim (and convert old RTE concessions)';

    public function handle(RteService $rte, FeeCalculationService $calculator, SchoolContext $context): int
    {
        $session = $this->option('session')
            ? AcademicSession::find($this->option('session'))
            : $context->session() ?? AcademicSession::where('is_current', true)->first();

        if ($session === null) {
            $this->components->error('No academic session to work on.');

            return self::FAILURE;
        }

        $context->useSession($session);
        app(ActivityContext::class)->on('fees:rte-sync');
        $dry = (bool) $this->option('dry-run');

        $this->components->info(sprintf('%s RTE fees for %s.', $dry ? 'Dry run - nothing is kept:' : 'Applying', $session->name));

        $oldGrants = $rte->oldConcessionGrants($session->id)->groupBy('student_id');

        $withClaim = FeeLedgerEntry::query()
            ->where('academic_session_id', $session->id)
            ->where('type', FeeLedgerEntry::RTE_TRANSFER)
            ->distinct()
            ->pluck('student_id');

        $studentIds = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where(fn ($q) => $q->whereHas('student', fn ($s) => $s->where('is_rte', true))->orWhereIn('student_id', $withClaim))
            ->pluck('student_id')
            ->unique()
            ->values();

        if ($studentIds->isEmpty()) {
            $this->components->info('No RTE students on the roll, and nothing on the claim.');

            return self::SUCCESS;
        }

        $rows = [];
        $totals = ['grants' => 0, 'transferred' => 0.0, 'reversed' => 0.0, 'shortfall' => 0.0, 'owes' => 0.0, 'changed' => 0, 'failed' => 0, 'unmarked' => 0];

        foreach ($studentIds as $id) {
            $student = Student::find($id);

            if ($student === null) {
                continue;
            }

            $marked = $rte->hasCoverage($student, $session->id);

            // An RTE student with nothing ticked: there is nothing to move, and
            // an old RTE concession stays until somebody ticks what the
            // government pays on Collect fees.
            if ($student->is_rte && ! $marked) {
                $totals['unmarked']++;
                $rows[] = [$student->admission_no, $student->fullName(), $oldGrants->has($id) ? (string) $oldGrants->get($id)->count().' (kept)' : '', '', '', '', '', 'needs marking on Collect fees'];

                if (! $withClaim->contains($id)) {
                    continue;
                }
            }

            $converting = $oldGrants->has($id) && $marked;

            DB::beginTransaction();

            try {
                $before = $calculator->quote($student, now(), $session->id)['total'];

                $done = $converting
                    ? $rte->convertOldConcession($student, $session->id)
                    : ['grants' => 0] + $rte->sync($student, $session->id);

                $after = $calculator->quote($student, now(), $session->id)['total'];

                $dry ? DB::rollBack() : DB::commit();
            } catch (Throwable $e) {
                DB::rollBack();
                $totals['failed']++;
                $rows[] = [$student->admission_no, $student->fullName(), '', '', '', '', '', 'REFUSED: '.$e->getMessage()];

                continue;
            }

            $owes = Money::paise($after - $before);
            $changed = $done['lines'] > 0 || $done['grants'] > 0;

            $totals['grants'] += $done['grants'];
            $totals['transferred'] += $done['transferred'];
            $totals['reversed'] += $done['reversed'];
            $totals['shortfall'] += $done['shortfall'];
            $totals['owes'] += $owes;
            $totals['changed'] += $changed ? 1 : 0;

            if ($changed) {
                $rows[] = [
                    $student->admission_no,
                    $student->fullName(),
                    $done['grants'] > 0 ? (string) $done['grants'] : '',
                    Money::group($done['transferred']),
                    Money::group($done['reversed']),
                    Money::group($done['shortfall']),
                    ($owes > 0 ? '+' : '').Money::group($owes),
                    $student->is_rte ? 'ok - '.count($rte->coveredDemandIds($student, $session->id)).' instalment(s) ticked' : 'ok (no longer RTE)',
                ];
            }
        }

        if ($rows !== []) {
            $this->table(
                ['Adm no', 'Student', 'Old RTE concessions revoked', 'To govt claim', 'Back to parent', 'Shortfall (school)', 'Parent owes now (change)', 'Result'],
                $rows,
            );
        }

        $this->newLine();
        $this->line(sprintf(
            '%s students looked at, %d %s, %d refused, %d need marking on Collect fees. %d old RTE concession(s) %s. To the government claim: %s; back to the parent: %s; school shortfall: %s; parents owe %s in all.',
            $studentIds->count(),
            $totals['changed'],
            $dry ? 'would change' : 'changed',
            $totals['failed'],
            $totals['unmarked'],
            $totals['grants'],
            $dry ? 'would be converted' : 'converted',
            Money::rupees($totals['transferred']),
            Money::rupees($totals['reversed']),
            Money::rupees($totals['shortfall']),
            ($totals['owes'] >= 0 ? Money::rupees($totals['owes']).' more' : Money::rupees(abs($totals['owes'])).' less'),
        ));

        if ($dry) {
            $this->components->info('Dry run: nothing was kept. Run without --dry-run to apply.');
        }

        return $totals['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
