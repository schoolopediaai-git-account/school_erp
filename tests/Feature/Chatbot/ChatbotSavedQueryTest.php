<?php

use App\Models\ChatbotQueryPhrasing;
use App\Models\ChatbotQueryReject;
use App\Models\ChatbotSavedQuery;
use App\Models\ChatbotSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Saved\Pattern;
use App\Services\Chatbot\Saved\SavedQueries;
use App\Support\Chatbot\ChatReply;

require_once __DIR__.'/saved-query-fixture.php';

/*
| Saved queries (chatbot-rag-plan.md §6): a safe query Claude wrote is kept
| for the asker's role as a pattern, approved by 👍, and answers the same
| question again without Claude - with the new question's own slots, under
| the new asker's own scope. One SQL, one row.
*/

beforeEach(function () {
    savedQuerySchool($this);
});

it('reads a question as a pattern with its slots as placeholders', function () {
    $read = app(Pattern::class)->question('who was absent in 6 A yesterday');

    expect($read['pattern'])->toBe('who absent {class} {section} {date}')
        ->and($read['slots'])->toBe(['class_id' => $this->six->id, 'section_id' => $this->a->id, 'date' => 'yesterday'])
        ->and($read['placeholders'])->toBe(['{class}', '{date}', '{section}']);

    // A phrasing with placeholders lands on the same form.
    expect(app(Pattern::class)->phrasing('who was absent in {class} {section} {date}')['normalized'])->toBe('who absent {class} {section} {date}')
        ->and(app(Pattern::class)->phrasing('who was absent in class {class} section {section} on {date}')['normalized'])->toBe('who absent {class} {section} {date}')
        ->and(app(Pattern::class)->params("SELECT 1 FROM ds_attendance a WHERE a.class_id = :class_id AND a.date = :date AND x = ':nope' LIMIT 1"))->toBe(['class_id' => 'class_id', 'date' => 'date']);
});

it('keeps a safe query as pending, with its pattern, params, datasets and phrasings', function () {
    $logId = keepQuery($this->admin, 'who was absent in 6 A today', absentQuery($this));

    $row = ChatbotSavedQuery::query()->sole();

    expect($row->status)->toBe(ChatbotSavedQuery::PENDING)
        ->and($row->role_key)->toBe((string) $this->admin->role_id)
        ->and($row->pattern)->toBe('who absent {class} {section} {date}')
        ->and($row->params)->toBe(['class_id' => 'class_id', 'date' => 'date', 'section_id' => 'section_id'])
        ->and($row->datasets)->toBe(['ds_attendance'])
        ->and($row->created_by_log_id)->toBe($logId)
        ->and($row->summary_templates)->toHaveKeys(['en', 'hi', 'hi-Latn'])
        ->and($row->sql)->not->toContain('Rahul');

    $phrasings = ChatbotQueryPhrasing::query()->where('status', ChatbotQueryPhrasing::ON)->get();
    expect($phrasings->pluck('language')->unique()->sort()->values()->all())->toBe(['en', 'hi', 'hi-Latn'])
        ->and($phrasings->where('source', ChatbotQueryPhrasing::SOURCE_ASKED)->pluck('chat_log_id')->all())->toBe([$logId]);

    // Pending answers nobody yet.
    expect(app(SavedQueries::class)->match($this->admin, 'who was absent in 6 B today', 'en'))->toBeNull();
});

it('approves on 👍 and stays pending on 👎', function () {
    $down = keepQuery($this->admin, 'who was absent in 6 A today', absentQuery($this));
    app(ChatbotService::class)->feedback($this->admin, $down, false);
    expect(ChatbotSavedQuery::query()->sole()->status)->toBe(ChatbotSavedQuery::PENDING);

    app(ChatbotService::class)->feedback($this->admin, $down, true);
    expect(ChatbotSavedQuery::query()->sole()->status)->toBe(ChatbotSavedQuery::APPROVED);
});

it('keeps one row for one SQL: the same query asked another way adds its phrasings', function () {
    keepQuery($this->admin, 'who was absent in 6 A today', absentQuery($this));
    $second = keepQuery($this->admin, 'absentees of 6 B today', absentQuery($this, [
        'english' => 'absentees of 6 B today',
        'slots' => ['class_id' => $this->six->id, 'section_id' => $this->b->id, 'date' => 'today'],
        'phrasings' => [['language' => 'en', 'text' => 'who did not come to school {date} in {class} {section}']],
    ]));

    expect(ChatbotSavedQuery::query()->count())->toBe(1)
        ->and(ChatbotQueryPhrasing::query()->where('phrasing', 'absentees of 6 B today')->value('chat_log_id'))->toBe($second)
        ->and(ChatbotQueryPhrasing::query()->where('phrasing', 'who did not come to school {date} in {class} {section}')->exists())->toBeTrue();

    // The second asker's 👍 approves the shared row too.
    app(SavedQueries::class)->vote($second, true);
    expect(ChatbotSavedQuery::query()->sole()->status)->toBe(ChatbotSavedQuery::APPROVED);

    // Another role keeps its own row for the same SQL.
    keepQuery($this->teacher, 'who was absent in 6 A today', absentQuery($this));
    expect(ChatbotSavedQuery::query()->count())->toBe(2);
});

it('never keeps a question that names a student, nor one whose slots the pattern cannot read', function () {
    keepQuery($this->admin, 'was Rohan Gupta absent today', absentQuery($this, ['english' => 'was Rohan Gupta absent today']));
    expect(ChatbotSavedQuery::query()->count())->toBe(0);

    // The SQL reads :today, but the question has a day: a replay tomorrow
    // for "yesterday" would answer today - so it is not kept.
    keepQuery($this->admin, 'who was absent in 6 A today', absentQuery($this, [
        'sql' => "SELECT a.name FROM ds_attendance a WHERE a.class_id = :class_id AND a.section_id = :section_id AND a.date = :today AND a.status = 'A' LIMIT 100",
    ]));
    expect(ChatbotSavedQuery::query()->count())->toBe(0);

    // Claude's slots say 6 B but its English says 6 A: read wrong, not kept.
    keepQuery($this->admin, 'who was absent in 6 A today', absentQuery($this, [
        'slots' => ['class_id' => $this->six->id, 'section_id' => $this->b->id, 'date' => 'today'],
    ]));
    expect(ChatbotSavedQuery::query()->count())->toBe(0);
});

it('never keeps or matches a saved query for a parent', function () {
    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    keepQuery($parent, 'who was absent in 6 A today', absentQuery($this));

    expect(ChatbotSavedQuery::query()->count())->toBe(0)
        ->and(app(SavedQueries::class)->match($parent, 'who was absent in 6 A today', 'en'))->toBeNull();
});

it('answers a matching question from the saved query, with the new question’s slots and the asker’s scope', function () {
    approvedQuery($this->admin, 'who was absent in 6 A today', absentQuery($this));

    // Another section: the slots are this question's, not Claude's.
    $reply = savedAsk($this->admin, 'who was absent in 6 B today');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('sq:'.ChatbotSavedQuery::query()->value('id'))
        ->and($reply->table)->not->toBeNull()
        ->and(collect($reply->table['rows'])->flatten()->all())->toContain('Bela Singh')->not->toContain('Rahul Sharma')
        ->and($reply->text)->toContain('1 students were absent')
        ->and(ChatbotSavedQuery::query()->value('uses_count'))->toBe(1);

    // The same query for the teacher of 6 A, kept for the teacher's role:
    // 6 B is outside their classes, so the scope gives no rows.
    approvedQuery($this->teacher, 'who was absent in 6 A today', absentQuery($this));
    $mine = savedAsk($this->teacher, 'who was absent in 6 A today');
    $other = savedAsk($this->teacher, 'who was absent in 6 B today');

    expect(collect($mine->table['rows'] ?? [])->flatten()->all())->toContain('Rahul Sharma')
        ->and($other->table['rows'] ?? [])->toBe([])
        ->and(collect($other->table['rows'] ?? [])->flatten()->all())->not->toContain('Bela Singh');
});

it('does not replay for a person who lost the dataset, and logs the reason only', function () {
    $roleId = chatbotRole('counter', ['students.view']);
    $user = chatbotStaffUser($this, $roleId);
    approvedQuery($user, 'who was absent in 6 A today', absentQuery($this));

    $reply = savedAsk($user, 'who was absent in 6 A today');

    expect($reply->matchedKey)->not->toStartWith('sq:')
        ->and(collect($reply->table['rows'] ?? [])->flatten()->all())->not->toContain('Rahul Sharma');

    $reject = ChatbotQueryReject::query()->sole();
    expect($reject->reason)->toContain('ds_attendance')->not->toContain('SELECT');
});

it('answers nothing from saved queries when the switch is off, or the query is switched off', function () {
    approvedQuery($this->admin, 'who was absent in 6 A today', absentQuery($this));

    ChatbotSavedQuery::query()->update(['status' => ChatbotSavedQuery::OFF]);
    expect(app(SavedQueries::class)->match($this->admin, 'who was absent in 6 A today', 'en'))->toBeNull();

    ChatbotSavedQuery::query()->update(['status' => ChatbotSavedQuery::APPROVED]);
    expect(app(SavedQueries::class)->match($this->admin, 'who was absent in 6 A today', 'en'))->not->toBeNull();

    ChatbotSetting::current()->forceFill(['answers_with_queries' => false])->save();
    expect(app(SavedQueries::class)->match($this->admin, 'who was absent in 6 A today', 'en'))->toBeNull()
        ->and(savedAsk($this->admin, 'who was absent in 6 A today')->matchedKey)->not->toStartWith('sq:');
});

it('only matches the person’s own role', function () {
    approvedQuery($this->admin, 'who was absent in 6 A today', absentQuery($this));

    expect(app(SavedQueries::class)->match($this->teacher, 'who was absent in 6 A today', 'en'))->toBeNull();
});
