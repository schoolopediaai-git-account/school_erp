<?php

use App\Http\Resources\ChatReplyResource;
use App\Livewire\Chatbot\ChatDrawer;
use App\Livewire\Reports\ChatbotUsageReport;
use App\Livewire\Settings\BotTraining;
use App\Livewire\Settings\BotTrainingLanguages;
use App\Livewire\Settings\BotTrainingSavedQueries;
use App\Models\AcademicSession;
use App\Models\ChatbotAiCall;
use App\Models\ChatbotPhraseI18n;
use App\Models\ChatbotQueryFollowup;
use App\Models\ChatbotQueryPhrasing;
use App\Models\ChatbotQueryReject;
use App\Models\ChatbotSavedQuery;
use App\Models\ChatbotSetting;
use App\Models\ChatLog;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\Chatbot\Ai\PhraseMaker;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\ChatbotUsageReportService;
use App\Services\Chatbot\Query\QueryResult;
use App\Services\Chatbot\Query\QueryRunner;
use App\Services\Chatbot\Training\LanguageAdmin;
use App\Services\PermissionService;
use App\Support\Access\RoleAbilities;
use App\Support\Chatbot\ChatReply;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| The screens and the API of the chatbot's safe queries (chatbot-rag-plan.md
| §10, §11): Bot training's Saved queries and Languages tabs and the switch
| on AI learning, the chat window's table, the usage report's new figures,
| and the app's table reply. The engine (ChatbotService), the runner
| (QueryRunner) and Claude (PhraseMaker) are stood in for - these say what
| the screens do with what those give back.
*/

beforeEach(function () {
    Carbon::setTestNow('2026-11-28 10:00:00');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(RoleAbilities::class)->forget();

    $role = fn (string $code) => Role::where('code', $code)->firstOrFail();
    $this->teacherRole = $role('teacher');
    $this->superAdmin = User::factory()->create(['role_id' => $role('super_admin')->id]);
    $this->admin = User::factory()->create(['name' => 'Anil Admin', 'role_id' => $role('admin')->id]);
    $this->teacher = User::factory()->create(['name' => 'Asha Teacher', 'role_id' => $this->teacherRole->id]);

    // The layout's chat window asks the engine too; each test says what it answers.
    $this->bot = Mockery::mock();
    $this->bot->shouldReceive('canUse')->andReturn(true)->byDefault();
    $this->bot->shouldReceive('quickQuestions')->andReturn([])->byDefault();
    $this->bot->shouldReceive('autocomplete')->andReturn([])->byDefault();
    app()->instance(ChatbotService::class, $this->bot);

    $this->saved = function (array $values = []): ChatbotSavedQuery {
        return ChatbotSavedQuery::create(array_merge([
            'school_id' => $this->school->id,
            'role_key' => (string) $this->teacherRole->id,
            'pattern' => 'who absent in {class} {section} {date}',
            'english_question' => 'who was absent in 5 A yesterday',
            'sql' => 'SELECT a.name, a.roll_no, a.is_rte FROM ds_attendance a WHERE a.section_id = :section_id AND a.date = :date LIMIT 100',
            'sql_hash' => sha1(uniqid('', true)),
            'params' => ['section_id' => 'section_id', 'date' => 'date'],
            'datasets' => ['ds_attendance'],
            'summary_templates' => ['en' => '{count} students were absent in {class} {section} on {date}.'],
            'status' => ChatbotSavedQuery::APPROVED,
            'uses_count' => 7,
        ], $values));
    };

    $this->phrasing = fn (ChatbotSavedQuery $q, string $text, string $language = 'en', string $status = 'on') => ChatbotQueryPhrasing::create([
        'school_id' => $this->school->id,
        'saved_query_id' => $q->id,
        'phrasing' => $text,
        'normalized' => mb_strtolower($text),
        'language' => $language,
        'source' => 'claude',
        'status' => $status,
    ]);
});

// ------------------------------------------------------------ saved queries

it('lists saved queries with role, what they read, uses and status, and searches them', function () {
    $absent = ($this->saved)();
    ($this->saved)(['pattern' => 'girls in {class}', 'english_question' => 'how many girls in class 9', 'status' => ChatbotSavedQuery::PENDING, 'uses_count' => 0]);
    ($this->phrasing)($absent, 'absent list of {class} {section} {date}');

    Livewire::actingAs($this->admin)->test(BotTrainingSavedQueries::class)
        ->assertSee('who absent in {class} {section} {date}')
        ->assertSee('girls in {class}')
        ->assertSee('Teacher')
        ->assertSee('Attendance')
        ->assertSee('Waiting for 👍')
        ->assertSee('1 phrasing')
        ->set('search', 'absent list')
        ->assertSee('who absent in {class} {section} {date}')
        ->assertDontSee('girls in {class}')
        ->set('search', '')
        ->set('status', 'pending')
        ->assertSee('girls in {class}')
        ->assertDontSee('who absent in {class} {section} {date}');
});

it('shows an empty state that says what to do', function () {
    Livewire::actingAs($this->admin)->test(BotTrainingSavedQueries::class)
        ->assertSee('No saved queries yet')
        ->assertSee('Claude answers with safe queries');
});

it('turns a teacher away from the tab components', function () {
    Livewire::actingAs($this->teacher)->test(BotTrainingSavedQueries::class)->assertForbidden();
    Livewire::actingAs($this->teacher)->test(BotTrainingLanguages::class)->assertForbidden();
});

it('switches a saved query off and on', function () {
    $q = ($this->saved)();

    Livewire::actingAs($this->admin)->test(BotTrainingSavedQueries::class)
        ->call('switch', $q->id, false)
        ->assertDispatched('toast');
    expect($q->fresh()->status)->toBe(ChatbotSavedQuery::OFF);

    Livewire::actingAs($this->admin)->test(BotTrainingSavedQueries::class)->call('switch', $q->id, true);
    expect($q->fresh()->status)->toBe(ChatbotSavedQuery::APPROVED);
});

it('opens a saved query: the SQL read only, phrasings by language, and a clash in a red box', function () {
    $q = ($this->saved)();
    $other = ($this->saved)(['pattern' => 'present in {class} {section} {date}']);
    ($this->phrasing)($q, 'absent list of {class} {section} {date}');
    ($this->phrasing)($q, '{class} {section} mein {date} kaun absent tha', 'hi-Latn');
    ($this->phrasing)($q, 'who missed school {date} {class} {section}');
    ($this->phrasing)($other, 'who missed school {date} {class} {section}', 'en', 'off');
    ($this->phrasing)($q, 'a removed one', 'en', 'off');

    Livewire::actingAs($this->admin)->test(BotTrainingSavedQueries::class)
        ->call('open', $q->id)
        ->assertSet('openId', $q->id)
        ->assertSee('The query (read only)')
        ->assertSee('FROM ds_attendance a', false)
        ->assertSee('English')
        ->assertSee('Hinglish (Hindi in English letters)')
        ->assertSee('{class} {section} mein {date} kaun absent tha')
        ->assertDontSee('a removed one')
        ->assertSee('Clash with another saved query')
        ->assertSee('present in {class} {section} {date}')
        ->assertSee('{count} students were absent in {class} {section} on {date}.');
});

it('removes a phrasing only after the app’s own confirmation, keeping the row switched off', function () {
    $q = ($this->saved)();
    $p = ($this->phrasing)($q, 'absent list of {class} {section} {date}');

    Livewire::actingAs($this->admin)->test(BotTrainingSavedQueries::class)
        ->call('open', $q->id)
        ->set('removingPhrasing', $p->id)
        ->assertSee('Remove this phrasing?')
        ->assertSee('Cancel')
        ->call('removePhrasing')
        ->assertSet('removingPhrasing', null)
        ->assertDontSee('absent list of {class} {section} {date}');

    expect($p->fresh()->status)->toBe('off');
});

// --------------------------------------------------------------- follow-ups

it('lists a saved query’s follow-ups: the wording, its language, the query it leads to, uses and status', function () {
    $total = ($this->saved)(['pattern' => 'total number of students', 'params' => []]);
    $girls = ($this->saved)(['pattern' => 'how many {gender} students', 'params' => ['gender' => 'gender']]);
    $boys = ($this->saved)(['pattern' => 'how many boys students in {class}', 'params' => []]);
    ChatbotQueryFollowup::create([
        'school_id' => $this->school->id, 'from_saved_query_id' => $total->id, 'to_saved_query_id' => $girls->id,
        'pattern' => '{gender} kitni hain', 'normalized' => '{gender} kitni hain', 'language' => 'hi-Latn', 'uses_count' => 3,
    ]);
    ChatbotQueryFollowup::create([
        'school_id' => $this->school->id, 'from_saved_query_id' => $total->id, 'to_saved_query_id' => $boys->id,
        'pattern' => 'and boys in {class}', 'normalized' => 'and boys in {class}', 'language' => 'en', 'status' => 'off',
    ]);
    // Another query's follow-up is not in this drawer.
    ChatbotQueryFollowup::create([
        'school_id' => $this->school->id, 'from_saved_query_id' => $girls->id, 'to_saved_query_id' => $total->id,
        'pattern' => 'not this one', 'normalized' => 'not this one', 'language' => 'en',
    ]);

    Livewire::actingAs($this->admin)->test(BotTrainingSavedQueries::class)
        ->call('open', $total->id)
        ->assertSee('Follow-ups')
        ->assertSee('{gender} kitni hain')
        ->assertSee('Hinglish (Hindi in English letters)')
        ->assertSee('how many {gender} students')
        ->assertSee('used 3 times')
        ->assertSee('and boys in {class}')
        ->assertSee('Removed')
        ->assertDontSee('not this one')
        ->assertSeeHtml('wire:click="open('.$girls->id.')"');

    Livewire::actingAs($this->admin)->test(BotTrainingSavedQueries::class)
        ->call('open', $boys->id)
        ->assertSee('No follow-ups yet');
});

it('removes a follow-up only after the app’s own confirmation, keeping the row switched off', function () {
    $total = ($this->saved)(['pattern' => 'total number of students', 'params' => []]);
    $girls = ($this->saved)(['pattern' => 'how many {gender} students']);
    $f = ChatbotQueryFollowup::create([
        'school_id' => $this->school->id, 'from_saved_query_id' => $total->id, 'to_saved_query_id' => $girls->id,
        'pattern' => '{gender} kitni hain', 'normalized' => '{gender} kitni hain', 'language' => 'hi-Latn',
    ]);

    Livewire::actingAs($this->admin)->test(BotTrainingSavedQueries::class)
        ->call('open', $total->id)
        ->assertSeeHtml("removingFollowup', {$f->id})")
        ->set('removingFollowup', $f->id)
        ->assertSee('Remove this follow-up?')
        ->assertSee('Cancel')
        ->set('removingFollowup', null)
        ->assertDontSee('Remove this follow-up?')
        ->set('removingFollowup', $f->id)
        ->call('removeFollowup')
        ->assertDispatched('toast')
        ->assertSet('removingFollowup', null)
        ->assertSee('Removed')
        ->assertDontSeeHtml("removingFollowup', {$f->id})");

    expect($f->fresh()->status)->toBe(ChatbotQueryFollowup::OFF);
});

it('shows follow-ups to somebody with the page but not its Edit, without Remove, and refuses a remove', function () {
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    app(PermissionService::class)->setMany($role, ['chatbot.train'], true, $this->admin);
    app(RoleAbilities::class)->forget();
    $reader = User::factory()->create(['role_id' => $role->id]);

    $total = ($this->saved)(['pattern' => 'total number of students', 'params' => []]);
    $girls = ($this->saved)(['pattern' => 'how many {gender} students']);
    $f = ChatbotQueryFollowup::create([
        'school_id' => $this->school->id, 'from_saved_query_id' => $total->id, 'to_saved_query_id' => $girls->id,
        'pattern' => '{gender} kitni hain', 'normalized' => '{gender} kitni hain', 'language' => 'hi-Latn',
    ]);

    Livewire::actingAs($reader)->test(BotTrainingSavedQueries::class)
        ->call('open', $total->id)
        ->assertSee('{gender} kitni hain')
        ->assertDontSeeHtml('removingFollowup')
        ->set('removingFollowup', $f->id)
        ->call('removeFollowup')
        ->assertDispatched('toast', variant: 'error');

    expect($f->fresh()->status)->toBe(ChatbotQueryFollowup::ON);
});

it('runs a saved query as me, asking for the boxes it needs, and shows the table with the RTE badge', function () {
    $q = ($this->saved)();

    $runner = Mockery::mock();
    $runner->shouldReceive('run')
        ->once()
        ->withArgs(fn (User $user, bool $isParent, string $sql, array $slots) => $user->is($this->admin)
            && ! $isParent && $sql === $q->sql && $slots === ['section_id' => 31, 'date' => '2026-11-27'])
        ->andReturn(new QueryResult(true, null, ['name', 'roll_no', 'is_rte'], [['Diya Verma', '11', '1'], ['Kabir Singh', '19', '0']], 2));
    app()->instance(QueryRunner::class, $runner);

    Livewire::actingAs($this->admin)->test(BotTrainingSavedQueries::class)
        ->call('open', $q->id)
        ->assertSee('Section')
        ->assertSee('Date')
        ->set('runDate', '')
        ->call('runAsMe')
        ->assertHasErrors(['runSection', 'runDate'])
        ->set('runSection', 31)
        ->set('runDate', '2026-11-27')
        ->call('runAsMe')
        ->assertHasNoErrors()
        ->assertSee('2 rows')
        ->assertSee('Diya Verma')
        ->assertSee('Roll no')
        ->assertDontSee('Is rte')
        ->assertSeeHtml('data-rte');
});

it('says why a run as me did not run', function () {
    $q = ($this->saved)(['params' => []]);

    $runner = Mockery::mock();
    $runner->shouldReceive('run')->once()->andReturn(QueryResult::failed('ds_fee_dues is not in your menu'));
    app()->instance(QueryRunner::class, $runner);

    Livewire::actingAs($this->admin)->test(BotTrainingSavedQueries::class)
        ->call('open', $q->id)
        ->call('runAsMe')
        ->assertSee('It did not run')
        ->assertSee('ds_fee_dues is not in your menu');
});

// ---------------------------------------------------------------- languages

it('saves the phrasing languages, English always on', function () {
    Livewire::actingAs($this->admin)->test(BotTrainingLanguages::class)
        ->assertSet('languages', ['en', 'hi-Latn', 'hi'])
        ->set('languages', ['hi'])
        ->call('saveLanguages')
        ->assertSet('languages', ['en', 'hi'])
        ->assertSet('phraseLanguage', 'hi')
        ->set('languages', ['en', 'fr'])
        ->call('saveLanguages')
        ->assertHasErrors('languages');

    expect(ChatbotSetting::current()->phrasing_languages)->toBe(['en', 'hi']);
});

it('edits a bot phrase per language, and an empty one falls back to English', function () {
    Livewire::actingAs($this->admin)->test(BotTrainingLanguages::class)
        ->assertSee('Not made yet - said in English')
        ->call('edit', 'denied')
        ->set('editingText', 'Yeh aapke role mein nahi hai.')
        ->call('savePhrase')
        ->assertSee('Yeh aapke role mein nahi hai.');

    expect(ChatbotPhraseI18n::query()->where('language', 'hi-Latn')->where('phrase_key', 'denied')->value('text'))
        ->toBe('Yeh aapke role mein nahi hai.');

    Livewire::actingAs($this->admin)->test(BotTrainingLanguages::class)
        ->call('edit', 'denied')
        ->set('editingText', '  ')
        ->call('savePhrase');

    expect(ChatbotPhraseI18n::query()->where('phrase_key', 'denied')->exists())->toBeFalse();
});

it('makes a language’s phrases through PhraseMaker after the app’s own confirmation', function () {
    $maker = Mockery::mock();
    $maker->shouldReceive('make')
        ->once()
        ->withArgs(fn (string $language, array $english) => $language === 'hi'
            && array_keys($english) === LanguageAdmin::PHRASE_KEYS)
        ->andReturn(['denied' => 'यह आपकी भूमिका में नहीं है।', 'not_a_key' => 'x']);
    app()->instance(PhraseMaker::class, $maker);

    Livewire::actingAs($this->admin)->test(BotTrainingLanguages::class)
        ->call('showPhrases', 'hi')
        ->call('$set', 'confirmingMake', true)
        ->assertSee('Make the Hindi (हिन्दी) phrases?')
        ->call('makePhrases')
        ->assertSet('confirmingMake', false)
        ->assertSee('यह आपकी भूमिका में नहीं है।');

    expect(ChatbotPhraseI18n::query()->where('language', 'hi')->pluck('text', 'phrase_key')->all())
        ->toBe(['denied' => 'यह आपकी भूमिका में नहीं है।']);
});

it('keeps the safe-queries switch on AI learning, off by default', function () {
    expect((bool) ChatbotSetting::current()->answers_with_queries)->toBeFalse();

    Livewire::actingAs($this->superAdmin)->test(BotTraining::class)
        ->call('showTab', 'ai')
        ->assertSee('Claude answers with safe queries')
        ->assertSet('aiQueries', false)
        ->set('model', 'claude-opus-5-5')
        ->set('aiQueries', true)
        ->call('saveAi')
        ->assertHasNoErrors();

    expect((bool) ChatbotSetting::current()->answers_with_queries)->toBeTrue();
});

it('opens the new tabs on the page', function () {
    $this->bot->shouldReceive('canUse')->andReturn(false);

    $this->actingAs($this->admin)->get(route('settings.bot-training', ['tab' => 'queries']))
        ->assertOk()->assertSee('Saved queries')->assertSee('No saved queries yet');
    $this->actingAs($this->admin)->get(route('settings.bot-training', ['tab' => 'languages']))
        ->assertOk()->assertSee('Bot phrases')->assertSee('Always on');
});

// -------------------------------------------------------------- chat window

it('draws a data answer as a table: 50 rows, Show all up to 500, the RTE badge, no is_rte column', function () {
    $rows = [];
    for ($i = 1; $i <= 120; $i++) {
        $rows[] = ['Class V', 'Student '.$i, (string) $i, $i === 1 ? '1' : '0'];
    }

    $this->bot->shouldReceive('ask')->once()->andReturn(new ChatReply(
        ChatReply::ANSWERED, 'hi-Latn', '120 bachche absent the.', logId: 5,
        table: ['columns' => ['class_name', 'student_name', 'roll_no', 'is_rte'], 'rows' => $rows, 'total' => 120, 'truncated' => false],
    ));

    $chat = Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->call('openChat')
        ->call('ask', 'kal kaun absent tha')
        ->assertSee('120 bachche absent the.')
        ->assertSee('Showing 50 of 120 rows')
        ->assertSee('Student 50')
        ->assertDontSee('Student 51')
        ->assertSee('Roll no')
        ->assertDontSee('Is rte')
        ->assertSeeHtml('data-rte')
        // Beside the student's name, not the class name.
        ->assertSeeHtmlInOrder(['Class V', 'Student 1', 'data-rte', 'Student 2'])
        ->assertSee('Show all');

    expect($chat->get('messages')[1]['table']['rows'])->toHaveCount(50)
        ->and($chat->get('messages')[1]['language'])->toBe('hi-Latn');

    $id = $chat->get('messages')[1]['id'];
    $chat->call('showAll', $id)
        ->assertSee('Student 120')
        ->assertSee('120 rows')
        ->assertDontSee('Show all');
});

it('keeps a plain reply without a table', function () {
    $this->bot->shouldReceive('ask')->once()->andReturn(new ChatReply(ChatReply::ANSWERED, 'en', 'Go to Students.', logId: 6));

    Livewire::actingAs($this->teacher)->test(ChatDrawer::class)
        ->call('openChat')
        ->call('ask', 'where are students')
        ->assertSee('Go to Students.')
        ->assertDontSeeHtml('data-chat-table');
});

// ------------------------------------------------------------- usage report

it('splits answers by saved query and Claude, rejects by reason and questions by language', function () {
    $log = fn (string $key, string $outcome, string $language) => ChatLog::create([
        'school_id' => $this->school->id, 'user_id' => $this->teacher->id, 'text' => 'q', 'normalized' => 'q',
        'language' => $language, 'outcome' => $outcome, 'matched_key' => $key, 'created_at' => '2026-11-20 10:00:00',
    ]);
    $first = $log('sq:1', 'answered', 'hi');
    $log('sq:1?date=today', 'answered', 'en');
    $log('sq:2', 'clarify', 'hi'); // asked back: not an answer
    $log('intent:x', 'answered', 'hi-Latn');

    $call = fn (string $kind, string $language) => ChatbotAiCall::create([
        'school_id' => $this->school->id, 'user_id' => $this->teacher->id, 'shape' => 'q', 'model' => 'test', 'ok' => true,
        'kind' => $kind, 'language' => $language, 'created_at' => '2026-11-21 10:00:00',
    ]);
    $call('answer', 'en');
    $call('query', 'hi');
    $call('query', 'hi');
    $call('phrases', 'hi');

    foreach (['column s.aadhaar is not in ds_students', 'column s.aadhaar is not in ds_students', 'only SELECT is allowed'] as $reason) {
        ChatbotQueryReject::create(['school_id' => $this->school->id, 'chat_log_id' => $first->id, 'reason' => $reason, 'created_at' => '2026-11-21 10:00:00']);
    }

    $sources = app(ChatbotUsageReportService::class)->sources(['from' => '2026-11-01', 'to' => '2026-11-28']);

    expect($sources['saved'])->toBe(2)
        ->and($sources['claude_answer'])->toBe(1)
        ->and($sources['claude_query'])->toBe(2)
        ->and($sources['claude_phrases'])->toBe(1)
        ->and($sources['rejects_total'])->toBe(3)
        ->and($sources['rejects'][0])->toBe(['reason' => 'column s.aadhaar is not in ds_students', 'count' => 2])
        ->and(collect($sources['languages'])->firstWhere('language', 'hi'))->toBe(['language' => 'hi', 'questions' => 2, 'claude' => 2]);

    Livewire::actingAs($this->admin)->test(ChatbotUsageReport::class)
        ->set('from', '2026-11-01')->set('to', '2026-11-28')
        ->assertSee('From a saved query (no Claude)')
        ->assertSee('Queries refused')
        ->assertSee('column s.aadhaar is not in ds_students')
        ->assertSee('Questions by language')
        ->assertSee('Hinglish (Hindi in English letters)');
});

// ---------------------------------------------------------------------- API

it('answers the app with type table, its rows, total, truncated, summary and language', function () {
    $this->bot->shouldReceive('ask')->once()->withArgs(fn (User $u, string $text) => $u->is($this->teacher) && $text === 'kal kaun absent tha')
        ->andReturn(new ChatReply(
            ChatReply::ANSWERED, 'hi-Latn', '2 bachche absent the.', logId: 9,
            table: ['columns' => ['name', 'is_rte'], 'rows' => [['Diya', '1'], ['Kabir', '0']], 'total' => 2, 'truncated' => true],
        ));
    Sanctum::actingAs($this->teacher, ['chatbot.use']);

    $this->postJson('/api/v1/chatbot/ask', ['text' => 'kal kaun absent tha'])
        ->assertOk()
        ->assertJsonPath('data.type', 'table')
        ->assertJsonPath('data.language', 'hi-Latn')
        ->assertJsonPath('data.summary', '2 bachche absent the.')
        ->assertJsonPath('data.columns', ['name', 'is_rte'])
        ->assertJsonPath('data.rows.0', ['Diya', '1'])
        ->assertJsonPath('data.total', 2)
        ->assertJsonPath('data.truncated', true)
        ->assertJsonPath('data.can_vote', true);
});

it('answers the app with type text and its language for any other reply', function () {
    $this->bot->shouldReceive('ask')->once()->andReturn(new ChatReply(ChatReply::DENIED, 'en', 'This is not part of your role.'));
    Sanctum::actingAs($this->teacher, ['chatbot.use']);

    $this->postJson('/api/v1/chatbot/ask', ['text' => 'fees of 5 A'])
        ->assertOk()
        ->assertJsonPath('data.type', 'text')
        ->assertJsonPath('data.language', 'en')
        ->assertJsonMissingPath('data.rows')
        ->assertJsonPath('data.can_vote', false);
});

it('refuses the app without chatbot.use, an empty question, and another person’s log', function () {
    Sanctum::actingAs($this->teacher, ['students.view']);
    $this->postJson('/api/v1/chatbot/ask', ['text' => 'hi'])->assertForbidden();

    Sanctum::actingAs($this->teacher, ['chatbot.use']);
    $this->postJson('/api/v1/chatbot/ask', ['text' => ''])->assertUnprocessable();
    $this->postJson('/api/v1/chatbot/ask', ['text' => str_repeat('a', 301)])->assertUnprocessable();

    $theirs = ChatLog::create([
        'school_id' => $this->school->id, 'user_id' => $this->admin->id, 'text' => 'q', 'normalized' => 'q',
        'language' => 'en', 'outcome' => 'answered',
    ]);
    $this->postJson('/api/v1/chatbot/feedback', ['log_id' => $theirs->id, 'helpful' => true])->assertNotFound();
    $this->postJson('/api/v1/chatbot/pick', ['log_id' => $theirs->id, 'key' => 'x'])->assertNotFound();

    $this->bot->shouldReceive('canUse')->andReturn(false);
    $this->postJson('/api/v1/chatbot/ask', ['text' => 'hi'])->assertForbidden();
});

it('records a thumbs up from the app on the person’s own answer', function () {
    $mine = ChatLog::create([
        'school_id' => $this->school->id, 'user_id' => $this->teacher->id, 'text' => 'q', 'normalized' => 'q',
        'language' => 'en', 'outcome' => 'answered',
    ]);
    $this->bot->shouldReceive('feedback')->once()->withArgs(fn (User $u, int $id, bool $helpful) => $u->is($this->teacher) && $id === $mine->id && $helpful);
    Sanctum::actingAs($this->teacher, ['chatbot.use']);

    $this->postJson('/api/v1/chatbot/feedback', ['log_id' => $mine->id, 'helpful' => true])
        ->assertOk()
        ->assertJsonPath('data.helpful', true);
});

it('sends at most 500 rows', function () {
    $reply = new ChatReply(ChatReply::ANSWERED, 'en', 'Many.', table: [
        'columns' => ['n'], 'rows' => array_map(fn ($i) => [(string) $i], range(1, 600)), 'total' => 600, 'truncated' => true,
    ]);

    expect((new ChatReplyResource($reply))->toArray(request())['rows'])->toHaveCount(500);
});
