<?php

use App\Models\Enrollment;
use App\Models\Library\Library;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryMember;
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
| The Counter and Members screens at 360, 768 and 1280 (L-12, L-13,
| ADR-018), driven the way a scanner drives them: the code typed into the
| box, then Enter. Runs against the dev database, so it makes its own
| library on a class no other library has, and takes every row it made away
| again at the end - other agents run Dusk on the same database.
*/

it('lends, takes back and lists members at phone, tablet and laptop widths', function () {
    $context = app(SchoolContext::class);
    $owners = app(LibrarySetupService::class)->classOwners();

    // A class with at least two students this session that no library has
    // yet. Other agents' libraries may hold every class (demo data does):
    // then the same run is done with two members of staff instead.
    $class = SchoolClass::query()->where('is_active', true)->ordered()->get()
        ->first(fn ($c) => ! isset($owners[$c->id]) && Enrollment::query()->where('academic_session_id', $context->sessionId())->where('school_class_id', $c->id)->count() >= 2);

    $library = app(LibrarySetupService::class)->save(null, [
        'name' => 'A Dusk Counter Library', 'code' => 'ZQDK', ...Library::RULE_DEFAULTS,
        'max_books_student' => 2, 'is_active' => true, 'sort_order' => 0,
    ], $class ? [$class->id] : [], []);

    $people = $class
        ? Student::query()->whereIn('id', Enrollment::query()->where('academic_session_id', $context->sessionId())->where('school_class_id', $class->id)->select('student_id'))
            ->where('status', 'ACTIVE')->orderBy('id')->limit(2)->get()
        : Staff::query()->where('status', 'ACTIVE')->whereNotNull('employee_code')->orderBy('id')->limit(2)->get();
    [$holder, $borrower] = [$people[0], $people[1]];
    $borrowerId = $borrower instanceof Student ? $borrower->admission_no : $borrower->employee_code;

    $books = app(LibraryBookService::class);
    $book = $books->save(null, ['library_id' => $library->id, 'title' => 'The Story of My Experiments', 'author' => 'M. K. Gandhi', 'rack' => 'R-2']);
    $copies = $books->addCopies($book, 3);

    // One book out with the first student, three days late.
    $out = app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($library, $holder), [$copies[0]])->first();
    $out->forceFill(['due_on' => today()->subDays(3)->toDateString(), 'issued_at' => now()->subDays(18)])->save();

    $overflow = fn (Browser $b) => $b->script('return document.documentElement.scrollWidth - window.innerWidth;')[0];
    $focused = fn (Browser $b) => $b->script('return document.activeElement && document.activeElement.id;')[0];

    try {
        $this->browse(function (Browser $browser) use ($library, $class, $copies, $borrower, $borrowerId, $overflow, $focused) {
            $browser->resize(1280, 1000)->visit('http://localhost:8001/_dusk/login/1/web')
                ->visit('http://localhost:8001/library/counter')
                ->waitFor('@counter-box', 10)
                ->pause(500);

            // Work in our library: the switcher, when other libraries exist too.
            if (count($browser->elements('@library-switcher')) > 0) {
                $browser->click('@library-switcher')->pause(300)
                    ->script("Array.from(document.querySelectorAll('[role=menuitem]')).find(b => b.innerText.includes('A Dusk Counter Library')).click();");
                $browser->waitForTextIn('@library-switcher', mb_strtoupper('A Dusk Counter Library'), 20)->pause(500);
            }

            $browser->assertSeeIn('@library-switcher', mb_strtoupper('A Dusk Counter Library'));

            foreach ([360, 768, 1280] as $width) {
                $browser->resizeViewport($width, 1000)->pause(400)->screenshot("library-counter-start-{$width}");
                expect($overflow($browser))->toBeLessThanOrEqual(0);
            }

            // Two members of staff instead of a class: their own side.
            if (! $class) {
                $browser->resizeViewport(1280, 1000)->click('@people-staff')->waitForText('Or Pick From The Staff List', 10, true)->pause(300);
            }

            // The borrower's admission number, as the ID card's barcode types it.
            $browser->resizeViewport(1280, 1000)
                ->type('@counter-box', $borrowerId)->keys('@counter-box', '{enter}')
                ->waitFor('@borrower-card', 10)->pause(400);
            expect($focused($browser))->toBe('counter-box');

            // A book number, then one already out (refused in red).
            $browser->type('@counter-box', $copies[1]->accession_no)->keys('@counter-box', '{enter}')
                ->waitFor('@basket', 10)->pause(300)
                ->type('@counter-box', $copies[0]->accession_no)->keys('@counter-box', '{enter}')
                ->waitFor('@counter-notice', 10)->pause(300);
            expect($focused($browser))->toBe('counter-box');

            foreach ([360, 768, 1280] as $width) {
                $browser->resizeViewport($width, 1800)->pause(400)->screenshot("library-counter-lend-{$width}");
                expect($overflow($browser))->toBeLessThanOrEqual(0);
            }

            $browser->resizeViewport(1280, 1000)->click('@lend')->waitFor('@books-out', 10)->pause(400)
                ->assertMissing('@borrower-card');
            expect($focused($browser))->toBe('counter-box');

            // Take back: the book number in the list's search opens the pop-up.
            $browser->type('@out-box', $copies[0]->accession_no)->keys('@out-box', '{enter}')
                ->waitFor('@return-panel', 10)->pause(400)
                ->assertSee('3 days late');

            foreach ([360, 768, 1280] as $width) {
                $browser->resizeViewport($width, 1500)->pause(400)->screenshot("library-counter-return-{$width}");
                expect($overflow($browser))->toBeLessThanOrEqual(0);
            }

            $browser->resizeViewport(1280, 1000)->click('@condition-lost')->pause(700)
                ->screenshot('library-counter-lost-confirm-1280')
                ->click('@condition-ok')->pause(700)
                ->click('@return-panel [wire\\:click="takeBack"]')
                ->waitUntilMissing('@return-panel', 10)->pause(400)
                ->assertSee('It was 3 days late.');
            expect($focused($browser))->toBe('out-box');

            // Members.
            $browser->visit('http://localhost:8001/library/members'.($class ? '' : '?tab=staff&search='.urlencode($borrowerId)))
                ->waitFor('@auto-membership', 10)->pause(500);

            foreach ([360, 768, 1280] as $width) {
                $browser->resizeViewport($width, 1400)->pause(400)->screenshot("library-members-{$width}");
                expect($overflow($browser))->toBeLessThanOrEqual(0);
            }

            // Stop them taking books through the app's own dialog, with a reason.
            $browser->resizeViewport(360, 900)->pause(300)
                ->rowAction($borrower->fullName(), 'Stop from taking books')
                ->waitFor('[role="alertdialog"] textarea', 5)->pause(300)
                ->screenshot('library-members-block-360')
                ->type('[role="alertdialog"] textarea', 'Tore a page')
                ->script("Array.from(document.querySelectorAll('[role=alertdialog] button')).find(b => b.innerText.trim().toUpperCase() === 'YES, STOP').click();");
            $browser
                ->waitUntilMissing('[role="alertdialog"] textarea', 5)->pause(300)
                ->assertSee('Tore a page');

            if (! $class) {
                return;
            }

            // A library that does not make members by itself: the Add member drawer.
            $library->update(['auto_membership' => false]);
            $browser->visit('http://localhost:8001/library/members?class='.$class->id)->waitFor('@add-member', 10)->click('@add-member')->waitFor('@add-drawer', 10)->pause(700);

            foreach ([360, 1280] as $width) {
                $browser->resizeViewport($width, 1400)->pause(400)->screenshot("library-members-enrol-{$width}");
                expect($overflow($browser))->toBeLessThanOrEqual(0);
            }
        });

        expect(LibraryIssue::query()->where('library_id', $library->id)->open()->count())->toBe(1)
            ->and($copies[0]->fresh()->status)->toBe(LibraryCopy::STATUS_AVAILABLE);
    } finally {
        // Everything this test made, rows and all (events are append-only, so by table).
        $issueIds = LibraryIssue::query()->where('library_id', $library->id)->pluck('id');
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
        expect(LibraryMember::query()->where('library_id', $library->id)->exists())->toBeFalse();
    }
});
