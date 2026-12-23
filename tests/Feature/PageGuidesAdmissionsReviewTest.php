<?php

use App\Livewire\Admissions\ApplicationList;
use App\Livewire\Admissions\ApplicationReview;
use App\Livewire\Admissions\ScanUpload;
use App\Models\AdmissionApplication;
use App\Models\Role;
use App\Models\User;
use App\Support\Access\RoleAbilities;
use App\Support\Admissions\Reading\AdmissionFormReader;
use App\Support\Admissions\Reading\FakeAdmissionFormReader;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

require_once __DIR__.'/Admissions/helpers.php';

/*
| "Show me how" on Applications and on one application (Review): each page
| hands its view a walk-through, shows the button, and every balloon points at
| a thing that is really on the page (x-guide skips one that is not, so a typo
| in a target would silently drop a step).
|
| Targets that are conditional on purpose:
| - admissions-applications: open-application - the first row's name, only
|   when the list has a row; scan-forms - only with admissions.scan.
| - admissions-review: scan - only beside a paper (OFFLINE) form; decision -
|   only while the application waits for review and the user may edit it.
| Steps with no target (about the whole screen): the first review step.
*/

beforeEach(fn () => admissionSetup($this));

/**
 * The page's guide is there, "Show me how" is shown, and every target the
 * page has not been told to leave out is in the HTML.
 *
 * @param  list<string>  $conditional
 */
function assertAdmissionsReviewGuide(Testable $page, array $conditional = []): void
{
    $steps = $page->viewData('guide');
    $html = $page->html();

    expect($steps)->toBeArray()->not->toBeEmpty()
        ->and(count($steps))->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(6)
        ->and($html)->toContain('Show me how');

    foreach ($steps as $step) {
        expect($step['title'] ?? '')->not->toBe('')
            ->and($step['body'] ?? '')->not->toBe('');

        if (! isset($step['target'])) {
            continue;
        }

        expect($step['target'])->toMatch('/^\[data-guide="[a-z-]+"\]$/');
        $name = (string) preg_replace('/^\[data-guide="([a-z-]+)"\]$/', '$1', $step['target']);

        if (! in_array($name, $conditional, true)) {
            expect($html)->toContain('data-guide="'.$name.'"');
        }
    }
}

it('walks through Applications, the first row once there is one', function () {
    // Empty list: the row's link is not there, everything else is.
    $empty = Livewire::actingAs($this->admin)->test(ApplicationList::class)->assertSee('Show me how');
    expect($empty->html())->not->toContain('data-guide="open-application"');
    assertAdmissionsReviewGuide($empty, ['open-application', 'scan-forms']);

    // With applications: the first row - and only the first - carries it.
    submittedApplication();
    submittedApplication(['first_name' => 'Kabir']);
    $page = Livewire::actingAs($this->admin)->test(ApplicationList::class);
    expect(substr_count($page->html(), 'data-guide="open-application"'))->toBe(1);
    assertAdmissionsReviewGuide($page, ['scan-forms']);
});

it('points at Scan paper forms only for someone who may scan', function () {
    $admin = Livewire::actingAs($this->admin)->test(ApplicationList::class);
    expect($admin->html())->toContain('data-guide="scan-forms"');

    // A role given the register but not the scanner: the teacher role, set by hand.
    $role = Role::where('code', 'teacher')->firstOrFail();
    DB::table('role_abilities')->insert(['role_id' => $role->id, 'ability' => 'admissions.applications', 'created_at' => now(), 'updated_at' => now()]);
    $role->forceFill(['abilities_configured_at' => now()])->save();
    app(RoleAbilities::class)->forget();
    $clerk = User::factory()->create(['role_id' => $role->id]);

    submittedApplication();
    $page = Livewire::actingAs($clerk)->test(ApplicationList::class);
    expect($page->html())->not->toContain('data-guide="scan-forms"')
        ->and($page->html())->toContain('data-guide="open-application"');
    assertAdmissionsReviewGuide($page, ['scan-forms']);
});

it('leaves the decision bar out for someone who may only look', function () {
    $application = submittedApplication();
    $clerk = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id')]);

    $page = Livewire::actingAs($clerk)->test(ApplicationReview::class, ['application' => $application]);
    expect($page->html())->not->toContain('data-guide="decision"');
    assertAdmissionsReviewGuide($page, ['scan', 'decision']);
});

it('walks through an online application waiting for review', function () {
    $application = submittedApplication();

    $page = Livewire::actingAs($this->admin)->test(ApplicationReview::class, ['application' => $application])
        ->assertSee('Show me how');

    // Online: no scan beside it; the decision bar is there.
    expect($page->html())->not->toContain('data-guide="scan"')
        ->and($page->html())->toContain('data-guide="decision"');
    assertAdmissionsReviewGuide($page, ['scan']);
});

it('walks through a scanned paper form, with the scan beside it', function () {
    app()->instance(AdmissionFormReader::class, new FakeAdmissionFormReader(fields: [
        'school_class_id' => ['value' => (string) $this->six->id, 'confidence' => 'high'],
        'first_name' => ['value' => 'Meera', 'confidence' => 'high'],
        'last_name' => ['value' => 'Iyer', 'confidence' => 'high'],
    ]));

    Livewire::actingAs($this->admin)->test(ScanUpload::class)
        ->set('scans', [admissionPdf('form.pdf')])
        ->call('storeScan')
        ->assertHasNoErrors();

    $application = AdmissionApplication::query()->where('source', 'OFFLINE')->firstOrFail();

    // Every target is on the page for a paper form waiting for review.
    assertAdmissionsReviewGuide(Livewire::actingAs($this->admin)->test(ApplicationReview::class, ['application' => $application]));
});

it('drops the decision bar balloon once the application is decided', function () {
    $application = submittedApplication();
    Livewire::actingAs($this->admin)->test(ApplicationReview::class, ['application' => $application])
        ->call('askReject')->set('rejectReason', 'Class is full.')->call('reject')->assertHasNoErrors();

    $page = Livewire::actingAs($this->admin)->test(ApplicationReview::class, ['application' => $application->fresh()]);
    expect($page->html())->not->toContain('data-guide="decision"');
    assertAdmissionsReviewGuide($page, ['scan', 'decision']);
});

it('names the guide after the page, once per page', function () {
    $application = submittedApplication();

    expect(Livewire::actingAs($this->admin)->test(ApplicationList::class)->html())->toContain('guide:admissions-applications')
        ->and(Livewire::actingAs($this->admin)->test(ApplicationReview::class, ['application' => $application])->html())->toContain('guide:admissions-review');
});
