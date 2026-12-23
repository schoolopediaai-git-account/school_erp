<?php

namespace App\Console\Commands;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeHead;
use App\Models\FeeStructureLine;
use App\Models\FeeStructureVersion;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentRteDemand;
use App\Services\FeeStructureService;
use App\Services\RteService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Console\Command;

/**
 * Is the fee setup complete for the school that actually exists? (M08-02)
 *
 * Read-only. It answers the question a school asks on the day it goes live and
 * nobody can answer from a screen: **who is not going to be billed, and why.**
 *
 * A price list looks finished when every class has a structure. It is finished
 * when every child on the roll resolves to one - and the gap between those two
 * is where a real school loses a term's fees. The checks below are the ways
 * that gap opens:
 *
 *   - a class on the roll with no structure scoped to it
 *   - a category exception that leaves somebody matching nothing
 *   - two structures claiming the same student
 *   - a head that exists but is priced nowhere
 *   - a plan whose instalments were never laid out for this session
 *   - what the student record says the school owes them - transport, RTE, a
 *     concession recorded at admission - that the fee setup has not acted on
 */
class CheckFeeSetup extends Command
{
    protected $signature = 'fees:check
        {--session= : An academic session id, otherwise the school default}
        {--on= : Ask as at this date, rather than today}';

    protected $description = 'Report what the fee setup does not yet cover for the students on the roll';

    private int $problems = 0;

    /**
     * The day the question is asked.
     *
     * Today, not the session start. A price list corrected mid-term is
     * effective from the day it was corrected (ADR-011), so asking about the
     * first of April would report a class as unpriced when it has been priced
     * since June - and send somebody looking for a bug that is not there.
     */
    private string $on;

    public function handle(SchoolContext $context, FeeStructureService $structures): int
    {
        $session = $this->option('session')
            ? AcademicSession::find($this->option('session'))
            : $context->session() ?? AcademicSession::where('is_current', true)->first();

        if ($session === null) {
            $this->components->error('No academic session to check against.');

            return self::FAILURE;
        }

        $this->on = $this->option('on') ?: now()->toDateString();

        $this->components->info("Fee setup · {$session->name} · as at {$this->on}");
        $this->newLine();

        $this->classesWithoutAPrice($session, $structures);
        $this->studentsWhoResolveToNothing($session, $structures);
        $this->studentsNotYetBilled($session);
        $this->headsPricedNowhere();
        $this->plansWithoutDates($session);
        $this->whatTheStudentRecordAsksFor($session);

        $this->newLine();

        if ($this->problems === 0) {
            $this->components->info('Nothing outstanding — every student on the roll resolves to a price list.');

            return self::SUCCESS;
        }

        $this->components->warn($this->problems.' thing(s) to look at before this school is billed.');

        return self::SUCCESS;
    }

    // ------------------------------------------------------------- the checks

    private function classesWithoutAPrice(AcademicSession $session, FeeStructureService $structures): void
    {
        $onRoll = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('status', 'ACTIVE')
            ->distinct()
            ->pluck('school_class_id')
            ->filter();

        $missing = SchoolClass::whereIn('id', $onRoll)
            ->get()
            ->filter(function (SchoolClass $class) use ($structures, $session) {
                try {
                    return $structures->versionFor($class->id, null, $this->on, $session->id) === null;
                } catch (\Throwable) {
                    // An ambiguity is its own finding, reported below.
                    return false;
                }
            });

        $this->report(
            'Classes on the roll with no price list',
            $missing->pluck('name'),
            'Nobody in these classes will be billed at all.',
        );
    }

    private function studentsWhoResolveToNothing(AcademicSession $session, FeeStructureService $structures): void
    {
        $unpriced = [];
        $ambiguous = [];

        $rows = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('status', 'ACTIVE')
            ->with('student')
            ->get();

        // One answer per (class, category) pair rather than per student: a
        // school of four hundred has perhaps forty distinct pairs.
        $seen = [];

        foreach ($rows as $enrollment) {
            $student = $enrollment->student;

            if ($student === null) {
                continue;
            }

            $key = $enrollment->school_class_id.':'.$enrollment->stream_id.':'.$student->category_id;

            if (! array_key_exists($key, $seen)) {
                try {
                    $seen[$key] = $structures->versionFor(
                        $enrollment->school_class_id,
                        $student->category_id,
                        $this->on,
                        $session->id,
                        $enrollment->stream_id,
                    ) !== null;
                } catch (\Throwable $e) {
                    $seen[$key] = false;
                    $ambiguous[$key] = $e->getMessage();
                }
            }

            if ($seen[$key] === false) {
                $label = ($enrollment->schoolClass?->name ?? '?')
                    .($enrollment->stream_code ? ' · '.$enrollment->stream_code : '')
                    .' · '.($student->category_code ?? 'no category');
                $unpriced[$label] = ($unpriced[$label] ?? 0) + 1;
            }
        }

        $this->report(
            'Class, stream and category combinations that match no price list',
            collect($unpriced)->map(fn (int $n, string $label) => "{$label} — {$n} student(s)")->values(),
            'Usually a category exception that was added without a catch-all behind it.',
        );

        $this->report(
            'Students claimed by two price lists',
            collect($ambiguous)->values(),
            'Narrow one of the scopes; the software refuses to guess.',
        );
    }

    private function studentsNotYetBilled(AcademicSession $session): void
    {
        $enrolled = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('status', 'ACTIVE')
            ->pluck('student_id');

        $assigned = FeeAssignment::query()
            ->where('academic_session_id', $session->id)
            ->active()
            ->pluck('student_id');

        $missing = $enrolled->diff($assigned);

        $this->report(
            'Students on the roll with no fee assignment',
            Student::whereIn('id', $missing->take(15))->get()->map(
                fn (Student $s) => $s->fullName().' ('.$s->admission_no.')',
            )->when($missing->count() > 15, fn ($c) => $c->push('… and '.($missing->count() - 15).' more')),
            'They resolve to a price list but nobody has put them on it. `fees:assign` would.',
        );
    }

    private function headsPricedNowhere(): void
    {
        $priced = FeeStructureLine::distinct()->pluck('fee_head_id');

        $this->report(
            'Fee heads that exist but are priced nowhere',
            FeeHead::where('is_active', true)->chargeable()->whereNotIn('id', $priced)->pluck('name'),
            'Either price them, or retire them so nobody thinks they are being charged.',
        );
    }

    private function plansWithoutDates(AcademicSession $session): void
    {
        $versions = FeeStructureVersion::query()
            ->published()
            ->where('academic_session_id', $session->id)
            ->with('structure.plan.instalments')
            ->get();

        $bad = $versions->filter(function (FeeStructureVersion $version) use ($session) {
            $plan = $version->structure?->plan;

            if ($plan === null) {
                return true;
            }

            return $plan->instalments()
                ->where('academic_session_id', $session->id)
                ->count() < $plan->instalment_count;
        });

        $this->report(
            'Price lists whose instalment dates are not laid out for this session',
            $bad->map(fn (FeeStructureVersion $v) => $v->structure?->name.' · '.$v->structure?->plan?->name),
            'Billing refuses without a due date, so these would fail at the moment they were used.',
        );
    }

    /**
     * What the student record already says, that the fee setup has not acted on.
     *
     * These are not errors - a school may genuinely not charge for transport -
     * but each one is a column somebody filled in at admission expecting it to
     * mean something.
     */
    private function whatTheStudentRecordAsksFor(AcademicSession $session): void
    {
        $onRoll = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('status', 'ACTIVE')
            ->pluck('student_id');

        $transport = Student::whereIn('id', $onRoll)->where('needs_transport', true)->count();
        $transportHead = FeeHead::where('is_active', true)
            ->whereHas('kind', fn ($q) => $q->where('code', 'TRANSPORT'))
            ->first();

        $transportPriced = $transportHead
            && FeeStructureLine::where('fee_head_id', $transportHead->id)->exists();

        if ($transport > 0 && ! $transportPriced) {
            $this->report(
                'Students marked as needing transport, with no transport fee priced',
                collect([$transport.' student(s) have `needs_transport` set']),
                'The bus fee head exists but no price list carries it.',
            );
        }

        // RTE is not a concession (design §5.10): the covered fees are owed
        // by the government. What is checked is the RTE setup - each RTE
        // student's covered fees, ticked on Collect fees - and RTE students
        // left on the old concession.
        $rte = Student::whereIn('id', $onRoll)->where('is_rte', true)->count();

        if ($rte > 0) {
            $service = app(RteService::class);

            $unmarked = Student::whereIn('id', $onRoll)
                ->where('is_rte', true)
                ->whereNotIn('id', StudentRteDemand::query()->where('academic_session_id', $session->id)->select('student_id'))
                ->count();

            if ($unmarked > 0) {
                $this->report(
                    'RTE students with nothing marked as paid by the government',
                    collect([$unmarked.' of '.$rte.' RTE student(s)']),
                    'Open each on Collect fees and tick the fees the government pays, so they go to the RTE claim, not to the parent.',
                    counts: false,
                );
            }

            $old = $service->oldConcessionGrants($session->id)->pluck('student_id')->unique()->count();

            if ($old > 0) {
                $this->report(
                    'RTE students still on an RTE concession',
                    collect([$old.' student(s)']),
                    'The government owes these fees; a concession records them as given up. Tick what the government pays on Collect fees, then run fees:rte-sync --dry-run and fees:rte-sync.',
                    counts: false,
                );
            }
        }

        $catalogue = app(LookupCatalogue::class);
        $recorded = Student::whereIn('id', $onRoll)
            ->whereNotNull('concession_type_id')
            ->get()
            ->groupBy(fn (Student $s) => $s->concession_type_code ?? '?');

        $ungranted = $recorded->map(function ($students, $type) use ($session) {
            $with = $students->filter(fn (Student $s) => $s->feeConcessionGrants()
                ->where('academic_session_id', $session->id)->exists())->count();

            return $students->count() - $with;
        })->filter(fn (int $n) => $n > 0);

        $this->report(
            'Concessions recorded at admission but never granted in the fee module',
            $ungranted->map(fn (int $n, string $type) => "{$type} — {$n} student(s)")->values(),
            'The admission form captured these; the fee module has not acted on them.',
        );
    }

    // -------------------------------------------------------------- printing

    /**
     * `$counts` false: shown the same way, but not one of the problems that
     * stop "Nothing outstanding" - the RTE notes, which are about who pays a
     * bill (design §5.10), not about anybody going unbilled.
     */
    private function report(string $title, $items, string $why, bool $counts = true): void
    {
        $items = collect($items)->filter()->values();

        if ($items->isEmpty()) {
            $this->components->twoColumnDetail($title, '<fg=green>none</>');

            return;
        }

        if ($counts) {
            $this->problems++;
        }

        $this->components->twoColumnDetail("<fg=yellow>{$title}</>", '<fg=yellow>'.$items->count().'</>');

        foreach ($items as $item) {
            $this->line('    · '.$item);
        }

        $this->line('    <fg=gray>'.$why.'</>');
        $this->newLine();
    }
}
