<?php

use App\Models\ChatbotAiAnswer;
use App\Models\ChatbotAiCall;
use App\Models\ChatbotSetting;
use App\Models\ChatLog;
use App\Models\Role;
use App\Models\StudentAttendance;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\AiAnswerer;
use App\Services\Chatbot\ChatbotService;
use App\Support\Chatbot\ChatReply;
use GuzzleHttp\Psr7\Response;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__.'/fixture.php';

/*
| Claude answers questions itself (AiAnswerer), with tools run as the asker
| (AnswerTools), and keeps 👍 replies per role (AiAnswers). Claude is always
| a scripted fake here - no test calls the real API.
*/

/** A PSR-18 client that answers from a script, one response per request, and keeps every request. */
final class ScriptedClaude implements ClientInterface
{
    /** @var list<array<string, mixed>> */
    public array $bodies = [];

    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<array<string, mixed>|int> a reply body, or an HTTP error status */
    public array $script = [];

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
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

    public static function text(string $text, string $stop = 'end_turn'): array
    {
        return self::message([['type' => 'text', 'text' => $text]], $stop);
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
}

beforeEach(function () {
    chatbotSchool($this);

    $this->claude = new ScriptedClaude;
    app()->instance(AiAnswerer::class, app()->make(AiAnswerer::class, ['transporter' => $this->claude]));

    ChatbotSetting::current()->update([
        'ai_enabled' => true, 'ai_answers' => true, 'provider' => 'claude',
        'api_key' => 'sk-ant-api03-secret-a1b2', 'model' => 'claude-sonnet-5-5', 'daily_limit' => 200,
    ]);
});

function claudeAsk(User $user, string $text): ChatReply
{
    test()->actingAs($user);

    return app(ChatbotService::class)->ask($user, $text);
}

/** The tool results Claude was sent in a request, joined. */
function toolResultsIn(array $body): string
{
    $out = [];

    foreach ($body['messages'] as $m) {
        foreach (is_array($m['content']) ? $m['content'] : [] as $block) {
            if (($block['type'] ?? null) === 'tool_result') {
                $out[] = is_string($block['content']) ? $block['content'] : json_encode($block['content']);
            }
        }
    }

    return implode("\n", $out);
}

it('sends the question to Claude first, runs its tool as the asker, and answers with its words then the tool’s own reply', function () {
    $this->claude->script = [
        ScriptedClaude::tool('absent_students', ['date' => 'today']),
        ScriptedClaude::text('**Absent** today:'),
    ];

    $reply = claudeAsk($this->admin, 'Who is absent today?');

    // Rows never go to Claude (owner, 2026-11-28): Claude reads only that the
    // answer was shown; the names come from the engine's own reply.
    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->text)->toStartWith("Absent today:\n\n")
        ->and($reply->text)->toContain('Rahul Sharma')->toContain('Bela Singh')
        ->and($this->claude->bodies)->toHaveCount(2)
        ->and(toolResultsIn($this->claude->bodies[1]))->toStartWith('OK: answer shown to the person')->not->toContain('Rahul Sharma')->not->toContain('Bela Singh');

    $first = $this->claude->bodies[0];
    expect($first['model'])->toBe('claude-sonnet-5-5')
        ->and($first['output_config'])->toBe(['effort' => 'low'])
        ->and($first['system'][0]['cache_control'])->toBe(['type' => 'ephemeral'])
        ->and($first['system'][0]['text'])->toContain('Class VI (code VI, class_id '.$this->six->id.')')
        ->and($first['messages'][0]['content'])->toContain('Question: Who is absent today?')
        ->and(collect($first['tools'])->pluck('name'))->toContain('absent_students', 'student_count', 'search_help')
        ->not->toContain('my_children_fees');

    $kept = ChatbotAiAnswer::query()->sole();
    expect($kept->status)->toBe(ChatbotAiAnswer::PENDING)
        ->and($kept->tool_calls)->toBe([['name' => 'absent_students', 'input' => ['date' => 'today']]])
        ->and($kept->answer_text)->toBeNull()
        ->and(ChatbotAiCall::query()->sole())->toMatchArray(['ok' => true, 'answer_key' => 'ai:answer', 'input_tokens' => 200]);
});

it('keeps a 👍 reply for the role: the same question is answered again without Claude, fresh from the data', function () {
    $this->claude->script = [
        ScriptedClaude::tool('absent_students', ['date' => 'today']),
        ScriptedClaude::text('Rahul Sharma and Bela Singh are absent.'),
    ];

    $first = claudeAsk($this->admin, 'Who is absent today?');
    app(ChatbotService::class)->feedback($this->admin, $first->logId, true);

    expect(ChatbotAiAnswer::query()->sole()->status)->toBe(ChatbotAiAnswer::APPROVED);

    // Tomorrow Bela is present and Rohan is absent: the kept reply reads tomorrow.
    $this->travelTo(now()->addDay());
    StudentAttendance::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $this->rohan->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'date' => now()->toDateString(), 'status' => 'A',
    ]);

    $again = claudeAsk($this->admin, 'who is absent today');

    expect($this->claude->bodies)->toHaveCount(2)
        ->and($again->outcome)->toBe(ChatReply::ANSWERED)
        ->and($again->text)->toContain('Rohan Gupta')->not->toContain('Bela Singh')
        ->and(ChatbotAiAnswer::query()->sole()->uses_count)->toBe(1);
});

it('offers kept questions while typing - to that role only - and opens them without Claude', function () {
    $this->claude->script = [
        ScriptedClaude::tool('student_count', []),
        ScriptedClaude::text('There are 5 students.'),
    ];

    $first = claudeAsk($this->admin, 'How many students are in the school?');
    app(ChatbotService::class)->feedback($this->admin, $first->logId, true);
    $row = ChatbotAiAnswer::query()->sole();

    $hints = app(ChatbotService::class)->autocomplete($this->admin, 'how many stu');
    expect($hints[0])->toBe(['key' => 'ai:'.$row->id, 'label' => 'How many students are in the school?']);

    // The teacher has another role: not offered, and the key does not open.
    expect(collect(app(ChatbotService::class)->autocomplete($this->teacher, 'how many stu'))->pluck('key'))->not->toContain('ai:'.$row->id);
    $this->actingAs($this->teacher);
    expect(app(ChatbotService::class)->open($this->teacher, 'ai:'.$row->id)->outcome)->toBe(ChatReply::DENIED);

    $this->actingAs($this->admin);
    $opened = app(ChatbotService::class)->open($this->admin, 'ai:'.$row->id);
    expect($opened->outcome)->toBe(ChatReply::ANSWERED)
        ->and($opened->text)->toContain('5')
        ->and($this->claude->bodies)->toHaveCount(2);
});

it('runs a kept reply under the next asker’s own scope', function () {
    // Two teachers on one role: one is class teacher of VI A, the other of nothing.
    $this->claude->script = [
        ScriptedClaude::tool('absent_students', ['date' => 'today']),
        ScriptedClaude::text('Rahul Sharma is absent.'),
    ];

    $first = claudeAsk($this->teacher, 'Who is absent today?');
    app(ChatbotService::class)->feedback($this->teacher, $first->logId, true);

    $other = chatbotStaffUser($this, (int) $this->teacher->role_id);
    $reply = claudeAsk($other, 'Who is absent today?');

    expect($this->claude->bodies)->toHaveCount(2)
        ->and($reply->text)->not->toContain('Rahul Sharma');
});

it('offers only the tools the role may use, and refuses one asked for anyway', function () {
    $roleId = chatbotRole('helpdesk', ['students.view']);
    $user = chatbotStaffUser($this, $roleId);

    $names = collect(app(AnswerTools::class)->definitions($user, false))->pluck('name');
    expect($names)->toContain('student_count', 'find_student', 'student_details', 'search_help')
        ->not->toContain('absent_students', 'section_attendance', 'attendance_report', 'my_children_attendance');

    $this->actingAs($user);
    $run = app(AnswerTools::class)->run($user, false, 'absent_students', ['date' => 'today']);
    expect($run['ok'])->toBeFalse()->and($run['text'])->toContain('NOT ALLOWED')->not->toContain('Rahul');
});

it('never sends an Aadhaar number to Claude', function () {
    $roleId = chatbotRole('records', ['students.view', 'students.all', 'students.view:aadhaar', 'students.view:contact']);
    $user = chatbotStaffUser($this, $roleId);
    $this->actingAs($user);

    $details = collect(app(AnswerTools::class)->definitions($user, false))->firstWhere('name', 'student_details');
    expect($details['inputSchema']['properties']->fields['items']['enum'])->not->toContain('aadhaar');

    $run = app(AnswerTools::class)->run($user, false, 'student_details', ['student_id' => $this->rahulS->id, 'fields' => ['aadhaar', 'father']]);
    expect($run['text'])->toContain('Mahesh Sharma')->not->toContain('234567890123')->not->toContain('2345 6789')->not->toContain('0123')->not->toContain('Aadhaar');
});

it('keeps the text of a reply that read no data, and 👎 drops it', function () {
    $this->claude->script = [
        ScriptedClaude::tool('search_help', ['query' => 'mark attendance']),
        ScriptedClaude::text('Open Attendance, pick the class and tap each absent child.'),
    ];

    $reply = claudeAsk($this->admin, 'How do I mark attendance?');
    $row = ChatbotAiAnswer::query()->sole();

    expect($row->answer_text)->toBe('Open Attendance, pick the class and tap each absent child.')
        ->and($row->tool_calls)->toBeNull();

    app(ChatbotService::class)->feedback($this->admin, $reply->logId, false);
    expect(ChatbotAiAnswer::query()->count())->toBe(0)
        ->and(ChatLog::query()->find($reply->logId)->helpful)->toBeFalse();
});

it('does not keep a reply that only looked a student up', function () {
    $this->claude->script = [
        ScriptedClaude::tool('find_student', ['name' => 'Rahul']),
        ScriptedClaude::text("Which Rahul?\n- Rahul Sharma (VI-A)\n- Rahul Verma (VI-A)"),
    ];

    claudeAsk($this->admin, 'What is the phone number of Rahul?');

    expect(ChatbotAiAnswer::query()->count())->toBe(0);
});

it('falls back to the rules when Claude fails, and records the failed call', function () {
    $this->claude->script = [401];

    $reply = claudeAsk($this->admin, 'Who is absent today?');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:absentees_today')
        ->and($reply->text)->toContain('Rahul Sharma')
        ->and(ChatbotAiCall::query()->sole()->ok)->toBeFalse()
        ->and(ChatbotAiAnswer::query()->count())->toBe(0);
});

it('makes no call with Claude answers switched off, or at the daily limit', function () {
    ChatbotSetting::current()->update(['ai_answers' => false]);
    claudeAsk($this->admin, 'Who is absent today?');

    ChatbotSetting::current()->update(['ai_answers' => true, 'daily_limit' => 0]);
    claudeAsk($this->admin, 'Who is absent today?');

    expect($this->claude->bodies)->toBe([]);
});

it('sends the workspace id when one is set', function () {
    ChatbotSetting::current()->update(['workspace_id' => 'wrkspc_abc123']);
    $this->claude->script = [ScriptedClaude::text('Hello.')];

    claudeAsk($this->admin, 'Hello there, what can you do?');

    expect($this->claude->requests[0]->getHeaderLine('anthropic-workspace-id'))->toBe('wrkspc_abc123');
});

it('gives a parent only the parent tools', function () {
    $parentRole = Role::where('code', 'parent')->first();

    $names = collect(app(AnswerTools::class)->definitions(User::factory()->create(['role_id' => $parentRole->id]), true))->pluck('name');

    expect($names)->not->toContain('absent_students', 'student_count', 'find_student', 'student_details')
        ->toContain('search_help');
});

it('reads a key saved under another APP_KEY as no key, and a new key replaces it', function () {
    $setting = ChatbotSetting::current();
    DB::table('chatbot_settings')->where('id', $setting->id)->update([
        'api_key' => (new Encrypter(random_bytes(32), 'aes-256-cbc'))->encrypt('sk-ant-other-site'),
    ]);

    $fresh = ChatbotSetting::current();
    expect($fresh->hasKey())->toBeFalse()
        ->and($fresh->maskedKey())->toBeNull()
        ->and($fresh->answersWithAi())->toBeFalse();

    $fresh->update(['api_key' => 'sk-ant-api03-new-key-z9z9']);
    expect(ChatbotSetting::current()->maskedKey())->toBe('sk-ant-…z9z9');
});
