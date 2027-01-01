<?php

use App\Livewire\Communication\NoticeBoard;
use App\Livewire\Communication\Notices;
use App\Livewire\Dashboard;
use App\Models\AcademicSession;
use App\Models\Notice;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\NoticeService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;

/*
| The notice board (M23-05): what goes up, who sees it, when it comes down,
| and the fact that the dashboard and the board read the same answer.
|
| Wednesday 9 September 2026.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->notices = app(NoticeService::class);

    $teacherRole = Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher']);
    $clerkRole = Role::firstOrCreate(['code' => 'clerk'], ['name' => 'Office clerk']);
    $principalRole = Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal']);

    $person = function (string $email, Role $role, ?bool $teaching) {
        $user = User::factory()->create(['email' => $email, 'role_id' => $role->id]);

        if ($teaching !== null) {
            Staff::factory()->create([
                'school_id' => $this->school->id, 'user_id' => $user->id,
                'status' => 'ACTIVE', 'is_teaching' => $teaching, 'role_id' => $role->id,
            ]);
        }

        return $user->fresh();
    };

    $this->teacher = $person('teacher@test', $teacherRole, true);
    $this->clerk = $person('clerk@test', $clerkRole, false);
    $this->principal = $person('head@test', $principalRole, true);
    // An office login belonging to no one person - it has no staff record.
    $this->desk = $person('desk@test', $clerkRole, null);
});

/** Put a notice straight on the board. */
function post(array $overrides = []): Notice
{
    $service = app(NoticeService::class);

    return $service->publish($service->save(array_merge([
        'title' => 'School closes at 12:30 on Saturday',
        'audience' => 'ALL',
        'publish_on' => '2026-09-09',
    ], $overrides)), test()->principal->id);
}

// -------------------------------------------------------------- writing

it('will not put up a notice with no title', function () {
    expect(fn () => $this->notices->save(['title' => '  ']))
        ->toThrow(RuntimeException::class, 'needs a title');
});

it('will not accept an event without the date it happens on', function () {
    expect(fn () => $this->notices->save(['title' => 'Sports day', 'kind' => 'EVENT']))
        ->toThrow(RuntimeException::class, 'date it happens on');
});

it('will not let a notice come down before it goes up', function () {
    expect(fn () => $this->notices->save([
        'title' => 'Uniform', 'publish_on' => '2026-09-20', 'expires_on' => '2026-09-15',
    ]))->toThrow(RuntimeException::class, 'before it goes up');
});

it('starts every notice as a draft that nobody can see', function () {
    $draft = $this->notices->save(['title' => 'Still being written']);

    expect($draft->status)->toBe(Notice::DRAFT)
        ->and($this->notices->forUser($this->teacher))->toBeEmpty();
});

it('drops the event fields when a notice is no longer an event', function () {
    $notice = $this->notices->save([
        'title' => 'Sports day', 'kind' => 'EVENT', 'event_on' => '2026-09-20',
        'event_time' => '08:00', 'venue' => 'Ground',
    ]);

    $plain = $this->notices->save(['title' => 'Sports day', 'kind' => 'NOTICE'], $notice);

    expect($plain->event_on)->toBeNull()
        ->and($plain->event_time)->toBeNull()
        ->and($plain->venue)->toBeNull();
});

// ------------------------------------------------------------- who sees it

it('shows an everybody notice to everybody, with or without a staff record', function () {
    post();

    foreach ([$this->teacher, $this->clerk, $this->principal, $this->desk] as $user) {
        expect($this->notices->forUser($user))->toHaveCount(1);
    }
});

it('keeps a teaching notice off the office dashboard, and the other way round', function () {
    post(['title' => 'Question papers due', 'audience' => 'TEACHING']);
    post(['title' => 'Fee counter hours', 'audience' => 'OFFICE']);

    expect($this->notices->forUser($this->teacher)->pluck('title')->all())->toBe(['Question papers due'])
        ->and($this->notices->forUser($this->clerk)->pluck('title')->all())->toBe(['Fee counter hours'])
        // No staff record: neither group is theirs.
        ->and($this->notices->forUser($this->desk))->toBeEmpty();
});

it('keeps a heads-only notice to the heads', function () {
    post(['title' => 'Affiliation file review', 'audience' => 'HEADS']);

    expect($this->notices->forUser($this->principal))->toHaveCount(1)
        ->and($this->notices->forUser($this->teacher))->toBeEmpty()
        ->and($this->notices->forUser($this->clerk))->toBeEmpty();
});

// --------------------------------------------------------- when it shows

it('waits until the day it is meant to show', function () {
    post(['title' => 'Next week', 'publish_on' => '2026-09-14']);

    expect($this->notices->forUser($this->teacher))->toBeEmpty()
        ->and($this->notices->forUser($this->teacher, 5, Carbon::parse('2026-09-14')))->toHaveCount(1);
});

it('comes off the board by itself once it has expired', function () {
    post(['title' => 'Old news', 'publish_on' => '2026-09-01', 'expires_on' => '2026-09-08']);

    expect($this->notices->forUser($this->teacher))->toBeEmpty();
});

it('stays up when it has no end date', function () {
    post(['title' => 'Forever', 'publish_on' => '2026-09-01', 'expires_on' => null]);

    expect($this->notices->forUser($this->teacher, 5, Carbon::parse('2027-01-01')))->toHaveCount(1);
});

it('puts a pinned notice above everything else', function () {
    post(['title' => 'Ordinary', 'publish_on' => '2026-09-09']);
    post(['title' => 'Important', 'publish_on' => '2026-09-01', 'is_pinned' => true]);

    expect($this->notices->forUser($this->teacher)->first()->title)->toBe('Important');
});

// ---------------------------------------------------------------- events

it('lists events by when they happen, and forgets the ones that have been', function () {
    post(['title' => 'Sports day', 'kind' => 'EVENT', 'event_on' => '2026-09-20']);
    post(['title' => 'PTM', 'kind' => 'EVENT', 'event_on' => '2026-09-12']);
    post(['title' => 'Last week’s quiz', 'kind' => 'EVENT', 'event_on' => '2026-09-02']);

    expect($this->notices->upcomingFor($this->teacher)->pluck('title')->all())
        ->toBe(['PTM', 'Sports day']);
});

it('says when and where an event is, in one line', function () {
    $event = post([
        'title' => 'PTM', 'kind' => 'EVENT', 'event_on' => '2026-09-12',
        'event_time' => '09:00', 'venue' => 'Primary wing',
    ]);

    expect($event->whenLabel())->toBe('12/09/2026 · 09:00 · Primary wing');
});

// ------------------------------------------------------------ publishing

it('tells everybody it is for, and not the person who put it up', function () {
    post(['audience' => 'TEACHING']);

    expect($this->teacher->unreadNotifications()->count())->toBe(1)
        ->and($this->clerk->unreadNotifications()->count())->toBe(0)
        // The principal wrote it.
        ->and($this->principal->unreadNotifications()->count())->toBe(0);

    $notice = $this->teacher->unreadNotifications()->first()->data;
    expect($notice['title'])->toBe('School closes at 12:30 on Saturday')
        // The reading page: this goes to everybody the notice is for, and only
        // the admin and principal may open the writing one.
        ->and($notice['url'])->toStartWith('/notifications?show=notices&notice=');
});

it('does not tell anybody twice when publish is pressed again', function () {
    $notice = post();

    $this->notices->publish($notice->fresh(), $this->principal->id);

    expect($this->teacher->unreadNotifications()->count())->toBe(1);
});

it('takes a notice down without losing it', function () {
    $notice = post();

    $this->notices->archive($notice);

    expect($this->notices->forUser($this->teacher))->toBeEmpty()
        ->and(Notice::count())->toBe(1);
});

it('refuses to delete a notice that is on the board', function () {
    $notice = post();

    expect(fn () => $this->notices->delete($notice))
        ->toThrow(RuntimeException::class, 'part of its record');

    // A draft is nobody's record yet.
    $draft = $this->notices->save(['title' => 'Draft']);
    $this->notices->delete($draft);

    expect(Notice::count())->toBe(1);
});

// ------------------------------------------------------------ the screens

it('writes and publishes from the board screen in one press', function () {
    Livewire::actingAs($this->principal)->test(NoticeBoard::class)
        ->call('compose')
        ->set('form.title', 'Staff meeting on Friday')
        ->set('form.audience', 'ALL')
        ->set('form.publish_on', '2026-09-09')
        ->call('saveAndPublish')
        ->assertHasNoErrors();

    expect(Notice::where('title', 'Staff meeting on Friday')->value('status'))->toBe(Notice::PUBLISHED)
        ->and($this->teacher->unreadNotifications()->count())->toBe(1);
});

it('says why the board refused something, without writing it', function () {
    Livewire::actingAs($this->principal)->test(NoticeBoard::class)
        ->call('compose')
        ->set('form.title', 'Sports day')
        ->set('form.kind', 'EVENT')
        ->set('form.event_on', '')
        ->call('saveAndPublish')
        ->assertDispatched('toast', variant: 'error');

    expect(Notice::count())->toBe(0);
});

it('shows the board on the dashboard, filtered to the person reading it', function () {
    post(['title' => 'Everybody notice']);
    post(['title' => 'Teachers only', 'audience' => 'TEACHING']);
    post(['title' => 'Sports day', 'kind' => 'EVENT', 'event_on' => '2026-09-20']);

    Livewire::actingAs($this->teacher)->test(Dashboard::class)
        ->assertSee('Everybody notice')
        ->assertSee('Teachers only')
        ->assertSee('Sports day');

    Livewire::actingAs($this->clerk)->test(Dashboard::class)
        ->assertSee('Everybody notice')
        ->assertDontSee('Teachers only');
});

it('tells a dashboard with an empty board so, rather than showing nothing', function () {
    Livewire::actingAs($this->teacher)->test(Dashboard::class)
        ->assertSee('Nothing on the board today.')
        ->assertSee('Nothing in the diary.');
});

// ------------------------------------------------------- who may write one

it('lets only the admin and the principal write a notice', function () {
    $coordinatorRole = Role::firstOrCreate(['code' => 'coordinator'], ['name' => 'Coordinator']);
    $adminRole = Role::firstOrCreate(['code' => 'admin'], ['name' => 'Administrator']);

    $coordinator = User::factory()->create(['role_id' => $coordinatorRole->id]);
    $admin = User::factory()->create(['role_id' => $adminRole->id]);

    foreach ([$this->principal, $admin] as $mayWrite) {
        expect(Gate::forUser($mayWrite)->allows('notices.manage'))->toBeTrue();
    }

    // A teacher, the office and even a coordinator read the board; they do
    // not speak for the school on it.
    foreach ([$this->teacher, $this->clerk, $this->desk, $coordinator] as $mayNot) {
        expect(Gate::forUser($mayNot)->allows('notices.manage'))->toBeFalse();
    }
});

it('turns a teacher away from the board screen entirely', function () {
    $this->actingAs($this->teacher)->get('/communication/notices')->assertForbidden();

    $this->actingAs($this->principal)->get('/communication/notices')->assertOk();
});

it('refuses the board and every button on it to somebody who may not write', function () {
    // The page itself.
    $this->actingAs($this->teacher)->get('/communication/notices')->assertForbidden();
    Livewire::actingAs($this->teacher)->test(NoticeBoard::class)->assertForbidden();

    // Every button on the page is a request to /livewire/update, which never
    // passes through the page's route - so the guard has to travel with the
    // component. Livewire re-applies the page's `can:` middleware to each of
    // those requests, because Authorize is one of the middleware it persists.
    $routes = Route::getRoutes();
    $routes->refreshNameLookups();

    expect($routes->getByName('communication.notices')->gatherMiddleware())->toContain('can:notices.manage')
        ->and(app(PersistentMiddleware::class)->getPersistentMiddleware())->toContain(Authorize::class);
});

it('does not offer the notice board in a teacher’s sidebar', function () {
    // By the link, not by the words: "Notice board" is also the title of the
    // dashboard panel that every member of staff does see.
    $this->actingAs($this->teacher)->get('/dashboard')
        ->assertOk()
        ->assertDontSee('/communication/notices');

    // The menu hides an entry whose ability is defined and denied, so nobody
    // is shown a door they cannot open.
    $this->actingAs($this->principal)->get('/dashboard')
        ->assertOk()
        ->assertSee('/communication/notices');
});

// --------------------------------------------------------- reading them

it('lets a teacher open a notice from the link the bell sent', function () {
    $notice = post();

    $url = $this->teacher->unreadNotifications()->first()->data['url'];

    expect($url)->toBe('/notifications?show=notices&notice='.$notice->id);

    $this->actingAs($this->teacher)->get($url)
        ->assertOk()
        ->assertSee('School closes at 12:30 on Saturday');

    // A link sent before notices moved still lands on the same notice.
    $this->actingAs($this->teacher)->get('/notices?notice='.$notice->id)
        ->assertRedirect('/notifications?show=notices&notice='.$notice->id);
});

it('opens the notice the link points at, and only that one', function () {
    $wanted = post(['title' => 'Staff meeting', 'body' => 'In the library at 3.']);
    post(['title' => 'Uniform change', 'body' => 'From Monday.']);

    Livewire::actingAs($this->teacher)->withQueryParams(['notice' => $wanted->id])->test(Notices::class)
        ->assertSee('In the library at 3.')
        ->assertDontSee('From Monday.');
});

it('does not describe a notice that was never for this reader', function () {
    $heads = post(['title' => 'Affiliation file review', 'audience' => 'HEADS']);

    Livewire::actingAs($this->teacher)->withQueryParams(['notice' => $heads->id])->test(Notices::class)
        ->assertSee('no longer on the board for you')
        ->assertDontSee('Affiliation file review');
});

it('still shows a notice the reader was told about after it has come down', function () {
    $old = post(['title' => 'Old news', 'publish_on' => '2026-09-01', 'expires_on' => '2026-09-05']);

    Livewire::actingAs($this->teacher)->withQueryParams(['notice' => $old->id])->test(Notices::class)
        ->assertSee('Old news')
        ->assertSee('no longer on the board');
});

// ------------------------------------------------------ figures as links

it('narrows the list in place from each figure, and a second click shows all again', function () {
    $board = Livewire::actingAs($this->principal)->test(NoticeBoard::class);

    // Each tile keeps its address as the no-script fallback and filters in place.
    foreach (['LIVE', 'UPCOMING', 'DRAFT', 'EXPIRING'] as $show) {
        $board->assertSeeHtml('href="'.e(route('communication.notices', ['show' => $show])).'" wire:click.prevent="$set(&#039;status&#039;, &#039;'.$show.'&#039;)"');
    }

    // Picked: the tile is marked, and clicking it again goes back to everything.
    $board->set('status', 'LIVE')
        ->assertSeeHtml('wire:click.prevent="$set(&#039;status&#039;, &#039;ALL&#039;)"')
        ->assertSeeHtml('aria-current="true"');
});

it('narrows the board to exactly what each figure counts', function () {
    post(['title' => 'Uniform from Monday']);
    post(['title' => 'Fee window closes', 'expires_on' => '2026-09-12']);
    // Put up for later: published, but not on the board yet.
    post(['title' => 'Sports day', 'kind' => 'EVENT', 'event_on' => '2026-09-20', 'publish_on' => '2026-09-15']);
    // Published once, and past its end date: not on the board any more.
    post(['title' => 'Old circular', 'publish_on' => '2026-09-01', 'expires_on' => '2026-09-05']);
    $this->notices->save(['title' => 'Still being written']);

    expect($this->notices->summary())->toMatchArray(['live' => 2, 'upcoming' => 1, 'drafts' => 1, 'expiring' => 1]);

    $board = fn (string $show) => $this->notices->board($show)->pluck('title')->sort()->values()->all();

    expect($board('LIVE'))->toBe(['Fee window closes', 'Uniform from Monday'])
        ->and($board('UPCOMING'))->toBe(['Sports day'])
        ->and($board('DRAFT'))->toBe(['Still being written'])
        ->and($board('EXPIRING'))->toBe(['Fee window closes'])
        ->and($board('PUBLISHED'))->toHaveCount(4)
        ->and($board('ALL'))->toHaveCount(5);

    // And the screen reads the same slice from its address.
    Livewire::actingAs($this->principal)->withQueryParams(['show' => 'EXPIRING'])->test(NoticeBoard::class)
        ->assertSet('status', 'EXPIRING')
        ->assertSee('Fee window closes')
        ->assertDontSee('Uniform from Monday')
        ->assertDontSee('Old circular');

    // A slice with nothing in it is not an empty board.
    Livewire::actingAs($this->principal)->withQueryParams(['show' => 'UPCOMING', 'kind' => 'NOTICE'])->test(NoticeBoard::class)
        ->assertSee('No notice matches what is chosen under Showing, Kind and the dates.')
        ->assertDontSee('Write the first notice.');
});

it('opens a new notice at its own address with the form filled in, as the button does', function () {
    // ?notice=0 - a reload, or a link somebody shared. "Show from" was blank.
    Livewire::actingAs($this->principal)
        ->withQueryParams(['notice' => 0])
        ->test(NoticeBoard::class)
        ->assertSet('editingId', 0)
        ->assertSet('form.publish_on', now()->toDateString())
        ->assertSet('form.audience', 'ALL');
});

it('shows the board ten notices a page, with Rows a page as on every list', function () {
    foreach (range(1, 11) as $n) {
        post(['title' => 'Notice number '.str_pad((string) $n, 2, '0', STR_PAD_LEFT)]);
    }

    $page = Livewire::actingAs($this->principal)->test(NoticeBoard::class)
        ->assertSee('11 notices')
        ->assertSee('Rows a page');

    expect($page->viewData('notices')->count())->toBe(10);

    $page->call('nextPage');
    expect($page->viewData('notices')->count())->toBe(1);

    // A filter goes back to the first page.
    $page->set('status', 'PUBLISHED');
    expect($page->viewData('notices')->currentPage())->toBe(1);

    $page->set('perPage', 25);
    expect($page->viewData('notices')->count())->toBe(11);

    // A size the dropdown does not offer is the default.
    $page->set('perPage', 7)->assertSet('perPage', 10);
});

// ------------------------------------------------- whose notices, and when

it('shows a sender only their own notices, and an admin every notice', function () {
    $mine = $this->notices->save(['title' => 'Teacher’s own notice', 'audience' => 'ALL', 'publish_on' => '2026-09-09'], null, $this->teacher->id);
    $theirs = post(['title' => 'Principal’s notice']);

    expect($this->notices->sentList($this->teacher)->pluck('id')->all())->toBe([$mine->id])
        ->and($this->notices->sentList($this->principal)->pluck('id')->sort()->values()->all())->toBe([$mine->id, $theirs->id])
        ->and($this->notices->summary($this->teacher)['drafts'])->toBe(1)
        ->and($this->notices->summary($this->teacher)['live'])->toBe(0);

    // A notice they put up counts as theirs too.
    $this->notices->publish($mine, $this->teacher->id);
    expect($this->notices->summary($this->teacher)['live'])->toBe(1);
});

it('shows the admin who sent each notice, to the minute', function () {
    post(['title' => 'Sports day']);

    Livewire::actingAs($this->principal)->test(NoticeBoard::class)
        ->assertSee('Sent by')
        ->assertSee('09/09/2026 10:00 AM')
        ->assertDontSee('only the notices you sent');
});

it('filters the board by the day a notice was sent', function () {
    post(['title' => 'Sent on the ninth']);
    $this->travelTo(Carbon::parse('2026-09-12 11:00'));
    post(['title' => 'Sent on the twelfth', 'publish_on' => '2026-09-12']);

    $page = Livewire::actingAs($this->principal)->test(NoticeBoard::class)
        ->assertSee('Sent on the ninth')
        ->set('from', '2026-09-10')
        ->assertDontSee('Sent on the ninth')
        ->assertSee('Sent on the twelfth')
        ->set('from', null)
        ->set('to', '2026-09-09')
        ->assertSee('Sent on the ninth')
        ->assertDontSee('Sent on the twelfth')
        ->set('to', 'not a date')
        ->assertSet('to', null)
        ->assertSee('Sent on the twelfth');

    $page->set('from', '2026-09-12')->call('clearDates')
        ->assertSet('from', null)
        ->assertSee('Sent on the ninth');
});

it('opens who a notice was sent to from the count on its card', function () {
    $notice = post(['title' => 'Staff meeting', 'audience' => 'TEACHING']);

    Livewire::actingAs($this->principal)->test(NoticeBoard::class)
        ->assertSeeHtml('wire:click="showSentTo('.$notice->id.')"')
        ->call('showSentTo', $notice->id)
        ->assertSet('sentToId', $notice->id)
        ->assertSee('Designation');
});

it('lists the newest notice sent first', function () {
    post(['title' => 'Oldest notice', 'is_pinned' => true]);
    $this->travelTo(Carbon::parse('2026-09-10 09:00'));
    post(['title' => 'Middle notice', 'publish_on' => '2026-09-10']);
    $this->travelTo(Carbon::parse('2026-09-11 09:00'));
    $this->notices->save(['title' => 'Newest draft', 'audience' => 'ALL'], null, $this->principal->id);

    expect($this->notices->boardQuery(viewer: $this->principal)->pluck('title')->all())
        ->toBe(['Newest draft', 'Middle notice', 'Oldest notice']);
});

it('lists and counts only the notices of the session picked in the top bar', function () {
    $this->actingAs($this->principal);
    post();
    $this->notices->save(['title' => 'Still being written', 'audience' => 'ALL', 'publish_on' => '2026-09-09']);

    expect($this->notices->boardQuery('ALL', null, $this->principal)->count())->toBe(2)
        ->and($this->notices->summary($this->principal))->toMatchArray(['live' => 1, 'drafts' => 1]);

    $old = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $this->principal->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    expect($this->notices->boardQuery('ALL', null, $this->principal)->count())->toBe(0)
        ->and($this->notices->summary($this->principal))->toBe(['live' => 0, 'drafts' => 0, 'upcoming' => 0, 'expiring' => 0]);
});
