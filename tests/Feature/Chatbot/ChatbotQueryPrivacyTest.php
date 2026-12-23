<?php

use App\Models\ChatbotAiCall;
use App\Models\ChatbotSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\Ai\PhraseMaker;
use App\Services\Chatbot\Ai\QueryReply;
use App\Services\Chatbot\AiAnswerer;
use App\Services\Chatbot\Query\QueryRunner;
use App\Support\Chatbot\ChatReply;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Schema;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__.'/fixture.php';

/*
| School data never goes to Claude (chatbot-rag-plan.md §5 wall 5, owner
| 2026-11-28): every data tool - the fixed ones, the module topics and
| query_data - shows its own reply to the person, and Claude reads only how
| it went. Claude is a scripted fake; every request body it was sent is
| searched for the fixture's names and values.
*/

/** A PSR-18 client that answers from a script and keeps every request body. */
final class PrivacyClaude implements ClientInterface
{
    /** @var list<string> raw JSON bodies */
    public array $raw = [];

    /** @var list<array<string, mixed>> */
    public array $bodies = [];

    /** @var list<array<string, mixed>|int> */
    public array $script = [];

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->raw[] = (string) $request->getBody();
        $this->bodies[] = json_decode((string) $request->getBody(), true);
        $next = array_shift($this->script) ?? self::text('(no script left)');

        if (is_int($next)) {
            return new Response($next, ['content-type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']]));
        }

        return new Response(200, ['content-type' => 'application/json'], json_encode($next));
    }

    /** @param  array<string, mixed>  $input */
    public static function tool(string $name, array $input, string $id = 'toolu_1'): array
    {
        return self::message([['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => (object) $input]], 'tool_use');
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
            'usage' => ['input_tokens' => 100, 'output_tokens' => 20, 'cache_read_input_tokens' => 2000, 'cache_creation_input_tokens' => 0],
        ];
    }

    /** Every tool result Claude was sent, joined. */
    public function toolResults(): string
    {
        $out = [];

        foreach ($this->bodies as $body) {
            foreach ($body['messages'] as $m) {
                foreach (is_array($m['content']) ? $m['content'] : [] as $block) {
                    if (($block['type'] ?? null) === 'tool_result') {
                        $out[] = is_string($block['content']) ? $block['content'] : json_encode($block['content']);
                    }
                }
            }
        }

        return implode("\n", array_unique($out));
    }

    /** Every request, as sent. */
    public function everything(): string
    {
        return implode("\n", $this->raw);
    }
}

beforeEach(function () {
    chatbotSchool($this);

    $this->claude = new PrivacyClaude;
    app()->instance(AiAnswerer::class, app()->make(AiAnswerer::class, ['transporter' => $this->claude]));
    app()->instance(PhraseMaker::class, app()->make(PhraseMaker::class, ['transporter' => $this->claude]));

    ChatbotSetting::current()->update([
        'ai_enabled' => true, 'ai_answers' => true, 'provider' => 'claude',
        'api_key' => 'sk-ant-api03-secret-a1b2', 'model' => 'claude-sonnet-5-5', 'daily_limit' => 200,
        'answers_with_queries' => true,
    ]);

    $this->actingAs($this->admin);
});

function privacyAnswer(User $user, string $question, bool $isParent = false): ?array
{
    test()->actingAs($user);

    return app(AiAnswerer::class)->answer($user, $isParent, $question);
}

/** query_data input for "the students of VI A", with the given SQL. */
function studentsQuery(string $sql, string $language = 'hi', array $summary = []): array
{
    return [
        'sql' => $sql,
        'slots' => ['class_id' => test()->six->id, 'section_id' => test()->a->id, 'date' => null, 'month' => null, 'from' => null, 'to' => null, 'gender' => null, 'number' => null],
        'language' => $language,
        'english' => 'list of students in Class VI A',
        'summary' => $summary ?: [
            'en' => '{count} students are in {class} {section}.',
            'hi' => '{class} {section} में {count} विद्यार्थी हैं।',
        ],
        'phrasings' => [
            ['language' => 'en', 'text' => 'students of {class} {section}'],
            ['language' => 'hi-Latn', 'text' => '{class} {section} ke bachche'],
            ['language' => 'hi', 'text' => '{class} {section} के विद्यार्थी'],
        ],
    ];
}

const GOOD_SQL = 'SELECT s.name AS student, s.roll_no, s.is_rte FROM ds_students s WHERE s.class_id = :class_id AND s.section_id = :section_id ORDER BY s.roll_no LIMIT 100';

// ------------------------------------------------------------ fixed tools

it('shows a fixed tool’s answer to the person and tells Claude only that it was shown', function () {
    $this->claude->script = [
        PrivacyClaude::tool('absent_students', ['date' => 'today']),
        PrivacyClaude::text('Here is who is absent today.'),
    ];

    $answer = privacyAnswer($this->admin, 'Who is absent today?');

    expect($this->claude->toolResults())->toStartWith('OK: answer shown to the person (')
        ->and($this->claude->everything())->not->toContain('Rahul')->not->toContain('Sharma')->not->toContain('Bela')->not->toContain('Singh');

    $reply = $answer['reply'];
    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->text)->toStartWith('Here is who is absent today.')
        ->and($reply->text)->toContain('Rahul Sharma')->toContain('Bela Singh')
        ->and($reply->matchedKey)->toBe(AiAnswerer::ANSWER_KEY)
        ->and($answer['calls'])->toBe([['name' => 'absent_students', 'input' => ['date' => 'today']]])
        ->and($answer['readData'])->toBeTrue()
        ->and($answer['query'])->toBeNull();
});

it('gives Claude a found student as an id with class, section and roll - never the name or the record', function () {
    $this->claude->script = [
        PrivacyClaude::tool('find_student', ['name' => 'Rohan']),
        PrivacyClaude::tool('student_details', ['student_id' => $this->rohan->id, 'fields' => ['father', 'mother']], 'toolu_2'),
        PrivacyClaude::text('Here are the parents.'),
    ];

    $answer = privacyAnswer($this->admin, 'Who are the parents of Rohan?');

    expect($this->claude->toolResults())
        ->toContain('student_id '.$this->rohan->id.': class Class VI, section A, roll 2')
        ->toContain('OK: answer shown to the person')
        ->not->toContain('Rohan')->not->toContain('Gupta')
        ->and($this->claude->everything())->not->toContain('Gupta')->not->toContain('Father of Rohan')->not->toContain('Mother of Rohan');

    expect($answer['reply']->text)->toStartWith('Here are the parents.')
        ->and($answer['reply']->text)->toContain('Father of Rohan');
});

it('asks the person to pick when a name matches several students, and tells Claude only that', function () {
    $this->claude->script = [
        PrivacyClaude::tool('find_student', ['name' => 'Rahul']),
        PrivacyClaude::text('Please pick the student below.'),
    ];

    $answer = privacyAnswer($this->admin, 'What is the phone number of Rahul?');

    expect($this->claude->toolResults())->toBe('MORE THAN ONE: the person was asked to pick.')
        ->and($this->claude->everything())->not->toContain('Sharma')->not->toContain('Verma');

    $reply = $answer['reply'];
    expect($reply->outcome)->toBe(ChatReply::CLARIFY)
        ->and($reply->text)->toStartWith('Please pick the student below.')
        ->and(collect($reply->suggestions)->pluck('label')->implode(' '))->toContain('Rahul Sharma')->toContain('Rahul Verma')
        ->and(collect($reply->suggestions)->pluck('key')->all())->toContain('intent:student_info?student='.$this->rahulS->id)
        ->and($answer['calls'])->toBe([]);
});

it('keeps a module topic’s data from Claude too', function () {
    $this->teacher->staff->forceFill(['first_name' => 'Meenakshi', 'middle_name' => null, 'last_name' => 'Iyerwala'])->save();

    $this->claude->script = [
        PrivacyClaude::tool('staff_details', ['name' => 'Meenakshi']),
        PrivacyClaude::text('Here are the details.'),
    ];

    $answer = privacyAnswer($this->admin, 'Details of the teacher Meenakshi');

    expect($this->claude->toolResults())->toMatch('/^(OK: answer shown to the person|NEEDS MORE DETAIL)/')
        ->and($this->claude->everything())->not->toContain('Iyerwala')
        ->and($answer['reply']->text)->toStartWith('Here are the details.');
});

it('tells Claude NOT ALLOWED without the data, and still sends the help guide’s own text', function () {
    $roleId = chatbotRole('helpdesk', ['students.view']);
    $user = chatbotStaffUser($this, $roleId);
    $this->actingAs($user);

    $run = app(AnswerTools::class)->run($user, false, 'absent_students', ['date' => 'today']);
    expect($run['claude'])->toStartWith('NOT ALLOWED')->not->toContain('Rahul');

    $help = app(AnswerTools::class)->run($this->admin, false, 'search_help', ['query' => 'mark attendance']);
    expect($help['claude'])->toBe($help['text'])->and($help['claude'])->not->toStartWith('OK:');
});

it('says in the system prompt to answer in the language of the question, not English only', function () {
    $this->claude->script = [PrivacyClaude::text('Namaste.')];

    privacyAnswer($this->admin, 'aap kya kar sakte ho?');

    $system = $this->claude->bodies[0]['system'][0]['text'];
    expect($system)->toContain('Answer in the language of the question')
        ->not->toContain('English only')
        ->toContain('table headers stay in English');
});

// ------------------------------------------------------------ query_data

it('runs query_data: the rows go to the person as a table, Claude gets only the count and columns', function () {
    $this->claude->script = [
        PrivacyClaude::tool('query_data', studentsQuery(GOOD_SQL)),
        PrivacyClaude::text('यह रही सूची।'),
    ];

    $answer = privacyAnswer($this->admin, 'कक्षा 6 A के विद्यार्थी दिखाओ');

    expect($this->claude->toolResults())->toBe('OK: 3 rows, columns: student, roll_no. The table is shown to the person.')
        ->and($this->claude->everything())->not->toContain('Rahul')->not->toContain('Rohan')->not->toContain('Verma');

    $first = $this->claude->bodies[0];
    expect(collect($first['tools'])->pluck('name')->last())->toBe('query_data')
        ->and($first['system'][0]['text'])->toContain('Datasets you may query with query_data')->toContain('ds_students');

    $reply = $answer['reply'];
    expect($reply->language)->toBe('hi')
        ->and($reply->text)->toBe("यह रही सूची।\n\nClass VI A में 3 विद्यार्थी हैं।")
        ->and($reply->table['columns'])->toBe(['student', 'roll_no', 'is_rte'])
        ->and(array_column($reply->table['rows'], 0))->toBe(['Rahul Sharma', 'Rohan Gupta', 'Rahul Verma'])
        ->and($reply->table['total'])->toBe(3)
        ->and($reply->table['truncated'])->toBeFalse();

    $query = $answer['query'];
    expect($query)->not->toBeNull()
        ->and($query['sql'])->toBe(GOOD_SQL)
        ->and($query['hash'])->toHaveLength(40)
        ->and($query['datasets'])->toBe(['ds_students'])
        ->and($query['language'])->toBe('hi')
        ->and($query['english'])->toBe('list of students in Class VI A')
        ->and($query['slots']['class_id'])->toBe($this->six->id)
        ->and($query['summary'])->toHaveKeys(['en', 'hi'])
        ->and($query['phrasings'])->toHaveCount(3)
        ->and($answer['calls'])->toBe([]);

    $call = ChatbotAiCall::query()->sole();
    expect($call->ok)->toBeTrue();

    if (Schema::hasColumn('chatbot_ai_calls', 'kind')) {
        expect($call->kind)->toBe('query')->and($call->language)->toBe('hi');
    }
});

it('shows the English summary when there is none in the language asked', function () {
    $this->claude->script = [
        PrivacyClaude::tool('query_data', studentsQuery(GOOD_SQL, 'bn', ['en' => '{count} students are in {class} {section}.'])),
        PrivacyClaude::text('এই তালিকা।'),
    ];

    $reply = privacyAnswer($this->admin, 'ষষ্ঠ শ্রেণীর A বিভাগের ছাত্রছাত্রী')['reply'];

    // The reply is in the language asked (Claude's own line); only the
    // summary falls back to English - QueryReply alone says so.
    expect($reply->text)->toBe("এই তালিকা।\n\n3 students are in Class VI A.")
        ->and($reply->language)->toBe('bn');

    $result = app(QueryRunner::class)->run($this->admin, false, GOOD_SQL, ['class_id' => $this->six->id, 'section_id' => $this->a->id]);
    expect(app(QueryReply::class)->build($result, ['en' => '{count} students.'], 'bn', [])->language)->toBe('en');
});

it('sends a refused query’s reason back once, and runs the fixed one', function () {
    $this->claude->script = [
        PrivacyClaude::tool('query_data', studentsQuery('SELECT st.first_name FROM students st LIMIT 10')),
        PrivacyClaude::tool('query_data', studentsQuery(GOOD_SQL), 'toolu_2'),
        PrivacyClaude::text('यह रही सूची।'),
    ];

    $answer = privacyAnswer($this->admin, 'कक्षा 6 A के विद्यार्थी दिखाओ');

    $second = json_encode($this->claude->bodies[1]['messages']);
    expect($this->claude->bodies)->toHaveCount(3)
        ->and($second)->toContain('REFUSED:')->toContain('Fix the SQL once.')
        ->and($this->claude->everything())->not->toContain('Rahul')
        ->and($answer['query']['sql'])->toBe(GOOD_SQL)
        ->and($answer['reply']->table['total'])->toBe(3);
});

it('tells Claude to stop after a second refusal', function () {
    $this->claude->script = [
        PrivacyClaude::tool('query_data', studentsQuery('SELECT st.first_name FROM students st LIMIT 10')),
        PrivacyClaude::tool('query_data', studentsQuery('SELECT u.password FROM users u LIMIT 1'), 'toolu_2'),
        PrivacyClaude::text('I could not find that.'),
    ];

    $answer = privacyAnswer($this->admin, 'show me everything');

    expect(json_encode($this->claude->bodies[2]['messages']))->toContain('Do not use query_data again')
        ->and($answer['query'])->toBeNull()
        ->and($answer['reply']->table)->toBeNull()
        ->and($answer['reply']->text)->toBe('I could not find that.');
});

it('does not offer query_data when the school has it off', function () {
    ChatbotSetting::current()->update(['answers_with_queries' => false]);
    $this->claude->script = [PrivacyClaude::text('Hello.')];

    privacyAnswer($this->admin, 'Hello there');

    expect(collect($this->claude->bodies[0]['tools'])->pluck('name'))->not->toContain('query_data')
        ->and($this->claude->bodies[0]['system'][0]['text'])->not->toContain('Datasets you may query');

    $run = app(AnswerTools::class)->run($this->admin, false, 'query_data', studentsQuery(GOOD_SQL));
    expect($run['ok'])->toBeFalse()->and($run['claude'])->toStartWith('NOT ALLOWED')->and($run['reply'])->toBeNull();
});

it('does not offer query_data to a parent, nor to staff with no dataset', function () {
    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    expect(collect(app(AnswerTools::class)->definitions($parent, true))->pluck('name'))->not->toContain('query_data')
        ->and(app(AnswerTools::class)->run($parent, true, 'query_data', studentsQuery(GOOD_SQL))['ok'])->toBeFalse();

    $nobody = chatbotStaffUser($this, chatbotRole('gate', ['leave.apply']));
    $this->actingAs($nobody);
    expect(collect(app(AnswerTools::class)->definitions($nobody, false))->pluck('name'))->not->toContain('query_data')
        ->and(app(AnswerTools::class)->menuText($nobody, false))->toBe('')
        ->and(app(AnswerTools::class)->run($nobody, false, 'query_data', studentsQuery(GOOD_SQL))['claude'])->toStartWith('NOT ALLOWED');
});

it('keeps the system block the same for two people with the same menu', function () {
    $other = User::factory()->create(['role_id' => $this->admin->role_id]);

    expect(app(AiAnswerer::class)->systemFor($this->admin, false))->toBe(app(AiAnswerer::class)->systemFor($other, false));
});

// ------------------------------------------------------------ QueryReply

it('fills the summary from the slots: names, j M Y dates, F Y months, gender words', function () {
    $result = app(QueryRunner::class)->run($this->admin, false, GOOD_SQL, ['class_id' => $this->six->id, 'section_id' => $this->a->id]);
    expect($result->ok)->toBeTrue();

    $build = fn (array $summaries, string $language, array $slots) => app(QueryReply::class)->build($result, $summaries, $language, $slots);

    expect($build(['en' => '{count} in {class} {section} on {date}, {month}.'], 'en', ['class_id' => $this->six->id, 'section_id' => $this->a->id, 'date' => 'yesterday', 'month' => 'last_month'])->text)
        ->toBe('3 in Class VI A on 8 Sep 2026, August 2026.')
        ->and($build(['en' => '{count} {gender} from {from} to {to}.'], 'hi-Latn', ['gender' => 'F', 'from' => '2026-09-01', 'to' => '2026-09-09'])->text)
        ->toBe('3 girls from 1 Sep 2026 to 9 Sep 2026.')
        ->and($build(['hi-Latn' => '{class} mein {count} {gender}'], 'hi-Latn', ['class_id' => $this->six->id, 'gender' => 'F'])->text)
        ->toBe('Class VI mein 3 ladkiyan')
        // A placeholder with nothing behind it goes.
        ->and($build(['en' => '{count} students in {class} {section}.'], 'en', [])->text)->toBe('3 students in.')
        ->and($build([], 'en', [])->text)->toBe('3 rows.');

    $reply = $build(['en' => '{count} students.'], 'en', []);
    expect($reply->table['rows'][0])->each->toBeString()
        ->and($reply->table['columns'])->toContain('is_rte');
});

// ------------------------------------------------------------ PhraseMaker

it('makes the bot phrases in another language with one call, dropping one that lost its placeholder', function () {
    $this->claude->script = [PrivacyClaude::text(json_encode([
        'denied' => 'यह आपकी भूमिका में नहीं है।',
        'student_not_found' => 'इस नाम का कोई विद्यार्थी नहीं मिला।',
    ], JSON_UNESCAPED_UNICODE))];

    $made = app(PhraseMaker::class)->make('hi', [
        'denied' => 'This is not part of your role.',
        'student_not_found' => 'No student called :name was found.',
    ]);

    expect($made)->toBe(['denied' => 'यह आपकी भूमिका में नहीं है।'])
        ->and($this->claude->bodies)->toHaveCount(1)
        ->and($this->claude->bodies[0]['output_config']['format']['type'])->toBe('json_schema')
        ->and($this->claude->bodies[0]['messages'][0]['content'])->toContain('Language code: hi');

    $call = ChatbotAiCall::query()->sole();
    expect($call->ok)->toBeTrue()->and($call->answer_key)->toBe(PhraseMaker::ANSWER_KEY);

    if (Schema::hasColumn('chatbot_ai_calls', 'kind')) {
        expect($call->kind)->toBe('phrases')->and($call->language)->toBe('hi');
    }
});

it('gives no phrases, without throwing, when Claude fails or is not set up', function () {
    $this->claude->script = [401];
    expect(app(PhraseMaker::class)->make('hi', ['denied' => 'This is not part of your role.']))->toBe([]);

    ChatbotSetting::current()->update(['ai_enabled' => false]);
    expect(app(PhraseMaker::class)->make('hi', ['denied' => 'This is not part of your role.']))->toBe([])
        ->and($this->claude->bodies)->toHaveCount(1);
});
