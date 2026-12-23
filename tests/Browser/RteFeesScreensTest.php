<?php

use App\Models\FeeAssignment;
use App\Models\FeeStructureVersion;
use App\Models\Student;
use App\Services\FeeLedgerService;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;

/*
| RTE fees on a real browser (design §5.10, ADR-018): marking instalments as
| paid by the government on the rows of Fees assigned (one row, and the bulk
| "Govt pays (RTE)" in the footer), Undo, the result in Accounts, and
| Accounts -> RTE claims with a student's drawer - at 1280 / 768 / 360.
|
| Dusk drives the dev database (.env.dusk.local), which holds real RTE data
| (the owner's marks on Tamal Das). So this test makes a student of its own -
| "Dusk Rtecheck", copied from an existing RTE student's class and price list
| - and afterwards deletes exactly what belongs to that student: the ticks,
| ledger entries, their JVs and voucher lines, demands, assignment,
| enrolment, activity lines and the student row. The JV counter goes back
| only when no other JV was posted meanwhile. Nothing of anybody else is
| touched; the test then checks the counts are what they were.
*/

if (! function_exists('assertNoSidewaysScroll')) {
    function assertNoSidewaysScroll(Browser $browser, string $where): void
    {
        $overflow = $browser->script(
            'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
        )[0];

        expect($overflow)->toBeLessThanOrEqual(1, "{$where}: body scrolls sideways by {$overflow}px");
    }
}

function rteDevCounts(): array
{
    return [
        'students' => DB::table('students')->count(),
        'enrollments' => DB::table('enrollments')->count(),
        'assignments' => DB::table('fee_assignments')->count(),
        'demands' => DB::table('fee_demands')->count(),
        'entries' => DB::table('fee_ledger_entries')->count(),
        'vouchers' => DB::table('vouchers')->count(),
        'voucher_lines' => DB::table('voucher_lines')->count(),
        'ticks' => DB::table('student_rte_demands')->count(),
        'claims' => DB::table('rte_claims')->count(),
        'sequences' => (int) DB::table('document_sequences')->sum('last_value'),
        'activity' => DB::table('activity_logs')->count(),
    ];
}

/** Every row the run made for its own student - and nobody else's. */
function rteDevCleanUp(int $studentId, array $before): void
{
    $entryIds = DB::table('fee_ledger_entries')->where('student_id', $studentId)->pluck('id');
    $assignmentIds = DB::table('fee_assignments')->where('student_id', $studentId)->pluck('id');
    $vouchers = DB::table('vouchers')->where('source_type', 'fee_rte')->whereIn('source_id', $entryIds)->pluck('id');
    $reversals = DB::table('vouchers')->whereIn('reversal_of_id', $vouchers)->pluck('id');
    $mine = $vouchers->merge($reversals);

    DB::table('voucher_lines')->whereIn('voucher_id', $mine)->delete();
    DB::table('vouchers')->whereIn('id', $reversals)->delete();
    DB::table('vouchers')->whereIn('id', $vouchers)->delete();

    DB::table('fee_ledger_entries')->where('student_id', $studentId)->whereNotNull('reversal_of_id')->delete();
    DB::table('fee_ledger_entries')->where('student_id', $studentId)->delete();
    DB::table('student_rte_demands')->where('student_id', $studentId)->delete();
    DB::table('fee_demands')->where('student_id', $studentId)->delete();
    DB::table('fee_assignments')->where('student_id', $studentId)->delete();
    DB::table('enrollments')->where('student_id', $studentId)->delete();
    // Activity lines about this student's own rows (subject_type is the
    // model's short name), or naming them.
    DB::table('activity_logs')->where('id', '>', $before['activity'])
        ->where(fn ($q) => $q->where('summary', 'like', '%Dusk Rtecheck%')
            ->orWhere(fn ($w) => $w->whereIn('subject_type', ['Student', Student::class])->where('subject_id', $studentId))
            ->orWhere(fn ($w) => $w->whereIn('subject_type', ['FeeAssignment', FeeAssignment::class])->whereIn('subject_id', $assignmentIds))
            ->orWhere(fn ($w) => $w->whereIn('subject_type', ['FeeLedgerEntry', 'App\Models\FeeLedgerEntry'])->whereIn('subject_id', $entryIds)))
        ->delete();
    DB::table('students')->where('id', $studentId)->delete();

    // The JV counter back, if nobody else posted a JV in the meantime.
    $othersPosted = DB::table('vouchers')->where('id', '>', $before['max_voucher'])->where('type', 'JV')->exists();
    if (! $othersPosted) {
        foreach ($before['sequences'] as $id => $last) {
            DB::table('document_sequences')->where('id', $id)->where('series', 'ACC-JV')->update(['last_value' => $last]);
        }
    }
}

it('marks instalments as RTE on the rows of Fees assigned, shows the claim, and leaves dev as it was', function () {
    $template = DB::table('students')->where('is_rte', true)->whereNull('deleted_at')
        ->whereExists(fn ($q) => $q->from('fee_assignments')->whereColumn('fee_assignments.student_id', 'students.id')->where('status', 'ACTIVE'))
        ->value('id');

    if ($template === null) {
        $this->markTestSkipped('No billed RTE student on dev to copy a class and price list from.');
    }

    $before = [
        'counts' => rteDevCounts(),
        'activity' => (int) DB::table('activity_logs')->max('id'),
        'max_voucher' => (int) DB::table('vouchers')->max('id'),
        'sequences' => DB::table('document_sequences')->pluck('last_value', 'id')->all(),
    ];

    // The test's own RTE student, in the same class, on the same price list.
    $source = Student::query()->findOrFail($template);
    $student = $source->replicate(['family_id', 'photo_path', 'user_id']);
    $student->fill(['first_name' => 'Dusk', 'middle_name' => null, 'last_name' => 'Rtecheck', 'admission_no' => 'DUSK-RTE-'.now()->format('His'), 'is_rte' => true]);
    $student->save();

    try {
        $enrol = DB::table('enrollments')->where('student_id', $template)->orderByDesc('academic_session_id')->first();
        DB::table('enrollments')->insert([
            'school_id' => $student->school_id, 'academic_session_id' => $enrol->academic_session_id,
            'student_id' => $student->id, 'school_class_id' => $enrol->school_class_id, 'section_id' => $enrol->section_id,
            'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $version = FeeStructureVersion::query()->findOrFail(FeeAssignment::query()->where('student_id', $template)->where('status', 'ACTIVE')->value('fee_structure_version_id'));
        $ledger = app(FeeLedgerService::class);
        $ledger->raiseDemands($ledger->assign($student, $version, enrollmentId: (int) DB::table('enrollments')->where('student_id', $student->id)->value('id')));

        $lines = DB::table('fee_demands')->where('student_id', $student->id)->orderBy('due_date')->orderBy('id')->pluck('id')->all();
        $three = array_slice($lines, 0, 3);

        $this->browse(function (Browser $browser) use ($student, $enrol, $lines, $three) {
            $collect = "/fees/collect?class={$enrol->school_class_id}&student={$student->id}&view=collect";
            $browser->loginAs(1);

            // Nothing on RTE yet: every row offers "Govt pays (RTE)".
            foreach (['desktop' => 1280, 'mobile' => 360] as $band => $width) {
                $browser->resize($width, 1900)->visit($collect)
                    ->waitFor('@rte-card', 15)->pause(600)
                    ->assertPresent('@rte-prompt')
                    ->assertPresent("@rte-mark-{$lines[0]}")
                    ->screenshot("rte-rows-unmarked-{$band}");

                assertNoSidewaysScroll($browser, "Fees assigned (RTE), unmarked, at {$width}");
            }

            // Bulk at 1280: tick three rows, "Govt pays (RTE) · 3", confirm.
            $browser->resize(1280, 1900)->visit($collect)->waitFor('@rte-card', 15);
            foreach ($three as $i => $id) {
                // Each tick is a round trip; wait for the count before the next.
                $browser->check("@pick-{$id}")->waitForTextIn('@rte-bulk', '· '.($i + 1), 10);
            }
            $browser->waitForTextIn('@rte-bulk', 'GOVT PAYS (RTE) · 3', 10)
                ->scrollIntoView('@rte-bulk')
                ->screenshot('rte-footer-bulk-desktop')
                ->click('@rte-bulk')
                ->waitFor('[role=alertdialog]', 10)
                ->assertSee('Move 3 instalments')
                ->screenshot('rte-bulk-confirm-desktop')
                ->click('[role=alertdialog] .mt-6 button:last-child')
                ->waitUntilMissing('[role=alertdialog]', 15)
                ->waitFor("@rte-undo-{$three[2]}", 15)
                ->pause(600)
                ->assertSee('Paid by govt (RTE)')
                ->screenshot('rte-rows-marked-desktop');

            expect(DB::table('student_rte_demands')->where('student_id', $student->id)->count())->toBe(3)
                ->and(DB::table('fee_ledger_entries')->where('student_id', $student->id)->where('type', 'rte_transfer')->count())->toBe(3);

            assertNoSidewaysScroll($browser, 'Fees assigned (RTE), marked, at 1280');

            // Undo the third: it alone goes back to the parent.
            $browser->click("@rte-undo-{$three[2]}")
                ->waitFor('[role=alertdialog]', 10)
                ->click('[role=alertdialog] .mt-6 button:last-child')
                ->waitUntilMissing("@rte-undo-{$three[2]}", 15)
                ->pause(500);

            expect(DB::table('student_rte_demands')->where('student_id', $student->id)->count())->toBe(2);

            $browser->resize(360, 1900)->visit($collect)->waitFor('@rte-card', 15)->pause(600)
                ->screenshot('rte-rows-marked-mobile');
            assertNoSidewaysScroll($browser, 'Fees assigned (RTE), marked, at 360');

            // The claim register, and this student's drawer.
            foreach (['desktop' => 1280, 'mobile' => 360] as $band => $width) {
                $browser->resize($width, 1900)
                    ->visit("/fees/rte-claims?class={$enrol->school_class_id}")
                    ->waitFor('@rte-tile-claim', 15)->pause(600)
                    ->screenshot("rte-claims-{$band}");
                assertNoSidewaysScroll($browser, "RTE claims at {$width}");

                $browser->click("@rte-student-{$student->id}")
                    ->waitFor('@rte-detail', 15)->pause(900)
                    ->assertSee('With the parent')
                    ->assertSee('JV/')
                    ->screenshot("rte-claim-drawer-{$band}");
                assertNoSidewaysScroll($browser, "RTE claim drawer at {$width}");
            }
        });
    } finally {
        rteDevCleanUp((int) $student->id, $before);
    }

    expect(rteDevCounts())->toBe($before['counts']);
});
