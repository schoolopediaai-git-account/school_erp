<?php

use App\Models\Enrollment;
use App\Models\Library\Library;
use App\Models\Library\LibraryIssue;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Models\Student;
use App\Services\Library\LibraryBookService;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryMembershipService;
use App\Services\Library\LibrarySetupService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;

/*
| Fines at the Counter (L-20), the Fines report (L-21) and the Stock check
| (L-22) at 360, 768 and 1280. Runs against the dev database: it makes its
| own library and takes every row it made away again at the end.
*/

it('shows the fine at take back, waives it, and runs a stock check at every width', function () {
    $context = app(SchoolContext::class);
    $owners = app(LibrarySetupService::class)->classOwners();

    $class = SchoolClass::query()->where('is_active', true)->ordered()->get()
        ->first(fn ($c) => ! isset($owners[$c->id]) && Enrollment::query()->where('academic_session_id', $context->sessionId())->where('school_class_id', $c->id)->count() >= 1);

    $library = app(LibrarySetupService::class)->save(null, [
        'name' => 'A Dusk Fine Library', 'code' => 'ZQFN', ...Library::RULE_DEFAULTS,
        'fine_enabled' => true, 'fine_per_day' => '2.00', 'fine_max' => '20.00', 'is_active' => true, 'sort_order' => 0,
    ], $class ? [$class->id] : [], []);

    $holder = $class
        ? Student::query()->whereIn('id', Enrollment::query()->where('academic_session_id', $context->sessionId())->where('school_class_id', $class->id)->select('student_id'))->where('status', 'ACTIVE')->orderBy('id')->first()
        : Staff::query()->where('status', 'ACTIVE')->orderBy('id')->first();

    $books = app(LibraryBookService::class);
    $book = $books->save(null, ['library_id' => $library->id, 'title' => 'Wings of Fire', 'author' => 'A. P. J. Abdul Kalam', 'rack' => 'B-1', 'price' => '350.00']);
    $copies = $books->addCopies($book, 4);

    $out = app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($library, $holder), [$copies[0]])->first();
    $out->forceFill(['due_on' => today()->subDays(5)->toDateString(), 'issued_at' => now()->subDays(20)])->save();

    $overflow = fn (Browser $b) => $b->script('return document.documentElement.scrollWidth - window.innerWidth;')[0];
    $focused = fn (Browser $b) => $b->script('return document.activeElement && document.activeElement.id;')[0];
    $who = $holder instanceof Student ? 'student:'.$holder->id : 'staff:'.$holder->id;

    try {
        $this->browse(function (Browser $browser) use ($copies, $overflow, $focused, $who) {
            $browser->resize(1280, 1000)->visit('http://localhost:8001/_dusk/login/1/web')
                ->visit('http://localhost:8001/library/counter')
                ->waitFor('@counter-box', 10)->pause(500);

            if (count($browser->elements('@library-switcher')) > 0) {
                $browser->click('@library-switcher')->pause(300)
                    ->script("Array.from(document.querySelectorAll('[role=menuitem]')).find(b => b.innerText.includes('A Dusk Fine Library')).click();");
                $browser->waitForTextIn('@library-switcher', mb_strtoupper('A Dusk Fine Library'), 20)->pause(500);
            }

            // Take back: the late fine shows before the button is pressed.
            $browser->click('@mode-return')->pause(500)
                ->type('@counter-box', $copies[0]->accession_no)->keys('@counter-box', '{enter}')
                ->waitFor('@return-panel', 10)->pause(400)
                ->assertSee('₹10.00 (5 days)');

            foreach ([360, 768, 1280] as $width) {
                $browser->resizeViewport($width, 1500)->pause(400)->screenshot("library-fine-return-{$width}");
                expect($overflow($browser))->toBeLessThanOrEqual(0);
            }

            // Lost: the price, ready to change, and where it goes.
            foreach ([360, 1280] as $width) {
                $browser->resizeViewport($width, 1100)->pause(300)->click('@lost')->waitFor('@condition-fine', 5)->pause(400)
                    ->assertInputValue('@fine-amount', '350.00')
                    ->screenshot("library-fine-lost-confirm-{$width}")
                    ->press(mb_strtoupper('Cancel'))->waitUntilMissing('[role="alertdialog"]', 5)->pause(300);
            }

            // Fine, taken back: charged.
            $browser->resizeViewport(1280, 1000)->keys('@counter-box', '{enter}')
                ->waitUntilMissing('@return-panel', 10)->pause(400)
                ->assertSee('₹10.00 late fine');
            expect($focused($browser))->toBe('counter-box');

            // The borrower's card: fines owed, and Waive through the app's dialog.
            $browser->visit('http://localhost:8001/library/counter?who='.$who)->waitFor('@fines-owed', 10)->pause(400);

            foreach ([360, 768, 1280] as $width) {
                $browser->resizeViewport($width, 1500)->pause(400)->screenshot("library-fine-owed-{$width}");
                expect($overflow($browser))->toBeLessThanOrEqual(0);
            }

            $browser->resizeViewport(360, 900)->script("document.querySelector('[dusk^=waive-]').click();");
            $browser->waitFor('@waive-reason', 5)->pause(300)->screenshot('library-fine-waive-360')
                ->type('#waiveReason', 'First time late')
                ->press(mb_strtoupper('Remove fine'))->waitUntilMissing('[role="alertdialog"]', 5)->pause(400)
                ->assertMissing('@fines-owed');

            // The Fines report.
            foreach ([[1280, 1800], [768, 2200], [360, 3200]] as [$width, $height]) {
                $browser->resize($width, $height)->visit('http://localhost:8001/library/reports?report=fines')
                    ->waitForText('Library reports', 10)->pause(900)
                    ->screenshot("library-fines-report-{$width}");
                expect($overflow($browser))->toBeLessThanOrEqual(0);
            }

            // Stock check: start, scan two numbers one after the other, without a click between.
            $browser->resize(1280, 1600)->visit('http://localhost:8001/library/reports?report=stock')
                ->waitFor('[data-start-check]', 10)->click('[data-start-check]')
                ->waitFor('[data-stock-box]', 10)->pause(400)
                ->type('[data-stock-box]', $copies[1]->accession_no)->keys('[data-stock-box]', '{enter}')
                ->type('[data-stock-box]', 'NOT-A-BOOK')->keys('[data-stock-box]', '{enter}')
                ->waitForText('NOT-A-BOOK', 10)->pause(600)
                ->assertSee('1 of 4 found');
            expect($focused($browser))->toBe('stock-box');

            foreach ([360, 768, 1280] as $width) {
                $browser->resizeViewport($width, 2000)->pause(400)->screenshot("library-stock-check-{$width}");
                expect($overflow($browser))->toBeLessThanOrEqual(0);
            }

            $browser->resizeViewport(1280, 1000)->click('[data-finish-lost]')->waitFor('[role="alertdialog"]', 5)->pause(300)
                ->screenshot('library-stock-finish-confirm-1280')
                ->press(mb_strtoupper('Cancel'))->waitUntilMissing('[role="alertdialog"]', 5);
        });
    } finally {
        $issueIds = LibraryIssue::query()->where('library_id', $library->id)->pluck('id');
        $demandIds = DB::table('library_fines')->where('library_id', $library->id)->whereNotNull('fee_demand_id')->pluck('fee_demand_id');
        $entryIds = DB::table('fee_ledger_entries')->whereIn('fee_demand_id', $demandIds)->pluck('id');
        DB::table('library_fines')->where('library_id', $library->id)->delete();
        DB::table('activity_logs')->where('subject_type', 'like', '%LedgerEntry%')->whereIn('subject_id', $entryIds)->delete();
        DB::table('fee_ledger_entries')->whereIn('id', $entryIds)->whereNotNull('reversal_of_id')->delete();
        DB::table('fee_ledger_entries')->whereIn('id', $entryIds)->delete();
        DB::table('fee_demands')->whereIn('id', $demandIds)->delete();
        $checkIds = DB::table('library_stock_checks')->where('library_id', $library->id)->pluck('id');
        DB::table('library_stock_check_scans')->whereIn('library_stock_check_id', $checkIds)->delete();
        DB::table('library_stock_checks')->whereIn('id', $checkIds)->delete();
        DB::table('library_issue_events')->whereIn('library_issue_id', $issueIds)->delete();
        DB::table('library_issues')->whereIn('id', $issueIds)->delete();
        DB::table('library_members')->where('library_id', $library->id)->delete();
        DB::table('library_copies')->where('library_id', $library->id)->delete();
        DB::table('library_books')->where('library_id', $library->id)->delete();
        DB::table('library_classes')->where('library_id', $library->id)->delete();
        DB::table('library_staff')->where('library_id', $library->id)->delete();
        DB::table('activity_logs')->where(fn ($q) => $q
            ->where(fn ($l) => $l->where('subject_type', 'Library')->where('subject_id', $library->id))
            ->orWhere(fn ($b) => $b->where('subject_type', 'LibraryBook')->where('subject_id', $book->id)))->delete();
        DB::table('libraries')->where('id', $library->id)->delete();
    }
});
