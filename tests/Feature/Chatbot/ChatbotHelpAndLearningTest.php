<?php

use App\Models\ChatLog;
use App\Models\KbQuestion;
use App\Models\Role;
use App\Models\User;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\KnowledgePack;
use App\Services\Chatbot\TrainingService;
use App\Support\Chatbot\ChatReply;
use Illuminate\Database\Eloquent\ModelNotFoundException;

require_once __DIR__.'/fixture.php';

/*
| Written answers (help docs, "where is"), permission before search, the
| quick buttons, the chat log, and the learning loop.
*/

beforeEach(function () {
    chatbotSchool($this);
    $this->bot = app(ChatbotService::class);
    $this->training = app(TrainingService::class);

    // See ChatbotAiLearningTest: "calendar colour" is a miss only at 0.3.
    config(['chatbot.thresholds.low' => 0.3]);
});

function botAsk(User $user, string $text, ?string $route = null): ChatReply
{
    test()->actingAs($user);

    return app(ChatbotService::class)->ask($user, $text, $route);
}

// ------------------------------------------------------------ help articles

it('answers "how do I add a student" from the help doc, in two phrasings', function () {
    foreach (['how do I add a new student', 'how can I add a student'] as $question) {
        $reply = botAsk($this->admin, $question);

        expect($reply->outcome)->toBe(ChatReply::ANSWERED, $question)
            ->and($reply->matchedKey)->toBe('help:students#add-a-new-student')
            ->and($reply->steps)->toHaveCount(9)
            ->and($reply->steps[0]['url'])->toBe(route('students.index'));
    }

    // English only (owner, 2026-10-22): the Hindi and Hinglish phrasings
    // are asked again in English, and no guide is given.
    foreach (['naya student kaise add karein', 'नया छात्र कैसे जोड़ें?'] as $question) {
        expect(botAsk($this->admin, $question))
            ->outcome->toBe(ChatReply::CLARIFY)
            ->matchedKey->toBe('english_only')
            ->steps->toBe([]);
    }
});

it('survives a misspelling', function () {
    expect(botAsk($this->admin, 'how to mark atendence')->matchedKey)->toBe('help:attendance#mark-a-section');
});

it('does not offer the add-student guide to a role without Add, not even as a suggestion', function () {
    // The shipped teacher role has Students at View only.
    $reply = botAsk($this->teacher, 'how do I add a new student');

    expect($reply->matchedKey)->not->toBe('help:students#add-a-new-student')
        ->and(collect($reply->suggestions)->pluck('key'))->not->toContain('help:students#add-a-new-student');
});

it('gives no student article at all to someone without the Students page', function () {
    $driver = chatbotStaffUser($this, Role::firstOrCreate(['code' => 'driver'], ['name' => 'Driver', 'scope' => 'staff'])->id);

    foreach (['how do I find a student', 'how to add a new student', 'student', 'export students to excel', 'sheet button missing'] as $question) {
        $reply = botAsk($driver, $question);
        $keys = collect($reply->suggestions)->pluck('key')->push($reply->matchedKey)->filter();

        expect($keys->filter(fn ($k) => str_starts_with($k, 'help:students') || str_starts_with($k, 'help:incomplete') || str_starts_with($k, 'menu:students')))
            ->toBeEmpty($question)
            ->and($reply->steps)->toBe([]);
    }
});

it('keeps somebody else’s step in the guide, without its link, saying who does it', function () {
    $photos = chatbotStaffUser($this, chatbotRole('photographer', ['students.view', 'students.all', 'students.photos', 'students.photos:edit']));

    $reply = botAsk($photos, 'how do I add a photo');

    expect($reply->matchedKey)->toBe('help:students#add-or-change-photographs');
    $last = $reply->steps[array_key_last($reply->steps)];
    expect($last['url'])->toBeNull()
        // Named by the roles that do it (HelpAnswers, step_by_role).
        ->and($last['text'])->toStartWith('(Done by ')
        ->and($last['text'])->toContain('Administrator');

    // The admin has Parents: the same step is plain.
    $admin = botAsk($this->admin, 'how do I add a photo');
    expect($admin->steps[array_key_last($admin->steps)]['text'])->not->toContain('(Done by ');
});

it('answers "where is" from the menu, only for screens the person may open', function () {
    $reply = botAsk($this->teacher, 'where is student attendance');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('menu:attendance.index')
        ->and($reply->links[0]['url'])->toBe(route('attendance.index'));

    // Teachers do not have Photographs.
    expect(botAsk($this->teacher, 'where is photographs')->matchedKey)->not->toBe('menu:students.photos');
});

// ------------------------------------------------------------ quick buttons

it('offers quick questions per page, only those the role allows, each of which answers', function () {
    $attendance = $this->bot->quickQuestions($this->teacher, 'attendance.index');
    $labels = array_column($attendance, 'label');

    expect($labels)->toContain('Who is absent today?')
        ->and($labels)->not->toContain('This month’s attendance report') // no report ability
        ->and(count($attendance))->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(5);

    foreach (['students.index', 'attendance.index', 'reports.attendance.students', 'dashboard'] as $route) {
        foreach ($this->bot->quickQuestions($this->admin, $route) as $quick) {
            $reply = botAsk($this->admin, $quick['text'], $route);

            expect($reply->outcome)->toBeIn([ChatReply::ANSWERED, ChatReply::CLARIFY], $quick['text'])
                ->and($reply->matchedKey)->not->toBe('english_only', $quick['text']);
        }
    }
});

// ------------------------------------------------------------ the log

it('logs every question with its outcome, never the answer', function () {
    $reply = botAsk($this->teacher, 'who is absent today', 'attendance.index');

    $log = ChatLog::findOrFail($reply->logId);
    expect($log->user_id)->toBe($this->teacher->id)
        ->and($log->outcome)->toBe(ChatReply::ANSWERED)
        ->and($log->matched_key)->toBe('intent:absentees_today')
        ->and($log->route)->toBe('attendance.index')
        ->and(json_encode($log->toArray()))->not->toContain('Sharma');

    $named = botAsk($this->teacher, 'attendance of Rohan in August');
    expect(ChatLog::findOrFail($named->logId)->normalized)->toBe('attendance {student} {month}')
        ->not->toContain('75');
});

it('reads every help doc with "*", and a name a doc happens to use is still a name', function () {
    config(['chatbot.help_docs' => ['*']]);

    expect(botAsk($this->admin, 'how to add a section')->matchedKey)->toBe('help:classes-and-sections#add-a-section')
        ->and(botAsk($this->admin, 'how do I do a new admission')->matchedKey)->toBe('help:students#add-a-new-student');

    // activity-log.md has "Sharma" in an example: it must not stop being a surname.
    expect(botAsk($this->teacher, 'roll number of Rahul Sharma'))
        ->matchedKey->toBe('intent:student_info')
        ->text->toContain('Roll number: 1');
});

it('keeps every question answered for sure in the knowledge base, each person counted once, and the pack carries it', function () {
    $other = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    botAsk($this->admin, 'how to mark atendence');
    botAsk($this->admin, 'how to mark atendence');
    botAsk($other, 'how to mark atendence');

    $row = KbQuestion::sole();
    expect($row->status)->toBe(KbQuestion::APPROVED)
        ->and($row->source)->toBe(KbQuestion::SOURCE_ANSWERED)
        ->and($row->answer_key)->toBe('help:attendance#mark-a-section')
        ->and($row->confirm_count)->toBe(2);

    // A student's details: kept as a shape, never with the name in it.
    botAsk($this->teacher, 'roll number of Rahul Sharma');
    $named = KbQuestion::query()->where('answer_key', 'intent:student_info')->sole();
    expect($named->normalized)->not->toContain('rahul')->not->toContain('sharma')
        ->and(strtolower((string) $named->text))->not->toContain('rahul')->not->toContain('sharma')
        ->and(collect(app(KnowledgePack::class)->export()['questions'])->pluck('answer_key'))
        ->toContain('help:attendance#mark-a-section', 'intent:student_info');

    // Nothing kept for what was not answered for sure.
    botAsk($this->admin, 'calendar colour');
    expect(KbQuestion::count())->toBe(2);
});

it('hides a misspelt name the bot resolved to a child, even with another first letter', function () {
    // "gohan": StudentFinder reads it as Rohan Gupta (one slip, and Gupta
    // starts with g) - so it is a name, and no row may keep it.
    $reply = botAsk($this->teacher, 'roll number of gohan');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:student_info');

    $row = KbQuestion::sole();
    expect($row->normalized)->toContain('{student}')->not->toContain('gohan')
        ->and(strtolower((string) $row->text))->not->toContain('gohan')
        ->and(json_encode(app(KnowledgePack::class)->export()))->not->toContain('gohan');
});

it('lets 👍 vouch for a pairing and 👎 withdraw it; rejected once nobody vouches', function () {
    $reply = botAsk($this->admin, 'how to mark atendence');
    $row = KbQuestion::sole();

    $this->bot->feedback($this->admin, $reply->logId, false);
    expect($row->fresh()->status)->toBe(KbQuestion::REJECTED);

    // Rejected stays rejected, and is not in the pack.
    botAsk($this->admin, 'how to mark atendence');
    expect($row->fresh()->status)->toBe(KbQuestion::REJECTED)
        ->and(app(KnowledgePack::class)->export()['questions'])->toBe([]);
});

it('queues unanswered and thumbs-down questions for training, grouped', function () {
    $first = botAsk($this->teacher, 'calendar colour');
    botAsk($this->admin, 'calendar colour?');
    $answered = botAsk($this->teacher, 'how do I find a student');
    $this->bot->feedback($this->teacher, $answered->logId, false);

    $queue = $this->training->unanswered();

    expect($first->outcome)->toBe(ChatReply::UNANSWERED)
        ->and($queue->firstWhere('normalized', 'calendar colour')?->count)->toBe(2)
        ->and($queue->pluck('sample'))->toContain('how do I find a student');

    // Somebody else cannot vote on my log.
    expect(fn () => $this->bot->feedback($this->admin, $answered->logId, true))
        ->toThrow(ModelNotFoundException::class);
});

// ------------------------------------------------------------ learning

it('learns a paraphrase only when three different people pick the same answer', function () {
    $target = 'help:attendance-reports#see-one-sections-month';
    $users = [$this->admin, ...array_map(fn ($i) => User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]), [1, 2])];

    // One person picking three times teaches nothing.
    foreach (range(1, 3) as $ignored) {
        $reply = botAsk($users[0], 'sheet button missing');
        expect($reply->outcome)->toBe(ChatReply::SUGGESTED)
            ->and(collect($reply->suggestions)->pluck('key'))->toContain($target);
        $this->bot->pick($users[0], $reply->logId, $target);
    }

    $row = KbQuestion::sole();
    expect($row->status)->toBe(KbQuestion::PENDING)
        ->and($row->confirm_count)->toBe(1)
        ->and($this->training->pendingQuestions()->first()->answer_label)->toBe("See one section's month");

    foreach ([$users[1], $users[2]] as $user) {
        $reply = botAsk($user, 'sheet button missing');
        $picked = $this->bot->pick($user, $reply->logId, $target);
        expect($picked->outcome)->toBe(ChatReply::ANSWERED)->and($picked->matchedKey)->toBe($target);
    }

    expect($row->fresh()->status)->toBe(KbQuestion::APPROVED)
        ->and($row->fresh()->confirm_count)->toBe(3);

    // Now it answers straight away.
    $again = botAsk($this->admin, 'sheet button missing');
    expect($again->outcome)->toBe(ChatReply::ANSWERED)->and($again->matchedKey)->toBe($target);
});

it('lets an admin add and remove synonyms; there is no teach any more', function () {
    expect(method_exists($this->training, 'teach'))->toBeFalse();

    $this->training->addSynonym('gairmojood', 'absent', $this->admin);
    expect(botAsk($this->teacher, 'who is gairmojood today')->matchedKey)->toBe('intent:absentees_today');

    $synonym = $this->training->synonyms()->sole();
    $this->training->removeSynonym($synonym->id);
    expect($this->training->synonyms())->toBeEmpty();

    expect(collect($this->training->answerKeys())->pluck('key'))->toContain('intent:absentees_today', 'menu:students.index', 'help:students#export');
});

it('reports the knowledge pack import question by question, then synonym by synonym', function () {
    $seen = [];

    $result = app(KnowledgePack::class)->import([
        'format' => KnowledgePack::FORMAT,
        'version' => 1,
        'questions' => [
            ['shape' => 'who is not here today', 'answer_key' => 'intent:absentees_today'],
            ['shape' => 'absent kids list', 'answer_key' => 'intent:absentees_today'],
            ['shape' => 'something', 'answer_key' => 'no-such-answer'],
        ],
        'synonyms' => [
            ['word' => 'gairmojood', 'canonical' => 'absent'],
            ['word' => '1', 'canonical' => 'absent'],
        ],
    ], $this->admin, function (int $done, ?int $total = null, ?string $phase = null) use (&$seen) {
        $seen[] = [$phase, $done, $total];
    });

    expect($result)->toBe(['added' => 2, 'updated' => 0, 'skipped' => 1, 'synonyms' => 1])
        ->and($seen)->toBe([
            ['questions', 0, 3], ['questions', 1, 3], ['questions', 2, 3], ['questions', 3, 3],
            ['synonyms', 0, 2], ['synonyms', 1, 2], ['synonyms', 2, 2],
        ]);
});
