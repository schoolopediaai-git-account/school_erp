<?php

use App\Models\ChatbotQueryFollowup;
use App\Models\ChatbotQueryPhrasing;
use App\Models\ChatbotSavedQuery;
use App\Models\ChatbotSetting;
use App\Models\ClassTeacher;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Services\Chatbot\AiAnswerer;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Saved\SavedQueries;
use App\Support\Access\TeachingScope;
use App\Support\Chatbot\ChatReply;
use App\Support\Lookups\LookupCatalogue;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__.'/saved-query-fixture.php';

/*
| Follow-up questions (chatbot-rag-plan.md §9, owner 2026-11-28): the chat
| follows the talk. "total number of students?", then "girls kitni hain?",
| "aur class 6 mein?", "section B?" - each only says what changes - and
| "who were absent yesterday?" is a new question again.
|
| Girls here: Rahul Verma (VI A) and Bela Singh (VI B). Claude is a scripted
| fake; every request it was sent is searched for names.
*/

final class FollowUpClaude implements ClientInterface
{
    /** @var list<string> */
    public array $raw = [];

    /** @var list<array<string, mixed>> */
    public array $bodies = [];

    /** @var list<array<string, mixed>> */
    public array $script = [];

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->raw[] = (string) $request->getBody();
        $this->bodies[] = json_decode((string) $request->getBody(), true);

        return new Response(200, ['content-type' => 'application/json'], json_encode(array_shift($this->script) ?? self::text('(no script left)')));
    }

    /** One question answered with query_data: the call, then Claude's own line. */
    public function answers(array $input, string $line = 'Here it is.'): void
    {
        $this->script[] = self::message([['type' => 'tool_use', 'id' => 'toolu_'.count($this->script), 'name' => 'query_data', 'input' => (object) $input]], 'tool_use');
        $this->script[] = self::text($line);
    }

    public static function text(string $text): array
    {
        return self::message([['type' => 'text', 'text' => $text]], 'end_turn');
    }

    /** @param  list<array<string, mixed>>  $content */
    private static function message(array $content, string $stop): array
    {
        return [
            'id' => 'msg_'.uniqid(), 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => $content, 'stop_reason' => $stop, 'stop_sequence' => null,
            'usage' => ['input_tokens' => 100, 'output_tokens' => 20, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
        ];
    }

    /** The first user turn of the n-th request (0-based). */
    public function question(int $request): string
    {
        $content = $this->bodies[$request]['messages'][0]['content'] ?? '';

        return is_string($content) ? $content : (string) json_encode($content);
    }

    public function everything(): string
    {
        return implode("\n", $this->raw);
    }
}

beforeEach(function () {
    savedQuerySchool($this);

    Student::query()->whereKey([$this->rahulV->id, $this->bela->id])->update(['gender_id' => app(LookupCatalogue::class)->id('gender', 'F')]);

    $this->claude = new FollowUpClaude;
    app()->instance(AiAnswerer::class, app()->make(AiAnswerer::class, ['transporter' => $this->claude]));
    app()->forgetInstance(ChatbotService::class);

    ChatbotSetting::current()->update([
        'ai_enabled' => true, 'ai_answers' => true, 'provider' => 'claude',
        'api_key' => 'sk-ant-api03-secret-a1b2', 'model' => 'claude-sonnet-5-5', 'daily_limit' => 200,
        'answers_with_queries' => true,
    ]);

    app(ChatbotService::class)->forgetConversation();
});

if (! function_exists('followAsk')) {
    function followAsk(User $user, string $text): ChatReply
    {
        test()->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text);
    }

    /** The one figure a count reply's table holds. */
    function followCount(ChatReply $reply): ?string
    {
        return $reply->table['rows'][0][0] ?? null;
    }

    /** @param  array<string, mixed>  $slots */
    function followQuery(string $sql, array $slots, string $english, string $language, string $summary): array
    {
        return [
            'sql' => $sql,
            'slots' => array_replace(['class_id' => null, 'section_id' => null, 'date' => null, 'month' => null, 'from' => null, 'to' => null, 'gender' => null, 'number' => null], $slots),
            'language' => $language,
            'english' => $english,
            'summary' => ['en' => $summary],
            'phrasings' => [['language' => 'en', 'text' => $english]],
        ];
    }

    function allStudentsQuery(string $language = 'en'): array
    {
        return followQuery('SELECT COUNT(*) AS students FROM ds_students s LIMIT 1', [], 'how many students are there in the school', $language, '{count} students are in the school.');
    }

    function girlsQuery(string $language = 'en'): array
    {
        return followQuery('SELECT COUNT(*) AS students FROM ds_students s WHERE s.gender = :gender LIMIT 1', ['gender' => 'F'], 'how many girls are there in the school', $language, '{count} {gender} are in the school.');
    }

    function girlsInClassQuery(int $classId, string $language = 'en'): array
    {
        return followQuery('SELECT COUNT(*) AS students FROM ds_students s WHERE s.gender = :gender AND s.class_id = :class_id LIMIT 1', ['gender' => 'F', 'class_id' => $classId], 'how many girls are there in class 6', $language, '{count} {gender} are in {class}.');
    }

    function girlsInSectionQuery(int $classId, int $sectionId, string $section = 'B', string $language = 'en'): array
    {
        return followQuery('SELECT COUNT(*) AS students FROM ds_students s WHERE s.gender = :gender AND s.class_id = :class_id AND s.section_id = :section_id LIMIT 1', ['gender' => 'F', 'class_id' => $classId, 'section_id' => $sectionId], 'how many girls are there in class 6 section '.$section, $language, '{count} {gender} are in {class} {section}.');
    }

    function absentQuery2(string $date, string $english, string $language = 'en'): array
    {
        return followQuery("SELECT a.name, a.roll_no, a.is_rte FROM ds_attendance a WHERE a.date = :date AND a.status = 'A' ORDER BY a.name LIMIT 100", ['date' => $date], $english, $language, '{count} students were absent on {date}.');
    }
}

const FOLLOWS = 'This question follows the last data answer';

// ------------------------------------------------------------ the owner's five questions

it('follows the talk in each language: students, girls, class 6, section B, then a new question', function (string $language, array $asked) {
    $this->claude->answers(allStudentsQuery($language));
    $this->claude->answers(girlsQuery($language));
    $this->claude->answers(girlsInClassQuery($this->six->id, $language));
    $this->claude->answers(girlsInSectionQuery($this->six->id, $this->b->id, 'B', $language));
    $this->claude->answers(absentQuery2('yesterday', 'who were absent yesterday', $language));

    $replies = array_map(fn (string $q) => followAsk($this->admin, $q), $asked);

    expect(array_map('followCount', array_slice($replies, 0, 4)))->toBe(['5', '2', '2', '1'])
        ->and(collect($replies)->pluck('outcome')->unique()->values()->all())->toBe([ChatReply::ANSWERED]);

    // Rows 2-4 went to Claude with the last query - its SQL, slots and row
    // count; row 1 and the new question 5 without.
    $first = fn (int $row) => $this->claude->question(($row - 1) * 2);

    expect($first(1))->not->toContain(FOLLOWS)
        ->and($first(2))->toContain(FOLLOWS)->toContain('SELECT COUNT(*) AS students FROM ds_students s LIMIT 1')->toContain('It gave 1 row')
        ->and($first(3))->toContain(FOLLOWS)->toContain('s.gender = :gender')->toContain('"gender":"F"')
        ->and($first(4))->toContain(FOLLOWS)->toContain('s.class_id = :class_id')->toContain('"class_id":'.$this->six->id)
        ->and($first(5))->not->toContain(FOLLOWS)
        ->and($this->claude->bodies)->toHaveCount(10);

    // Each follow-up is kept under its whole English question, never its own words.
    $questions = ChatbotSavedQuery::query()->orderBy('id')->pluck('english_question')->all();
    expect($questions)->toBe([
        'how many students are there in the school', 'how many girls are there in the school',
        'how many girls are there in class 6', 'how many girls are there in class 6 section B', 'who were absent yesterday',
    ]);

    foreach (array_slice($asked, 1, 3) as $followUp) {
        expect(ChatbotQueryPhrasing::query()->where('phrasing', $followUp)->exists())->toBeFalse();
    }

    expect($this->claude->everything())->not->toContain('Rahul')->not->toContain('Bela')->not->toContain('Verma');
})->with([
    'English' => ['en', ['total number of students?', 'and girls?', 'and in class 6?', 'section B?', 'who were absent yesterday?']],
    'Hinglish' => ['hi-Latn', ['total kitne students hain?', 'girls kitni hain?', 'aur class 6 mein?', 'section B?', 'kal kaun absent tha?']],
    'Hindi' => ['hi', ['कुल कितने विद्यार्थी हैं?', 'लड़कियाँ कितनी हैं?', 'और कक्षा 6 में?', 'सेक्शन बी?', 'कल कौन अनुपस्थित था?']],
]);

// ------------------------------------------------------------ without Claude

it('runs the last query again when only a slot changes, without Claude', function () {
    $this->claude->answers(girlsInSectionQuery($this->six->id, $this->b->id));

    $first = followAsk($this->admin, 'how many girls in 6 B?');
    $sectionA = followAsk($this->admin, 'section A?');
    $sevenA = followAsk($this->admin, 'aur 7 A?');
    $boys = followAsk($this->admin, 'and boys?');

    expect(followCount($first))->toBe('1')
        ->and(followCount($sectionA))->toBe('1')
        ->and($sectionA->text)->toContain('Class VI A')
        ->and(followCount($sevenA))->toBe('0')
        ->and($sevenA->text)->toContain('Class VII A')
        ->and(followCount($boys))->toBe('1')
        ->and($boys->text)->toContain('boys')
        ->and($this->claude->bodies)->toHaveCount(2);
});

it('keeps a teacher to their own classes on a follow-up: "class 7?" gives nothing', function () {
    $this->claude->answers(girlsInClassQuery($this->six->id));

    $mine = followAsk($this->teacher, 'how many girls in class 6?');
    $other = followAsk($this->teacher, 'class 7?');

    expect(followCount($mine))->toBe('1')
        ->and(followCount($other))->toBe('0')
        ->and($this->claude->bodies)->toHaveCount(2);
});

it('sends Claude the last query’s SQL and row count for a follow-up, never its rows', function () {
    $this->claude->answers(followQuery(
        "SELECT a.name, a.roll_no, a.is_rte FROM ds_attendance a WHERE a.class_id = :class_id AND a.section_id = :section_id AND a.date = :date AND a.status = 'A' LIMIT 100",
        ['class_id' => $this->six->id, 'section_id' => $this->a->id, 'date' => 'today'], 'who was absent in 6 A today', 'en', '{count} students were absent in {class} {section} on {date}.',
    ));
    $this->claude->answers(girlsInClassQuery($this->six->id));

    $absent = followAsk($this->admin, 'who was absent in 6 A today?');
    followAsk($this->admin, 'and only girls?');

    expect(collect($absent->table['rows'])->flatten()->all())->toContain('Rahul Sharma')
        ->and($this->claude->question(2))->toContain(FOLLOWS)->toContain("a.status = 'A'")->toContain('It gave 1 row')
        ->and($this->claude->everything())->not->toContain('Rahul')->not->toContain('Sharma');
});

it('answers the whole English question of a follow-up later as its own saved query', function () {
    $this->claude->answers(allStudentsQuery());
    $this->claude->answers(girlsQuery());

    followAsk($this->admin, 'total number of students?');
    $girls = followAsk($this->admin, 'and girls?');
    app(ChatbotService::class)->feedback($this->admin, (int) $girls->logId, true);

    app(ChatbotService::class)->forgetConversation();
    $again = followAsk($this->admin, 'how many girls are there in the school');

    expect($again->matchedKey)->toBe('sq:'.ChatbotSavedQuery::query()->where('english_question', 'how many girls are there in the school')->value('id'))
        ->and(followCount($again))->toBe('2')
        ->and($this->claude->bodies)->toHaveCount(4);
});

// ------------------------------------------------------------ learnt follow-ups

it('learns a follow-up on 👍 and answers it without Claude for another person of the role, in their scope', function () {
    $this->claude->answers(allStudentsQuery());
    $this->claude->answers(girlsQuery('hi-Latn'));

    $all = followAsk($this->teacher, 'total number of students?');
    $girls = followAsk($this->teacher, 'girls kitni hain?');
    app(ChatbotService::class)->feedback($this->teacher, (int) $all->logId, true);
    app(ChatbotService::class)->feedback($this->teacher, (int) $girls->logId, true);

    [$from, $to] = ChatbotSavedQuery::query()->orderBy('id')->get()->all();
    $link = ChatbotQueryFollowup::query()->sole();

    expect([followCount($all), followCount($girls)])->toBe(['3', '1'])
        ->and($link->from_saved_query_id)->toBe($from->id)
        ->and($link->to_saved_query_id)->toBe($to->id)
        ->and($link->language)->toBe('hi-Latn')
        ->and($link->pattern)->toBe('{gender} kitni hain')
        ->and($link->status)->toBe(ChatbotQueryFollowup::ON)
        ->and(app(SavedQueries::class)->followupsOf($from)->pluck('id')->all())->toBe([$link->id]);

    // Another teacher, class teacher of VI B only: the same two steps, no Claude, their own class.
    $other = chatbotStaffUser($this, Role::where('code', 'teacher')->value('id'));
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->b->id, 'staff_id' => $other->staff->id,
    ]);
    app(TeachingScope::class)->forget();
    app(ChatbotService::class)->forgetConversation();

    $theirAll = followAsk($other, 'total number of students?');
    $theirBoys = followAsk($other, 'boys kitne hain?');

    expect($theirAll->matchedKey)->toBe('sq:'.$from->id)
        ->and(followCount($theirAll))->toBe('1')
        ->and($theirBoys->matchedKey)->toBe('sq:'.$to->id)
        ->and(followCount($theirBoys))->toBe('0')
        ->and($this->claude->bodies)->toHaveCount(4)
        ->and($link->fresh()->uses_count)->toBe(1);

    // Removed on Bot training: Claude again next time.
    expect(app(SavedQueries::class)->removeFollowup($link->id))->toBeTrue()
        ->and($link->fresh()->status)->toBe(ChatbotQueryFollowup::OFF);
});

it('keeps one link per step, and none when the same step is learnt towards another query', function () {
    $this->claude->answers(allStudentsQuery());
    $this->claude->answers(girlsQuery('hi-Latn'));

    $all = followAsk($this->admin, 'total number of students?');
    $girls = followAsk($this->admin, 'girls kitni hain?');
    app(ChatbotService::class)->feedback($this->admin, (int) $all->logId, true);
    app(ChatbotService::class)->feedback($this->admin, (int) $girls->logId, true);
    app(ChatbotService::class)->feedback($this->admin, (int) $girls->logId, true);

    expect(ChatbotQueryFollowup::query()->count())->toBe(1);

    // The same step, Claude this time writing another query: a clash.
    $from = ChatbotSavedQuery::query()->orderBy('id')->firstOrFail();
    $logId = approvedQuery($this->admin, 'who was absent in 6 A today', absentQuery($this));
    $other = ChatbotSavedQuery::query()->where('created_by_log_id', $logId)->firstOrFail();
    app(SavedQueries::class)->noteFollowUp($logId, ['id' => $from->id], 'girls kitni hain?', 'hi-Latn', $other);
    app(SavedQueries::class)->vote($logId, true);

    expect(ChatbotQueryFollowup::query()->count())->toBe(1)
        ->and(ChatbotQueryFollowup::query()->value('status'))->toBe(ChatbotQueryFollowup::OFF);
});

it('treats a question with its own subject as new, even after a query and starting with "kitne"', function (string $question) {
    $this->claude->answers(allStudentsQuery());
    $this->claude->answers(absentQuery2('today', 'how many students are absent today'));

    followAsk($this->admin, 'total number of students?');
    followAsk($this->admin, $question);

    expect($this->claude->bodies)->toHaveCount(4)
        ->and($this->claude->question(2))->not->toContain(FOLLOWS);
})->with([
    'Hinglish' => ['kitne bachche absent hain?'],
    'English' => ['who is absent today?'],
    'Hindi' => ['आज कितने विद्यार्थी अनुपस्थित हैं?'],
]);

it('does not follow a query for a parent', function () {
    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    session(['chatbot.conversation' => ['query' => ['english' => 'how many students are there in the school', 'slots' => [], 'count' => 1, 'sql' => 'SELECT COUNT(*) AS students FROM ds_students s LIMIT 1'], 'at' => now()->getTimestamp()]]);
    $this->claude->script[] = FollowUpClaude::text('Please ask about your own child.');

    followAsk($parent, 'girls kitni hain?');

    expect($this->claude->everything())->not->toContain(FOLLOWS)->not->toContain('ds_students s LIMIT 1');
});

// ------------------------------------------------------------ forgetting

it('forgets the last query on Clear and after thirty minutes', function () {
    $this->claude->answers(allStudentsQuery());
    $this->claude->answers(girlsQuery());
    $this->claude->answers(allStudentsQuery());
    $this->claude->answers(girlsQuery());

    followAsk($this->admin, 'total number of students?');
    app(ChatbotService::class)->forgetConversation();
    followAsk($this->admin, 'girls kitni hain?');

    expect($this->claude->question(2))->not->toContain(FOLLOWS);

    followAsk($this->admin, 'total number of students?');
    $this->travel(31)->minutes();
    followAsk($this->admin, 'girls kitni hain?');

    expect($this->claude->question(6))->not->toContain(FOLLOWS)
        ->and($this->claude->bodies)->toHaveCount(8);
});

// ------------------------------------------------------------ students in a table

it('reads "his attendance" after a table of one student as that student, in each language', function (string $question) {
    $this->claude->answers(followQuery(
        "SELECT a.name, a.roll_no, a.is_rte FROM ds_attendance a WHERE a.class_id = :class_id AND a.section_id = :section_id AND a.date = :date AND a.status = 'A' LIMIT 100",
        ['class_id' => $this->six->id, 'section_id' => $this->b->id, 'date' => 'today'], 'who was absent in 6 B today', 'en', '{count} students were absent in {class} {section} on {date}.',
    ));

    followAsk($this->admin, 'who was absent in 6 B today?');
    $reply = followAsk($this->admin, $question);

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:student_attendance')
        ->and($reply->text)->toContain('Bela')
        ->and($this->claude->bodies)->toHaveCount(2);
})->with([
    'English' => ['his attendance?'],
    'Hinglish' => ['uski attendance?'],
    'Hindi' => ['उसकी हाजिरी?'],
]);

it('asks which student when the table had several, and re-checks the pick against the scope', function () {
    $this->claude->answers(followQuery(
        "SELECT a.student_id, a.name, a.is_rte FROM ds_attendance a WHERE a.date = :date AND a.status = 'A' ORDER BY a.name LIMIT 100",
        ['date' => 'today'], 'who was absent today', 'en', '{count} students were absent on {date}.',
    ));

    followAsk($this->admin, 'who was absent today?');
    $ask = followAsk($this->admin, 'his attendance?');

    expect($ask->outcome)->toBe(ChatReply::CLARIFY)
        ->and($ask->text)->toBe('The last answer has more than one student. Which one do you mean?')
        ->and(collect($ask->suggestions)->pluck('label')->implode(' '))->toContain('Bela Singh')->toContain('Rahul Sharma')
        ->and(collect($ask->suggestions)->pluck('key')->all())->toContain('intent:student_attendance?student='.$this->bela->id);

    $picked = app(ChatbotService::class)->pick($this->admin, (int) $ask->logId, 'intent:student_attendance?student='.$this->bela->id);
    expect($picked->outcome)->toBe(ChatReply::ANSWERED)->and($picked->text)->toContain('Bela');

    // A teacher of VI A whose chat (somehow) remembers Bela: not theirs.
    session(['chatbot.conversation' => ['query' => ['english' => 'who was absent today', 'slots' => [], 'count' => 1, 'students' => [$this->bela->id], 'sql' => 'SELECT 1'], 'at' => now()->getTimestamp()]]);
    $denied = followAsk($this->teacher, 'her attendance?');

    expect($denied->outcome)->toBe(ChatReply::DENIED)
        ->and($denied->text)->not->toContain('Bela');
});
