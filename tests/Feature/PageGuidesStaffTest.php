<?php

use App\Livewire\Staff\StaffLogins;
use App\Livewire\StaffForm;
use App\Livewire\StaffImports;
use App\Livewire\StaffList;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\PermissionService;
use App\Support\Access\PageActions;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| "Show me how" on the Staff pages: the directory, the add/edit form (one
| guide per form step), the import page and Staff logins. Every page hands
| its view a walk-through, shows the button, and every balloon points at
| something that is really on the page. A balloon about a button the role
| does not have is left out.
*/

if (! function_exists('guideTargetsOnPage')) {
    /**
     * Assert the page has a walk-through with the given id, the "Show me how"
     * button, and every step's `data-guide` target in its HTML - except the
     * ones listed as shown only in another state.
     *
     * @param  list<string>  $conditional
     * @param  ?list<array{target?: string, title: string, body: string}>  $guide  the page's own when null
     * @return list<string> the targets the guide names
     */
    function guideTargetsOnPage(Testable $page, string $id, array $conditional = [], ?array $guide = null): array
    {
        $guide ??= $page->viewData('guide');

        expect($guide)->toBeArray()->not->toBeEmpty()
            ->and(count($guide))->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(10);

        $page->assertSee('Show me how')->assertSeeHtml('guide:'.$id);

        $targets = [];

        foreach ($guide as $step) {
            expect($step['title'] ?? '')->not->toBe('')
                ->and($step['body'] ?? '')->not->toBe('');

            if (! isset($step['target'])) {
                continue;
            }

            expect(preg_match('/\[data-guide="([^"]+)"\]/', $step['target'], $m))->toBe(1);
            $targets[] = $m[1];

            if (! in_array($m[1], $conditional, true)) {
                $page->assertSeeHtml('data-guide="'.$m[1].'"');
            }
        }

        // The first balloon is about the page, or at something always there.
        expect($guide[0]['target'] ?? null)->not->toBeIn(array_map(fn ($t) => '[data-guide="'.$t.'"]', $conditional));

        return $targets;
    }
}

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
});

/** A role that may open the staff directory and nothing more. */
function staffGuideViewer(): User
{
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, ['staff.view'], true);
    $permissions->setMany($role, ['staff.view:add', 'staff.view:edit', 'staff.view:delete', 'staff.export', ...PageActions::EVERYDAY], false);
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => $role->id]);
}

// ------------------------------------------------------- staff directory

describe('Staff directory', function () {
    it('walks the office through finding, opening and adding staff', function () {
        Staff::factory()->create(['first_name' => 'Neha', 'last_name' => 'Kulkarni']);

        $page = Livewire::actingAs($this->admin)->test(StaffList::class);

        expect(guideTargetsOnPage($page, 'staff-directory'))
            ->toBe(['filters', 'sort', 'row-actions', 'row-actions', 'tick', 'add-staff', 'import', 'export']);
    });

    it('skips the headings and the row menu on an empty list', function () {
        $page = Livewire::actingAs($this->admin)->test(StaffList::class);

        guideTargetsOnPage($page, 'staff-directory', conditional: ['sort', 'row-actions', 'tick']);
        $page->assertDontSeeHtml('data-guide="sort"');
    });

    it('does not tell somebody who can only look about adding, importing or exporting', function () {
        Staff::factory()->create(['first_name' => 'Neha', 'last_name' => 'Kulkarni']);

        $page = Livewire::actingAs(staffGuideViewer())->test(StaffList::class);

        expect(guideTargetsOnPage($page, 'staff-directory'))->toBe(['filters', 'sort', 'row-actions'])
            ->and(collect($page->viewData('guide'))->pluck('title')->all())->not->toContain('More in Actions');
        $page->assertDontSee('Add staff')->assertDontSee('Export to Excel');
    });
});

// ------------------------------------------------------------ staff form

describe('Staff form', function () {
    it('has a guide for every step of a new appointment', function () {
        $expected = [
            1 => ['form-steps', 'appointment', 'role', 'teaching', 'continue', 'save', 'cancel'],
            2 => ['person', 'flags', 'back', 'continue', 'save'],
            3 => ['contact', 'current-address', 'permanent-address', 'emergency', 'back', 'continue', 'save'],
            4 => ['qualification', 'teaching-subjects', 'board-needs', 'previous', 'back', 'continue', 'save'],
            5 => ['pf', 'bank', 'notes', 'back', 'continue', 'save'],
            // Salary: a step of its own for a payroll.structure holder (super admin here).
            6 => ['salary', 'back', 'continue', 'save'],
            7 => ['save-first', 'save-bottom', 'back'],
        ];
        $keys = array_column(StaffForm::stepDefinition(), 'key');

        foreach ($expected as $step => $targets) {
            $page = Livewire::actingAs($this->admin)->withQueryParams(['step' => $step])->test(StaffForm::class);

            expect(guideTargetsOnPage($page, 'staff-form-'.$keys[$step - 1]))->toBe($targets);
        }
    });

    it('explains uploading on the Documents step of a saved record', function () {
        $staff = Staff::factory()->create(['first_name' => 'Neha', 'last_name' => 'Kulkarni']);

        $page = Livewire::actingAs($this->admin)->withQueryParams(['step' => 7])
            ->test(StaffForm::class, ['staff' => $staff]);

        expect(guideTargetsOnPage($page, 'staff-form-documents'))
            ->toBe(['upload', 'upload-button', 'attached', 'back', 'save-bottom']);

        $first = Livewire::actingAs($this->admin)->withQueryParams(['step' => 1])->test(StaffForm::class, ['staff' => $staff]);
        expect($first->viewData('guide')[0]['title'])->toBe('Edit a staff member');
        guideTargetsOnPage($first, 'staff-form-appointment');
    });

    it('skips the Teaching boxes for non-teaching staff', function () {
        $page = Livewire::actingAs($this->admin)->withQueryParams(['step' => 4])->test(StaffForm::class)
            ->set('form.is_teaching', false);

        guideTargetsOnPage($page, 'staff-form-qualification', conditional: ['teaching-subjects', 'board-needs']);
        $page->assertDontSeeHtml('data-guide="teaching-subjects"');
    });
});

// ---------------------------------------------------------- staff import

describe('Staff import', function () {
    it('walks the office through the sheet, the upload and what comes back', function () {
        $page = Livewire::actingAs($this->admin)->test(StaffImports::class);

        expect(guideTargetsOnPage($page, 'staff-import'))
            ->toBe(['how-it-works', 'template', 'upload', 'imports', 'imports', 'back']);
    });

    it('does not tell somebody who may not import about uploading', function () {
        $page = Livewire::actingAs(staffGuideViewer())->test(StaffImports::class);

        expect(guideTargetsOnPage($page, 'staff-import'))->toBe(['how-it-works', 'template', 'imports', 'back'])
            ->and(collect($page->viewData('guide'))->pluck('title')->all())->not->toContain('Upload a sheet');
    });
});

// ----------------------------------------------------------- staff logins

describe('Staff logins', function () {
    beforeEach(function () {
        $this->office = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
        $this->ravi = Staff::factory()->create(['first_name' => 'Ravi', 'last_name' => 'Kumar', 'user_id' => null]);
    });

    it('walks through finding, ticking and changing logins', function () {
        // The action bar shows once somebody is ticked; the result after an action.
        $page = Livewire::actingAs($this->office)->test(StaffLogins::class);

        expect(guideTargetsOnPage($page, 'staff-logins', conditional: ['bulk-bar', 'result']))
            ->toBe(['filters', 'tick', 'bulk-bar', 'result', 'row-open', 'export', 'back']);
    });

    it('points at the action bar once somebody is ticked, and the result after an action', function () {
        $page = Livewire::actingAs($this->office)->test(StaffLogins::class)
            ->set('selected', [$this->ravi->id]);

        guideTargetsOnPage($page, 'staff-logins', conditional: ['result']);

        $page->call('ask', 'off')->call('run');
        guideTargetsOnPage($page, 'staff-logins', conditional: ['bulk-bar']);
        $page->assertSeeHtml('data-guide="result"');
    });

    it('stays shut to somebody without the ability', function () {
        $clerk = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id')]);

        Livewire::actingAs($clerk)->test(StaffLogins::class)->assertForbidden();
    });
});
