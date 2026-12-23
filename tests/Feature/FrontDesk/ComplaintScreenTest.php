<?php

use App\Livewire\FrontDesk\ComplaintList;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\FrontDesk\Complaint;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\User;
use App\Services\ComplaintService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| The Complaints page (M23-34, M23-36): write a complaint, give it to
| somebody, solve it - all on one screen - and a teacher given one sees only
| theirs. Every rule is ComplaintService's; these hold the screen to it.
|
| Saturday 10 October 2026.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-10 10:00'));
    Storage::fake(config('uploads.disk', 'local'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $six->sections()->attach($a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $person = function (string $role, string $first, string $last) {
        $roleRow = Role::firstOrCreate(['code' => $role], ['name' => ucfirst($role)]);
        $user = User::factory()->create(['name' => "{$first} {$last}", 'role_id' => $roleRow->id]);
        $staff = Staff::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => $last, 'mobile' => '9000000000',
            'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $roleRow->id, 'user_id' => $user->id,
        ]);

        return [$user, $staff];
    };

    [$this->desk] = $person('receptionist', 'Rina', 'Pal');
    [$this->teacher, $this->teacherStaff] = $person('teacher', 'Asha', 'Rao');
    [$this->other, $this->otherStaff] = $person('teacher', 'Bina', 'Roy');
    [$this->head] = $person('principal', 'Meera', 'Sen');

    $this->write = fn (array $more = []) => app(ComplaintService::class)->save($this->desk, array_merge([
        'complainant_type' => 'OTHER', 'complainant_name' => 'Ramesh Kumar', 'mobile' => '9876543210',
        'type' => 'TRANSPORT', 'description' => 'The bus came 40 minutes late.',
    ], $more));
});

// ---------------------------------------------------------------- access

it('opens for the desk and is a 403 for a teacher given nothing', function () {
    $this->actingAs($this->desk)->get(route('frontdesk.complaints'))
        ->assertOk()->assertSee('New complaint');

    $this->actingAs($this->teacher)->get(route('frontdesk.complaints'))->assertForbidden();
    $this->actingAs($this->teacher)->get(route('frontdesk.complaints.mine'))->assertForbidden();
});

it('shows a teacher only the complaint given to them, from the bell link', function () {
    $mine = ($this->write)(['complainant_name' => 'Mine Person', 'assigned_staff_id' => $this->teacherStaff->id]);
    $theirs = ($this->write)(['complainant_name' => 'Theirs Person', 'assigned_staff_id' => $this->otherStaff->id]);

    $url = $this->teacher->notifications()->first()->data['url'];
    expect($url)->toContain('given-to-me');

    $this->actingAs($this->teacher)->get($url)
        ->assertOk()
        ->assertSee('Complaints given to you')
        ->assertSee('Mine Person')
        ->assertDontSee('Theirs Person')
        ->assertDontSee('New complaint');

    // Asking for the other one by its id opens nothing.
    Livewire::actingAs($this->teacher)->withQueryParams(['complaint' => $theirs->id])
        ->test(ComplaintList::class)
        ->assertSet('viewingId', null)
        ->assertDontSee('Theirs Person');

    // Nor its file.
    $withFile = app(ComplaintService::class)->save($this->desk, [
        'complainant_type' => 'OTHER', 'complainant_name' => 'Photo', 'type' => 'PROPERTY', 'description' => 'Broken.',
        'assigned_staff_id' => $this->otherStaff->id,
    ], UploadedFile::fake()->image('a.jpg'));
    $this->actingAs($this->teacher)->get(route('frontdesk.complaints.file', $withFile->files->first()->id))->assertNotFound();
    $this->actingAs($this->other)->get(route('frontdesk.complaints.file', $withFile->files->first()->id))->assertOk();

    // And the teacher can solve their own.
    Livewire::actingAs($this->teacher)->test(ComplaintList::class)
        ->call('view', $mine->id)
        ->set('reply.status', 'RESOLVED')
        ->set('reply.resolution', 'Spoke to the driver.')
        ->call('sendReply')
        ->assertHasNoErrors();

    expect($mine->fresh()->status)->toBe(Complaint::RESOLVED);
});

// ------------------------------------------------------- write, give, solve

it('writes a complaint, gives it to somebody, and solves it on one screen', function () {
    $page = Livewire::actingAs($this->desk)->test(ComplaintList::class)
        ->call('compose')
        ->set('form.complainant_type', 'STAFF')
        ->set('form.complainant_id', $this->otherStaff->id)
        ->assertSet('form.complainant_name', 'Bina Roy')
        ->assertSet('form.mobile', '9000000000')
        ->set('form.type', 'CANTEEN')
        ->set('form.source', 'IN_PERSON')
        ->set('form.description', 'Food was cold.')
        ->set('file', UploadedFile::fake()->image('plate.jpg'))
        ->call('save')
        ->assertHasNoErrors();

    $c = Complaint::firstOrFail();
    expect($c->complainant_name)->toBe('Bina Roy')->and($c->files)->toHaveCount(1);
    $page->assertSet('viewingId', $c->id);

    $page->set('giveTo', (string) $this->teacherStaff->id)->call('assign')->assertHasNoErrors();
    expect($c->fresh()->assigned_staff_id)->toBe($this->teacherStaff->id)
        ->and($this->teacher->notifications()->count())->toBe(1);

    // The desk cannot solve it...
    $page->set('reply.status', 'RESOLVED')->set('reply.resolution', 'Done')->call('sendReply')
        ->assertHasErrors('reply.status');

    // ... but moves it along with a note.
    $page->set('reply.status', 'IN_PROGRESS')->set('reply.note', 'Told the canteen.')->call('sendReply')->assertHasNoErrors();
    expect($c->fresh()->status)->toBe(Complaint::IN_PROGRESS);

    // The head solves it, and must say what was done.
    $head = Livewire::actingAs($this->head)->test(ComplaintList::class)->call('view', $c->id)
        ->set('reply.status', 'RESOLVED')->call('sendReply')
        ->assertHasErrors('reply.resolution');
    $head->set('reply.resolution', 'New heater in the canteen.')->call('sendReply')->assertHasNoErrors()
        ->assertSet('tab', 'RESOLVED')
        ->assertSee('New heater in the canteen.');

    expect($c->fresh()->status)->toBe(Complaint::RESOLVED);
});

it('says what is missing on the form', function () {
    Livewire::actingAs($this->desk)->test(ComplaintList::class)
        ->call('compose')
        ->set('form.complainant_type', 'OTHER')
        ->call('save')
        ->assertHasErrors('form.complainant_name');

    Livewire::actingAs($this->desk)->test(ComplaintList::class)
        ->call('compose')
        ->call('save')
        ->assertHasErrors('form.complainant_id');

    expect(Complaint::count())->toBe(0);
});

it('finds a parent by name in the form', function () {
    Livewire::actingAs($this->desk)->test(ComplaintList::class)
        ->call('compose')
        ->set('parentSearch', 'zz')
        ->assertSee('No parent found');
});

// ---------------------------------------------------------------- the list

it('counts each tab and paints a complaint open seven days or more', function () {
    ($this->write)(['complainant_name' => 'Old One', 'complained_on' => '2026-10-01']);
    ($this->write)(['complainant_name' => 'New One']);
    $solved = ($this->write)(['complainant_name' => 'Solved One']);
    app(ComplaintService::class)->update($this->head, $solved, ['status' => 'RESOLVED', 'resolution' => 'Fixed']);

    Livewire::actingAs($this->desk)->test(ComplaintList::class)
        ->assertViewHas('counts', ['OPEN' => 2, 'IN_PROGRESS' => 0, 'RESOLVED' => 1, 'CLOSED' => 0])
        ->assertSee('Old One')->assertSee('Open 9 days')->assertSeeHtml('bg-error-fill text-error')
        ->assertDontSee('Solved One')
        ->call('showTab', 'RESOLVED')
        ->assertSee('Solved One')->assertDontSee('Old One');
});

it('removes a complaint only after the app’s own confirm, and only with the action', function () {
    $c = ($this->write)();

    Livewire::actingAs($this->desk)->test(ComplaintList::class)
        ->call('confirmRemove', $c->id)
        ->call('remove');
    expect(Complaint::find($c->id))->not->toBeNull();

    Livewire::actingAs($this->head)->test(ComplaintList::class)
        ->call('confirmRemove', $c->id)
        ->assertSee('Remove this complaint?')
        ->call('remove');
    expect(Complaint::find($c->id))->toBeNull()->and(Complaint::withTrashed()->find($c->id))->not->toBeNull();
});

it('writes the complaint into the activity log', function () {
    ($this->write)();

    expect(ActivityLog::query()->where('subject_type', 'Complaint')->count())->toBeGreaterThan(0);
});

// ------------------------------------------------------------- the guides

if (! function_exists('complaintGuideTargets')) {
    /** @param  list<array{target?: string, title: string, body: string}>  $guide */
    function complaintGuideTargets(Testable $page, array $guide, array $conditional = []): void
    {
        expect($guide)->not->toBeEmpty()->and(count($guide))->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(10);

        foreach ($guide as $step) {
            expect($step['title'] ?? '')->not->toBe('')->and($step['body'] ?? '')->not->toBe('');

            if (isset($step['target']) && preg_match('/\[data-guide="([^"]+)"\]/', $step['target'], $m) && ! in_array($m[1], $conditional, true)) {
                $page->assertSeeHtml('data-guide="'.$m[1].'"');
            }
        }
    }
}

it('has a Show me how guide whose every balloon points at something on the page', function () {
    $c = ($this->write)(['assigned_staff_id' => $this->teacherStaff->id]);

    $page = Livewire::actingAs($this->desk)->test(ComplaintList::class);
    $page->assertSee('Show me how')->assertSeeHtml('guide:frontdesk-complaints');
    complaintGuideTargets($page, $page->viewData('guide'));

    $page->call('compose');
    complaintGuideTargets($page, $page->viewData('formGuide'));

    $page->call('closePanel')->call('view', $c->id);
    complaintGuideTargets($page, $page->viewData('viewGuide'), ['complaint-give']);

    $mine = Livewire::actingAs($this->teacher)->test(ComplaintList::class);
    complaintGuideTargets($mine, $mine->viewData('guide'));
});
