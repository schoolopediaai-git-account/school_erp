<?php

use App\Livewire\Chatbot\ChatDrawer;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Phrases;
use App\Services\PermissionService;
use App\Support\Access\RoleAbilities;
use App\Support\Chatbot\ChatReply;
use App\Support\Context\SchoolContext;
use Livewire\Livewire;

/*
| ChatbotService is final, so the stand-in is a plain Mockery double bound
| under its name; the widget calls it by shape.
|
| The chat widget only draws ChatReply - the engine (ChatbotService) is faked
| here, so these say what the screen does with each kind of answer: escaped
| text, a guide a step at a time, "Did you mean", feedback once, English only
| (owner, 2026-10-22), and nothing at all for somebody who may not use it.
*/

beforeEach(function () {
    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();

    $this->teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    $this->bot = Mockery::mock();
    $this->bot->shouldReceive('canUse')->andReturn(true)->byDefault();
    $this->bot->shouldReceive('quickQuestions')->andReturn([
        ['label' => 'How do I mark attendance?', 'text' => 'how to mark attendance'],
    ])->byDefault();
    app()->instance(ChatbotService::class, $this->bot);
});

it('draws nothing for somebody who may not use the assistant', function () {
    $this->bot->shouldReceive('canUse')->andReturn(false);

    Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->assertSet('enabled', false)
        ->assertDontSee('Open the school assistant')
        ->call('openChat')
        ->assertSet('open', false);
});

it('costs a page its Help button, never the page, when the assistant cannot start', function () {
    $this->bot->shouldReceive('canUse')->andThrow(new RuntimeException('engine down'));

    $this->actingAs($this->teacher)->get('/dashboard')
        ->assertOk()
        ->assertDontSee('Open the school assistant');
});

it('puts the Help button on every page for somebody who may use it', function () {
    $this->actingAs($this->teacher)->get('/dashboard')
        ->assertOk()
        ->assertSee('Open the school assistant');
});

it('opens with the page’s quick questions, and asks one when it is tapped', function () {
    $this->bot->shouldReceive('ask')
        ->once()
        ->withArgs(fn ($user, $text, $route) => $user->is($this->teacher) && $text === 'how to mark attendance')
        ->andReturn(new ChatReply(ChatReply::ANSWERED, 'en', 'Open Student attendance.', logId: 7));

    Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->call('openChat')
        ->assertSee('School assistant')
        ->assertSee('How do I mark attendance?')
        ->call('ask', 'how to mark attendance')
        ->assertSee('Open Student attendance.')
        ->assertDispatched('chatbot-replied')
        ->assertCount('messages', 2);
});

it('sends what was typed, and shows the reply as text - never as HTML', function () {
    $this->bot->shouldReceive('ask')->once()
        ->andReturn(new ChatReply(ChatReply::ANSWERED, 'en', "Line one\n<script>alert(1)</script>", logId: 3));

    Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->call('openChat')
        ->set('draft', '  <b>bold</b> question  ')
        ->call('send')
        ->assertSet('draft', '')
        ->assertSee('<b>bold</b> question')
        ->assertDontSeeHtml('<script>alert(1)</script>')
        // Line breaks kept by CSS (pre-line), the tag shown as text.
        ->assertSeeHtml('Line one
&lt;script&gt;alert(1)&lt;/script&gt;')
        ->assertSeeHtml('whitespace-pre-line');
});

it('ignores an empty question', function () {
    $this->bot->shouldNotReceive('ask');

    Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->call('openChat')
        ->set('draft', '   ')
        ->call('send')
        ->assertCount('messages', 0);
});

it('shows a guide with an Open screen link only on the steps the person may open', function () {
    $this->bot->shouldReceive('ask')->once()->andReturn(new ChatReply(
        ChatReply::ANSWERED, 'en', 'Adding a student: 2 steps.',
        steps: [
            ['text' => 'Go to Students.', 'url' => '/students'],
            ['text' => 'The principal approves it.', 'url' => null],
        ],
        logId: 9,
    ));

    $component = Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->call('openChat')
        ->call('ask', 'add a student')
        ->assertSee('Go to Students.')
        ->assertSee('The principal approves it.')
        ->assertSee('Next step')
        ->assertSee('Show all steps');

    // One link: the step with a url. The other is plain text.
    expect(substr_count($component->html(), 'Open screen'))->toBe(1);
});

it('never draws a link to somewhere that is not this application', function () {
    $this->bot->shouldReceive('ask')->once()->andReturn(new ChatReply(
        ChatReply::ANSWERED, 'en', 'Here.',
        links: [['label' => 'Evil', 'url' => 'javascript:alert(1)'], ['label' => 'Attendance report', 'url' => '/reports/attendance/students']],
    ));

    Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->call('openChat')
        ->call('ask', 'report')
        ->assertDontSee('Evil')
        ->assertSee('Attendance report')
        ->assertDontSeeHtml('javascript:alert(1)');
});

it('answers a “Did you mean” choice through the engine, once', function () {
    $this->bot->shouldReceive('ask')->once()->andReturn(new ChatReply(
        ChatReply::SUGGESTED, 'en', 'Not sure what you meant.',
        suggestions: [['key' => 'attendance.mark', 'label' => 'Marking attendance'], ['key' => 'reports.attendance', 'label' => 'Attendance report']],
        logId: 11,
    ));
    $this->bot->shouldReceive('pick')->once()
        ->withArgs(fn ($user, $logId, $key) => $logId === 11 && $key === 'attendance.mark')
        ->andReturn(new ChatReply(ChatReply::ANSWERED, 'en', 'Open Student attendance and tick.', logId: 12));

    $component = Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->call('openChat')
        ->call('ask', 'atendence')
        ->assertSee('Did you mean…?')
        ->assertSee('Marking attendance');

    $suggested = $component->get('messages')[1]['id'];

    $component->call('pick', $suggested, 'attendance.mark')
        ->assertSee('Open Student attendance and tick.')
        // A second tap on the same set of choices does nothing.
        ->call('pick', $suggested, 'reports.attendance')
        ->assertCount('messages', 4);
});

it('records a thumbs up or down once per answer', function () {
    $this->bot->shouldReceive('ask')->once()->andReturn(new ChatReply(ChatReply::ANSWERED, 'en', 'Answer.', logId: 21));
    $this->bot->shouldReceive('feedback')->once()->withArgs(fn ($user, $logId, $helpful) => $logId === 21 && $helpful === false);

    $component = Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->call('openChat')
        ->call('ask', 'something')
        ->assertSee('Was this helpful?');

    $answer = $component->get('messages')[1]['id'];

    $component->call('feedback', $answer, false)
        ->assertSee('the admin will look at this answer')
        ->assertDontSee('Was this helpful?')
        ->call('feedback', $answer, true);
});

it('shows a refusal in the warning style, and an unanswered question as sent to the admin', function () {
    $this->bot->shouldReceive('ask')->twice()->andReturn(
        new ChatReply(ChatReply::DENIED, 'en', 'This is not part of your role. Please ask the admin.', logId: 31),
        new ChatReply(ChatReply::UNANSWERED, 'en', 'I do not know that yet.', logId: 32),
    );

    Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->call('openChat')
        ->call('ask', 'staff salary')
        ->assertSee('Not in your role')
        ->assertSeeHtml('bg-warning-fill')
        ->assertDontSee('Was this helpful?')
        ->call('ask', 'xyz')
        ->assertSee('I have sent this question to the admin');
});

it('has no language switch, and passes the question to the engine as typed', function () {
    $this->bot->shouldReceive('ask')->once()
        ->withArgs(fn (...$args) => count($args) === 3 && $args[1] === 'how do I mark attendance')
        ->andReturn(new ChatReply(ChatReply::ANSWERED, 'en', 'Open Students → Attendance.', logId: 44));

    Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->call('openChat')
        ->assertDontSeeHtml('aria-label="Reply language"')
        ->call('ask', 'how do I mark attendance')
        ->assertSee('Open Students → Attendance.')
        ->assertSee('Was this helpful?');

    expect(session()->has('chatbot.language'))->toBeFalse();
});

it('keeps the window in English for a session left on the old Hindi or Hinglish setting', function () {
    foreach (['hi', 'hg'] as $old) {
        session(['chatbot.language' => $old]);

        $html = Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
            ->call('openChat')
            ->assertSee('School assistant')
            ->assertDontSee('Apna sawaal likhein…')
            ->html();

        expect($html)->not->toMatch('/\p{Devanagari}/u', $old);
    }
});

it('asks for a Devanagari or Hinglish question again in English, through the real engine', function (string $question) {
    // The real engine, not the stand-in: the reply is its own.
    app()->forgetInstance(ChatbotService::class);

    $html = Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->call('openChat')
        ->call('ask', $question)
        ->assertSee(Phrases::get('english_only'))
        ->assertDontSee('Was this helpful?')
        ->html();

    // The question itself is echoed back in the window as typed; nothing
    // else in the window is in Devanagari.
    expect(preg_replace('/'.preg_quote(e($question), '/').'/u', '', $html))->not->toMatch('/\p{Devanagari}/u');
})->with([
    'Devanagari' => ['आज कौन अनुपस्थित है'],
    'Hinglish' => ['aaj kaun absent hai'],
]);

it('shows no Devanagari anywhere in the window', function () {
    $html = Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->call('openChat')
        ->html();

    expect($html)->not->toMatch('/\p{Devanagari}/u');

    $page = $this->actingAs($this->teacher)->get('/dashboard')->assertOk()->getContent();
    preg_match_all('/<button[^>]*data-chatbot-open[^>]*>.*?<\/button>/su', (string) $page, $buttons);

    expect($buttons[0])->not->toBeEmpty()
        ->and(implode('', $buttons[0]))->not->toMatch('/\p{Devanagari}/u');
});

it('keeps the conversation across pages, and Clear forgets it', function () {
    $this->bot->shouldReceive('ask')->once()->andReturn(new ChatReply(ChatReply::ANSWERED, 'en', 'Kept answer.', logId: 51));
    $this->bot->shouldReceive('forgetConversation')->once();

    Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->call('openChat')
        ->call('ask', 'first question');

    Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->assertCount('messages', 2)
        ->call('openChat')
        ->assertSee('Kept answer.')
        ->assertSee('Clear chat')
        ->call('clear')
        ->assertCount('messages', 0);

    expect(session('chatbot.messages'))->toBeNull()
        ->and(session('chatbot.tables'))->toBeNull();
});

it('tells the person in the chat when the engine fails, rather than breaking the page', function () {
    $this->bot->shouldReceive('ask')->once()->andThrow(new RuntimeException('boom'));

    Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->call('openChat')
        ->call('ask', 'anything')
        ->assertSee('could not answer just now')
        ->assertDontSee('I have sent this question to the admin');
});

it('keeps only the last thirty messages', function () {
    $this->bot->shouldReceive('ask')->times(20)->andReturn(new ChatReply(ChatReply::ANSWERED, 'en', 'ok'));

    $component = Livewire::actingAs($this->teacher)->test(ChatDrawer::class)->call('openChat');

    foreach (range(1, 20) as $i) {
        $component->call('ask', "question {$i}");
    }

    $component->assertCount('messages', 30);
    expect($component->get('messages')[29]['text'])->toBe('ok')
        ->and($component->get('messages')[28]['text'])->toBe('question 20');
});

it('works end to end with the real engine', function () {
    app()->forgetInstance(ChatbotService::class);

    $this->actingAs($this->teacher)->get('/attendance')->assertOk()->assertSee('Open the school assistant');

    $component = Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->call('openChat')
        ->call('ask', 'how do I mark attendance');

    $reply = $component->get('messages')[1];

    expect($reply['from'])->toBe('bot')
        ->and($reply['outcome'])->toBeIn(['answered', 'suggested', 'clarify', 'denied', 'unanswered'])
        ->and($reply['text'])->not->toBe('');
});

it('stays away from a role the school has taken the assistant from', function () {
    $role = Role::where('code', 'teacher')->firstOrFail();
    $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    app(PermissionService::class)->set($role, 'chatbot.use', false, $admin);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($this->teacher->fresh())->test(ChatDrawer::class)
        ->assertSet('enabled', false)
        ->assertDontSee('Open the school assistant');
});

it('opens as a chat window from the button, not as a side drawer, and the button closes it again', function () {
    Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->assertDontSeeHtml('id="chatbot-window"')
        ->call('toggle')
        ->assertSet('open', true)
        ->assertSeeHtml('id="chatbot-window"')
        ->assertSeeHtml('u-chat-window')
        ->assertSeeHtml('aria-expanded="true"')
        // Not x-drawer: no modal panel over the page.
        ->assertDontSeeHtml('aria-modal="true"')
        ->call('toggle')
        ->assertSet('open', false)
        ->assertDontSeeHtml('id="chatbot-window"')
        ->call('openChat')
        ->call('close')
        ->assertSet('open', false);
});

it('types out only the reply that has just arrived, and draws history at once', function () {
    $this->bot->shouldReceive('ask')->twice()->andReturn(
        new ChatReply(ChatReply::ANSWERED, 'en', 'First answer.', logId: 61),
        new ChatReply(ChatReply::ANSWERED, 'en', 'Second answer.', logId: 62),
    );

    $component = Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->call('openChat')
        ->call('ask', 'one')
        ->assertSeeHtml('chatTyping(true)')
        ->call('ask', 'two');

    $messages = $component->get('messages');
    expect($component->get('freshId'))->toBe($messages[3]['id']);

    $html = $component->html();
    // The first reply no longer animates; only the second does.
    expect(substr_count($html, 'chatTyping(true)'))->toBe(1)
        ->and(substr_count($html, 'chatTyping(false)'))->toBe(1);

    // Back from the session on the next page: nothing types.
    $again = Livewire::actingAs($this->teacher)->test(ChatDrawer::class)->call('openChat');
    expect(substr_count($again->html(), 'chatTyping(true)'))->toBe(0)
        ->and(substr_count($again->html(), 'chatTyping(false)'))->toBe(2);
});
