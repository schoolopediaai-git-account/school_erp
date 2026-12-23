<?php

use App\Livewire\Reports\ChatbotUsageReport;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\ChatbotAiCall;
use App\Models\ChatLog;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\Chatbot\ChatbotUsageReportService;
use App\Services\Chatbot\TrainingService;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use App\Support\Access\PageActions;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Navigation\Menu;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Reports -> Chatbot usage: who asks the chatbot how much. Two people of two
| roles, questions inside and outside the range (one on each side of an India
| midnight), AI calls, and another school's questions that must never count.
*/

beforeEach(function () {
    // 10:00 on 20 October: "this month so far" is 1 to 20 October.
    Carbon::setTestNow('2026-10-20 10:00:00');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $role = fn (string $code) => Role::where('code', $code)->firstOrFail();
    $this->teacherRole = $role('teacher');
    $this->principalRole = $role('principal');

    $this->asha = User::factory()->create(['name' => 'Asha Teacher', 'role_id' => $this->teacherRole->id]);
    $this->prakash = User::factory()->create(['name' => 'Prakash Principal', 'role_id' => $this->principalRole->id]);
    $this->admin = User::factory()->create(['name' => 'Anil Admin', 'role_id' => $role('admin')->id]);

    $log = function (User $user, string $outcome, string $at, ?bool $helpful = null, ?int $school = null, string $text = '') {
        ChatLog::create([
            'school_id' => $school ?? $this->school->id,
            'user_id' => $user->id,
            'text' => $text !== '' ? $text : $user->name.' asks '.$outcome.' at '.$at,
            'normalized' => 'q',
            'language' => 'en',
            'outcome' => $outcome,
            'helpful' => $helpful,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    };

    // Asha, in range: 3 answered (one up), the first-minute-of-October one,
    // a did-you-mean, an ask-back, an unanswered (down), a refusal.
    $log($this->asha, 'answered', '2026-10-02 10:30:00', true);
    $log($this->asha, 'answered', '2026-10-02 11:30:00');
    $log($this->asha, 'answered', '2026-10-05 12:30:00');
    // 00:00 on 1 Oct, the first minute of October: inside.
    $log($this->asha, 'answered', '2026-10-01 00:00:00');
    $log($this->asha, 'suggested', '2026-10-06 13:30:00');
    $log($this->asha, 'clarify', '2026-10-06 14:30:00');
    $log($this->asha, 'unanswered', '2026-10-07 15:30:00', false);
    $log($this->asha, 'denied', '2026-10-08 09:30:00');
    // 23:30 on 30 Sep, the last half hour of September: outside.
    $log($this->asha, 'answered', '2026-09-30 23:30:00', true);
    // Another school's questions, from the same login: never counted.
    $log($this->asha, 'answered', '2026-10-03 10:30:00', true, $this->other->id, 'OTHER SCHOOL QUESTION');
    $log($this->asha, 'denied', '2026-10-03 10:30:00', null, $this->other->id, 'OTHER SCHOOL QUESTION');

    // Prakash: 2 answered in range; one at 00:30 IST on 21 Oct, after "today".
    $log($this->prakash, 'answered', '2026-10-10 10:30:00');
    $log($this->prakash, 'answered', '2026-10-12 10:30:00');
    $log($this->prakash, 'answered', '2026-10-21 00:30:00');

    $call = fn (User $user, int $in, int $out, string $at, ?int $school = null) => ChatbotAiCall::create([
        'school_id' => $school ?? $this->school->id,
        'user_id' => $user->id,
        'shape' => 'q', 'model' => 'test', 'ok' => true,
        'input_tokens' => $in, 'output_tokens' => $out,
        'created_at' => $at,
    ]);
    $call($this->asha, 100, 20, '2026-10-06 13:30:00');
    $call($this->asha, 50, 10, '2026-10-07 15:30:00');
    $call($this->asha, 999, 999, '2026-09-15 15:30:00');
    $call($this->asha, 777, 777, '2026-10-07 15:30:00', $this->other->id);

    $this->actingAs($this->admin);
});

afterEach(function () {
    Carbon::setTestNow();
});

function usageUser(string $role): User
{
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
}

// ------------------------------------------------------------------ access

it('keeps a teacher out of the page and the component, and lets in admin, principal and super admin', function () {
    $this->actingAs(usageUser('teacher'))->get('/reports/chatbot-usage')->assertForbidden();
    Livewire::test(ChatbotUsageReport::class)->assertForbidden();

    foreach (['admin', 'principal', 'super_admin'] as $role) {
        $this->actingAs(usageUser($role))->get('/reports/chatbot-usage')->assertOk()->assertSee('Chatbot usage');
    }
});

it('is a Reports menu entry guarded by reports.chatbot, given by default to admin and principal only', function () {
    $entry = collect(Menu::sections()[__('Reports')])->firstWhere('route', 'reports.chatbot.usage');

    expect($entry)->not->toBeNull()
        ->and($entry['ability'])->toBe('reports.chatbot')
        ->and($entry['ready'])->toBeTrue()
        ->and(route('reports.chatbot.usage', absolute: false))->toBe('/reports/chatbot-usage')
        ->and(Abilities::all())->toContain('reports.chatbot');

    expect(Abilities::allows(usageUser('admin'), 'reports.chatbot'))->toBeTrue()
        ->and(Abilities::allows(usageUser('principal'), 'reports.chatbot'))->toBeTrue()
        ->and(Abilities::allows(usageUser('vice_principal'), 'reports.chatbot'))->toBeFalse()
        ->and(Abilities::allows(usageUser('teacher'), 'reports.chatbot'))->toBeFalse();
});

// -------------------------------------------------------------- the figures

it('counts each person’s questions by outcome, votes and AI calls for India days in the range', function () {
    $rows = collect(Livewire::test(ChatbotUsageReport::class)->viewData('rows'))->keyBy('user_id');

    expect($rows)->toHaveCount(2);

    expect($rows[$this->asha->id])->toMatchArray([
        'name' => 'Asha Teacher', 'role' => $this->teacherRole->name,
        'questions' => 8, 'answered' => 4, 'suggested' => 2, 'unanswered' => 1, 'denied' => 1,
        'helpful_up' => 1, 'helpful_down' => 1,
        'ai_calls' => 2, 'tokens_in' => 150, 'tokens_out' => 30,
    ]);
    expect($rows[$this->asha->id]['last_used']->format('d/m/Y H:i'))->toBe('08/10/2026 09:30');

    expect($rows[$this->prakash->id])->toMatchArray([
        'questions' => 2, 'answered' => 2, 'suggested' => 0, 'unanswered' => 0, 'denied' => 0,
        'ai_calls' => 0, 'tokens_in' => 0,
    ]);
});

it('sums the whole range in the tiles', function () {
    expect(Livewire::test(ChatbotUsageReport::class)->viewData('summary'))->toBe([
        'questions' => 10, 'people' => 2, 'answered' => 6, 'answered_percent' => 60,
        'suggested' => 2, 'unanswered' => 1, 'denied' => 1, 'helpful_up' => 1, 'helpful_down' => 1,
        'ai_calls' => 2, 'tokens_in' => 150, 'tokens_out' => 30,
    ]);
});

it('opens on the first of this month up to today, India time, and reads a range from the address', function () {
    Livewire::test(ChatbotUsageReport::class)->assertSet('from', '2026-10-01')->assertSet('to', '2026-10-20');

    // Only 30 Sep IST: the 23:30 question, not the one at India midnight.
    $rows = collect(Livewire::withQueryParams(['from' => '2026-09-30', 'to' => '2026-09-30'])
        ->test(ChatbotUsageReport::class)->viewData('rows'));

    expect($rows)->toHaveCount(1)
        ->and($rows->first()['questions'])->toBe(1);
});

// ------------------------------------------------------------------ filters

it('narrows by role and by part of a name', function () {
    $byRole = Livewire::test(ChatbotUsageReport::class)->set('role', $this->principalRole->id)->viewData('rows');
    expect(collect($byRole)->pluck('name')->all())->toBe(['Prakash Principal']);

    $component = Livewire::test(ChatbotUsageReport::class)->set('search', 'asha');
    expect(collect($component->viewData('rows'))->pluck('name')->all())->toBe(['Asha Teacher'])
        ->and($component->viewData('summary')['questions'])->toBe(8);

    // A wildcard typed in the box is a character, not "anything".
    expect(Livewire::test(ChatbotUsageReport::class)->set('search', '%')->viewData('rows'))->toBe([]);
});

it('offers the roles from the roles table, All roles first', function () {
    Livewire::test(ChatbotUsageReport::class)
        ->assertViewHas('roles', fn (array $roles) => ($roles[$this->teacherRole->id] ?? null) === $this->teacherRole->name)
        ->assertSee('All roles');
});

it('sorts by questions, most first, and by any heading', function () {
    $names = fn ($c) => collect($c->viewData('rows'))->pluck('name')->all();

    $component = Livewire::test(ChatbotUsageReport::class);
    expect($names($component))->toBe(['Asha Teacher', 'Prakash Principal']);

    $component->call('sortOn', 'questions');
    expect($names($component))->toBe(['Prakash Principal', 'Asha Teacher']);

    $component->call('sortOn', 'name');
    expect($names($component))->toBe(['Asha Teacher', 'Prakash Principal'])
        ->and($component->get('dir'))->toBe('asc');

    $component->call('sortOn', 'ai_calls');
    expect($names($component))->toBe(['Asha Teacher', 'Prakash Principal']);

    // An unknown column is ignored, not passed to SQL.
    $component->call('sortOn', 'users.password');
    expect($component->get('sort'))->toBe('ai_calls');
});

// ------------------------------------------------------------------- drawer

it('opens a person with their own last questions only, newest first', function () {
    $component = Livewire::test(ChatbotUsageReport::class)->call('open', $this->asha->id);
    $person = $component->viewData('person');

    expect($person['row']['questions'])->toBe(8)
        ->and($person['recent'])->toHaveCount(8)
        ->and(collect($person['recent'])->every(fn ($q) => str_starts_with($q['text'], 'Asha Teacher')))->toBeTrue()
        ->and($person['recent'][0]['outcome'])->toBe('denied')
        ->and($person['recent'][0]['at']->format('d/m/Y H:i'))->toBe('08/10/2026 09:30')
        // 1, 2, 5, 6, 7, 8 October.
        ->and(collect($person['days'])->pluck('count')->all())->toBe([1, 2, 1, 2, 1, 1]);

    $component->assertSee('Asha Teacher asks denied')
        ->assertDontSee('OTHER SCHOOL QUESTION')
        ->assertDontSee('Prakash Principal asks');

    $component->call('closePerson')->assertSet('personId', null);
});

it('opens nobody for a person who asked nothing in the range', function () {
    expect(Livewire::test(ChatbotUsageReport::class)->call('open', $this->admin->id)->viewData('person'))->toBeNull();
});

it('keeps the drawer to the last twenty', function () {
    foreach (range(1, 25) as $i) {
        ChatLog::create([
            'school_id' => $this->school->id, 'user_id' => $this->prakash->id,
            'text' => 'extra '.$i, 'normalized' => 'q', 'language' => 'en', 'outcome' => 'answered',
            'created_at' => '2026-10-15 05:'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).':00',
        ]);
    }

    $recent = Livewire::test(ChatbotUsageReport::class)->call('open', $this->prakash->id)->viewData('person')['recent'];

    expect($recent)->toHaveCount(20)->and($recent[0]['text'])->toBe('extra 25');
});

// ------------------------------------------------------------------- export

it('exports every person for the filters, named after the range', function () {
    Livewire::test(ChatbotUsageReport::class)
        ->call('export')
        ->assertFileDownloaded('chatbot-usage-2026-10-01-to-2026-10-20.xlsx');

    $rows = iterator_to_array(app(ChatbotUsageReportService::class)->rows([
        'from' => '2026-10-01', 'to' => '2026-10-20', 'sort' => 'questions', 'dir' => 'desc',
    ]), false);

    expect($rows)->toBe([
        ['Asha Teacher', $this->teacherRole->name, 8, 4, 2, 1, 1, 1, 1, 2, 150, 30, '08/10/2026 09:30'],
        ['Prakash Principal', $this->principalRole->name, 2, 2, 0, 0, 0, 0, 0, 0, 0, 0, '12/10/2026 10:30'],
    ])->and(app(ChatbotUsageReportService::class)->headings())->toHaveCount(13);
});

// ------------------------------------------------------------------ scoping

it('never counts another school’s questions or AI calls', function () {
    $service = app(ChatbotUsageReportService::class);
    $filters = ['from' => '2026-10-01', 'to' => '2026-10-20'];

    expect($service->summary($filters)['questions'])->toBe(10)
        ->and($service->summary($filters)['tokens_in'])->toBe(150);

    // Seen from the other school, only its two questions and one call.
    $context = app(SchoolContext::class);
    $reflection = new ReflectionProperty($context, 'school');
    $reflection->setValue($context, $this->other);

    expect($service->summary($filters))->toMatchArray(['questions' => 2, 'people' => 1, 'ai_calls' => 1, 'tokens_in' => 777]);
});

// ------------------------------------------------------- counts as lists

it('lists only that person’s unanswered questions in range when their count is clicked', function () {
    $listing = Livewire::test(ChatbotUsageReport::class)
        ->call('show', 'unanswered', $this->asha->id)
        ->assertSet('list', 'unanswered')
        ->assertSet('personId', null)
        ->assertSee('Not answered — Asha Teacher')
        ->viewData('listing');

    expect($listing['page']->total())->toBe(1)
        ->and($listing['lines'][0]['outcome'])->toBe('unanswered')
        ->and($listing['lines'][0]['person'])->toBe('Asha Teacher')
        ->and($listing['lines'][0]['helpful'])->toBeFalse();
});

it('lists every person’s questions from the totals, newest first, within the filters', function () {
    $component = Livewire::test(ChatbotUsageReport::class)->call('show', 'answered');
    $listing = $component->viewData('listing');

    expect($listing['page']->total())->toBe(6)
        ->and(collect($listing['lines'])->pluck('person')->unique()->sort()->values()->all())->toBe(['Asha Teacher', 'Prakash Principal'])
        ->and($listing['lines'][0]['person'])->toBe('Prakash Principal');
    $component->assertSee('Answered — all users')->assertDontSee('OTHER SCHOOL QUESTION');

    // "Questions" is every outcome; the page's role filter still applies.
    expect(Livewire::test(ChatbotUsageReport::class)->call('show', 'questions')->viewData('listing')['page']->total())->toBe(10)
        ->and(Livewire::test(ChatbotUsageReport::class)->set('role', $this->principalRole->id)->call('show', 'questions')->viewData('listing')['page']->total())->toBe(2);

    // Did you mean takes the ask-backs too, as the column counts them.
    expect(Livewire::test(ChatbotUsageReport::class)->call('show', 'suggested')->viewData('listing')['page']->total())->toBe(2);
});

it('lists the thumbs-down questions', function () {
    $listing = Livewire::test(ChatbotUsageReport::class)->call('show', 'unhelpful')->viewData('listing');

    expect($listing['page']->total())->toBe(1)
        ->and($listing['lines'][0]['text'])->toContain('unanswered');

    expect(Livewire::test(ChatbotUsageReport::class)->call('show', 'helpful')->viewData('listing')['page']->total())->toBe(1);
});

it('lists the AI calls, a person’s or everybody’s, without another school’s', function () {
    $listing = Livewire::test(ChatbotUsageReport::class)->call('show', 'ai_calls', $this->asha->id)->viewData('listing');

    expect($listing['page']->total())->toBe(2)
        ->and($listing['lines'][0])->toMatchArray(['person' => 'Asha Teacher', 'tokens_in' => 50, 'tokens_out' => 10, 'ok' => true])
        ->and(collect($listing['lines'])->pluck('tokens_in')->all())->not->toContain(777);

    expect(Livewire::test(ChatbotUsageReport::class)->call('show', 'ai_calls', $this->prakash->id)->viewData('listing')['page']->total())->toBe(0);
});

it('pages a long list 25 at a time inside the drawer', function () {
    foreach (range(1, 30) as $i) {
        ChatLog::create([
            'school_id' => $this->school->id, 'user_id' => $this->prakash->id,
            'text' => 'more '.$i, 'normalized' => 'q', 'language' => 'en', 'outcome' => 'denied',
            'created_at' => '2026-10-15 06:'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).':00',
        ]);
    }

    $listing = Livewire::test(ChatbotUsageReport::class)->call('show', 'denied')->viewData('listing');

    expect($listing['lines'])->toHaveCount(25)->and($listing['page']->total())->toBe(31);
});

it('goes from a person to a count and back to the person', function () {
    $component = Livewire::test(ChatbotUsageReport::class)
        ->call('open', $this->asha->id)
        ->call('show', 'denied', $this->asha->id, true)
        ->assertSet('personId', $this->asha->id)
        ->assertSee('Back to Asha Teacher');

    expect($component->viewData('person'))->toBeNull()
        ->and($component->viewData('listing')['page']->total())->toBe(1);

    $component->call('backToPerson')->assertSet('list', null);
    expect($component->viewData('person')['row']['name'])->toBe('Asha Teacher');

    $component->call('closePerson')->assertSet('personId', null)->assertSet('list', null);
});

it('ignores a list kind it does not know', function () {
    Livewire::test(ChatbotUsageReport::class)->call('show', 'passwords')->assertSet('list', null);
    Livewire::withQueryParams(['list' => 'passwords'])->test(ChatbotUsageReport::class)->assertSet('list', null);
});

it('shows each count as a button that names what it opens', function () {
    Livewire::test(ChatbotUsageReport::class)
        ->assertSeeHtml('aria-label="Show the 1 unanswered questions of Asha Teacher"')
        ->assertSeeHtml('aria-label="Show the 2 &quot;Did you mean&quot; questions"')
        ->assertSeeHtml("wire:click.stop=\"show(&#039;unanswered&#039;, {$this->asha->id})\"");
});

// ------------------------------------------------------------------ remove

it('soft-deletes one question: kept in the table, gone from the counts and the Bot training queue', function () {
    $unanswered = ChatLog::where('user_id', $this->asha->id)->where('outcome', 'unanswered')->firstOrFail();
    $unanswered->forceFill(['normalized' => 'kitne bachche absent'])->saveQuietly();

    expect(app(TrainingService::class)->unanswered()->pluck('normalized'))->toContain('kitne bachche absent');

    $component = Livewire::test(ChatbotUsageReport::class)
        ->call('show', 'unanswered', $this->asha->id)
        ->assertSeeHtml('aria-label="Remove this question"')
        ->call('confirmRemove', $unanswered->id)
        ->assertSee('Remove this question?')
        ->call('remove')
        ->assertDispatched('toast')
        ->assertSet('list', 'unanswered')
        ->assertSet('confirmingRemove', null)
        ->assertSee('Nothing in this range for these filters.');

    expect(ChatLog::withTrashed()->find($unanswered->id)->deleted_at)->not->toBeNull()
        ->and($component->viewData('summary')['questions'])->toBe(9)
        ->and($component->viewData('summary')['unanswered'])->toBe(0)
        ->and(app(TrainingService::class)->unanswered()->pluck('normalized'))->not->toContain('kitne bachche absent');

    $log = ActivityLog::where('action', 'chatbot.question_removed')->sole();
    expect($log->summary)->not->toContain('asks unanswered');
});

it('removes exactly the filtered list and nothing else', function () {
    // Prakash's answered questions only, in range: two of them.
    $component = Livewire::test(ChatbotUsageReport::class)
        ->call('show', 'answered', $this->prakash->id)
        ->call('confirmRemoveAll')
        ->assertSee('Remove 2 answered questions of Prakash Principal from 01/10 to 20/10? They leave this report and the Bot training queue.')
        ->call('removeAll')
        ->assertDispatched('toast')
        ->assertSet('list', 'answered');

    expect($component->viewData('listing')['page']->total())->toBe(0);

    // His out-of-range question, Asha's answered ones and the other school's are untouched.
    expect(ChatLog::where('user_id', $this->prakash->id)->count())->toBe(1)
        ->and(ChatLog::where('user_id', $this->asha->id)->where('outcome', 'answered')->count())->toBe(5)
        ->and(ChatLog::withoutGlobalScopes()->where('school_id', $this->other->id)->whereNull('deleted_at')->count())->toBe(2) // scope-exempt: proving the other school is untouched
        ->and(ChatLog::onlyTrashed()->count())->toBe(2);

    $log = ActivityLog::where('action', 'chatbot.questions_removed')->sole();
    expect($log->summary)->toContain('Removed 2 chatbot questions')->toContain('Prakash Principal');
});

it('removes all users’ questions of one kind within the role filter only', function () {
    Livewire::test(ChatbotUsageReport::class)
        ->set('role', $this->teacherRole->id)
        ->call('show', 'questions')
        ->call('confirmRemoveAll')
        ->call('removeAll');

    expect(ChatLog::where('user_id', $this->asha->id)->count())->toBe(1) // her 30 Sep 23:30 IST question
        ->and(ChatLog::where('user_id', $this->prakash->id)->count())->toBe(3);
});

it('refuses to remove without the page’s Delete, even with the report', function () {
    $vice = usageUser('vice_principal');
    app(PermissionService::class)->set($vice->role, 'reports.chatbot', true, $this->admin);
    app(RoleAbilities::class)->forget();
    $this->actingAs($vice);

    $log = ChatLog::where('user_id', $this->asha->id)->where('outcome', 'denied')->firstOrFail();

    Livewire::test(ChatbotUsageReport::class)
        ->call('show', 'denied')
        ->assertDontSeeHtml('aria-label="Remove this question"')
        ->call('confirmRemove', $log->id)
        ->call('remove')
        ->call('confirmRemoveAll')
        ->call('removeAll')
        ->assertDispatched('toast', variant: 'error');

    expect(ChatLog::onlyTrashed()->count())->toBe(0);
});

it('cannot remove another school’s question, nor from the AI calls list', function () {
    $foreign = ChatLog::withoutGlobalScopes()->where('school_id', $this->other->id)->firstOrFail(); // scope-exempt: picking the other school's row on purpose

    expect(fn () => Livewire::test(ChatbotUsageReport::class)
        ->call('show', 'questions')
        ->call('confirmRemove', $foreign->id)
        ->call('remove'))->toThrow(ModelNotFoundException::class);

    Livewire::test(ChatbotUsageReport::class)
        ->call('show', 'ai_calls')
        ->assertDontSee('Remove all')
        ->call('confirmRemoveAll')
        ->call('removeAll')
        ->assertStatus(404);

    expect(ChatLog::onlyTrashed()->count())->toBe(0);
});

it('offers Delete for the page on Settings → Permissions, given to admin and principal', function () {
    expect(PageActions::of('reports.chatbot'))->toBe(['delete'])
        ->and(Abilities::allows(usageUser('admin'), 'reports.chatbot:delete'))->toBeTrue()
        ->and(Abilities::allows(usageUser('principal'), 'reports.chatbot:delete'))->toBeTrue()
        ->and(Abilities::allows(usageUser('teacher'), 'reports.chatbot:delete'))->toBeFalse();
});
