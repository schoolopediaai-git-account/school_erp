<?php

use App\Jobs\LearnChatbotQuestion;
use App\Models\ChatbotAiCall;
use App\Models\ChatbotSetting;
use App\Models\ChatLog;
use App\Models\KbQuestion;
use App\Models\KbSynonym;
use App\Models\User;
use App\Services\Chatbot\Ai\ClassifierDriver;
use App\Services\Chatbot\Ai\ClaudeDriver;
use App\Services\Chatbot\Ai\DriverRequest;
use App\Services\Chatbot\Ai\DriverResult;
use App\Services\Chatbot\Ai\JsonReply;
use App\Services\Chatbot\Ai\OpenRouterDriver;
use App\Services\Chatbot\AiTrainer;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\KnowledgePack;
use App\Services\Chatbot\Normalizer;
use App\Services\Chatbot\TrainingService;
use App\Support\Chatbot\ChatReply;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__.'/fixture.php';

/*
| AI-assisted learning (AiTrainer), its two drivers, and knowledge packs.
| The provider is always a fake here - no test ever calls a real API.
*/

/** A ClassifierDriver that answers from a script and remembers every request. */
final class FakeAiDriver implements ClassifierDriver
{
    /** @var list<DriverRequest> */
    public array $requests = [];

    /** @var array<string, mixed>|DriverResult|null */
    public mixed $next = null;

    public function classify(DriverRequest $request): DriverResult
    {
        $this->requests[] = $request;

        if ($this->next instanceof DriverResult) {
            return $this->next;
        }

        return new DriverResult(true, $this->next, null, $request->model, 1200, 40, 1000, 0);
    }

    /** @param  list<array{word: string, canonical: string}>  $synonyms */
    public function answers(?string $key, float $confidence = 0.9, array $synonyms = [], string $language = 'en'): void
    {
        $this->next = ['answer_key' => $key, 'confidence' => $confidence, 'language' => $language, 'synonyms' => $synonyms];
    }
}

const REPORT_KEY = 'help:attendance-reports#see-one-sections-month';

beforeEach(function () {
    chatbotSchool($this);

    // Fixed staff names: the name filter must not depend on what Faker drew.
    DB::table('staff')->update(['first_name' => 'Suresh', 'middle_name' => null, 'last_name' => 'Kumar']);

    $this->claude = new FakeAiDriver;
    $this->openrouter = new FakeAiDriver;
    app()->instance(ClaudeDriver::class, $this->claude);
    app()->instance(OpenRouterDriver::class, $this->openrouter);

    ChatbotSetting::current()->update(['ai_enabled' => true, 'api_key' => 'sk-ant-api03-secret-a1b2', 'daily_limit' => 200]);

    // "calendar colour" shares a weak word or two with the help docs: a "Did
    // you mean" list at the default low threshold (0.2), a miss at 0.3 -
    // which is what these tests need, to reach the AI.
    config(['chatbot.thresholds.low' => 0.3]);
});

function aiAsk(User $user, string $text): ChatReply
{
    test()->actingAs($user);

    return app(ChatbotService::class)->ask($user, $text);
}

// ------------------------------------------------------------ learning

it('asks Claude when the rules cannot answer, answers through the key, and learns it', function () {
    $this->claude->answers(REPORT_KEY, 0.92);

    $reply = aiAsk($this->admin, 'calendar colour');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe(REPORT_KEY)
        ->and($this->claude->requests)->toHaveCount(1);

    $row = KbQuestion::sole();
    expect($row->status)->toBe(KbQuestion::APPROVED)
        ->and($row->source)->toBe(KbQuestion::SOURCE_CLAUDE)
        ->and($row->normalized)->toBe('calendar colour')
        ->and($row->answer_key)->toBe(REPORT_KEY);

    $call = ChatbotAiCall::sole();
    expect($call->ok)->toBeTrue()
        ->and($call->shape)->toBe('calendar colour')
        ->and($call->answer_key)->toBe(REPORT_KEY)
        ->and((float) $call->confidence)->toBe(0.92)
        ->and($call->input_tokens)->toBe(1200)
        ->and($call->cache_read_tokens)->toBe(1000);

    // The next identical question is answered from what was learned: no call.
    $again = aiAsk($this->admin, 'calendar colour?');
    expect($again->outcome)->toBe(ChatReply::ANSWERED)
        ->and($again->matchedKey)->toBe(REPORT_KEY)
        ->and($this->claude->requests)->toHaveCount(1);
});

it('keeps ONE row when a question the AI taught is later answered for sure, and counts each asker once', function () {
    $this->claude->answers(REPORT_KEY, 0.92);
    $other = User::factory()->create(['role_id' => $this->admin->role_id]);

    aiAsk($this->admin, 'Rahul calendar colour');
    aiAsk($this->admin, 'Bela calendar colour');
    aiAsk($other, 'Rohan calendar colour');
    aiAsk($other, 'Rohan calendar colour');

    $row = KbQuestion::sole();
    expect($row->normalized)->toBe('{student} calendar colour')
        ->and($row->source)->toBe(KbQuestion::SOURCE_CLAUDE)
        ->and($row->confirm_count)->toBe(2)
        ->and(strtolower($row->text))->not->toContain('rahul')
        ->and($this->claude->requests)->toHaveCount(1);

    // 👎 from both: nobody vouches any more - rejected, and it stays so.
    foreach ([$this->admin, $other] as $user) {
        $log = ChatLog::query()->where('user_id', $user->id)->latest('id')->first();
        app(ChatbotService::class)->feedback($user, $log->id, false);
    }

    expect($row->fresh()->status)->toBe(KbQuestion::REJECTED);
    aiAsk($this->admin, 'Bela calendar colour');
    expect($row->fresh()->status)->toBe(KbQuestion::REJECTED)
        ->and(KbQuestion::count())->toBe(1);
});

it('learns after the reply on a real queue: the asker is told it is being learned, the job does the call', function () {
    Queue::fake();
    $this->claude->answers(REPORT_KEY, 0.92);

    $reply = aiAsk($this->admin, 'calendar colour');

    // Nothing called while the person waited; the job carries the question.
    expect($reply->outcome)->toBe(ChatReply::UNANSWERED)
        ->and($reply->text)->toContain('learning it now')
        ->and($this->claude->requests)->toHaveCount(0);
    Queue::assertPushed(LearnChatbotQuestion::class, fn (LearnChatbotQuestion $job) => $job->text === 'calendar colour' && $job->language === 'en');

    // The worker runs it; the next asking is answered without another call.
    app()->call([new LearnChatbotQuestion($this->admin->id, 'calendar colour', 'en'), 'handle']);
    expect(aiAsk($this->admin, 'calendar colour')->matchedKey)->toBe(REPORT_KEY)
        ->and($this->claude->requests)->toHaveCount(1);
});

it('sends a frozen, cached catalogue and only the question in the user turn', function () {
    $this->claude->answers(null, 0.0);

    aiAsk($this->admin, 'calendar colour');
    aiAsk($this->admin, 'zebra stripes');

    [$first, $second] = $this->claude->requests;

    expect($first->system)->toBe($second->system)
        ->and($first->cacheSystem)->toBeTrue()
        ->and($first->system)->toContain(REPORT_KEY, 'intent:absentees_today', 'menu:students.index')
        ->and($first->system)->not->toContain('Test School', '2026')
        ->and($first->user)->toBe('Question: calendar colour')
        ->and($first->model)->toBe('claude-opus-5-5')
        ->and($first->apiKey)->toBe('sk-ant-api03-secret-a1b2')
        ->and($first->maxTokens)->toBe(1024)
        ->and($first->schema['additionalProperties'])->toBeFalse();
});

it('ignores a low-confidence answer: the reply stands and nothing is learned', function () {
    $this->claude->answers(REPORT_KEY, 0.5);

    $reply = aiAsk($this->admin, 'calendar colour');

    expect($reply->outcome)->toBe(ChatReply::UNANSWERED)
        ->and(KbQuestion::count())->toBe(0)
        ->and(ChatbotAiCall::sole()->answer_key)->toBe(REPORT_KEY);
});

it('ignores an answer key this install does not have', function () {
    $this->claude->answers('help:no-such-doc#nothing', 0.99);

    $reply = aiAsk($this->admin, 'calendar colour');

    expect($reply->outcome)->toBe(ChatReply::UNANSWERED)
        ->and(KbQuestion::count())->toBe(0)
        ->and(ChatbotAiCall::sole())
        ->answer_key->toBeNull()
        ->error->toBe('Unknown answer key.');
});

it('says "not in your role" to someone without the answer, and keeps the learning', function () {
    // The shipped teacher role has no attendance report.
    $this->claude->answers(REPORT_KEY, 0.9);

    $reply = aiAsk($this->teacher, 'calendar colour');

    expect($reply->outcome)->toBe(ChatReply::DENIED)
        ->and($reply->matchedKey)->toBe(REPORT_KEY)
        ->and(KbQuestion::sole()->status)->toBe(KbQuestion::APPROVED);

    // The admin now gets it at once - without another call.
    expect(aiAsk($this->admin, 'calendar colour')->matchedKey)->toBe(REPORT_KEY)
        ->and($this->claude->requests)->toHaveCount(1);

    // And the teacher asking again does not cost a call either.
    aiAsk($this->teacher, 'calendar colour');
    expect($this->claude->requests)->toHaveCount(1);
});

it('never calls Claude for an answered, clarify or denied question', function () {
    $this->claude->answers(REPORT_KEY, 0.9);

    expect(aiAsk($this->teacher, 'who is absent today')->outcome)->toBe(ChatReply::ANSWERED)
        ->and(aiAsk($this->teacher, 'attendance of Rahul')->outcome)->toBe(ChatReply::CLARIFY)
        ->and(aiAsk($this->teacher, 'attendance report this month')->outcome)->toBe(ChatReply::DENIED)
        ->and(aiAsk($this->admin, 'how do I add a new student')->outcome)->toBe(ChatReply::ANSWERED)
        ->and($this->claude->requests)->toBe([]);
});

it('never sends a Hindi or Hinglish question to the AI, nor learns from it', function () {
    Queue::fake();
    $this->claude->answers(REPORT_KEY, 0.95);

    foreach (['calendar ka colour kya hai', 'कैलेंडर का रंग'] as $question) {
        $reply = aiAsk($this->admin, $question);

        expect($reply->outcome)->toBe(ChatReply::CLARIFY, $question)
            ->and($reply->matchedKey)->toBe('english_only', $question);
    }

    Queue::assertNotPushed(LearnChatbotQuestion::class);
    expect($this->claude->requests)->toBe([])
        ->and(KbQuestion::count())->toBe(0)
        ->and(ChatbotAiCall::count())->toBe(0)
        ->and(ChatLog::query()->where('matched_key', 'english_only')->count())->toBe(2);
});

it('stops at the daily limit', function () {
    ChatbotSetting::current()->update(['daily_limit' => 2]);
    $this->claude->answers(null, 0.0);

    foreach (['calendar colour', 'zebra stripes', 'quokka xylophone', 'guava tree'] as $question) {
        expect(aiAsk($this->admin, $question)->outcome)->toBe(ChatReply::UNANSWERED);
    }

    expect($this->claude->requests)->toHaveCount(2)
        ->and(app(AiTrainer::class)->usageToday())->toBe(['calls' => 2, 'input_tokens' => 2400, 'output_tokens' => 80, 'limit' => 2]);

    // A new day, a new allowance (the day is India's).
    $this->travelTo(now()->addDay());
    aiAsk($this->admin, 'guava tree');
    expect($this->claude->requests)->toHaveCount(3);
});

it('does not send the same shape twice within the negative-cache window', function () {
    $this->claude->answers(null, 0.0);

    aiAsk($this->admin, 'calendar colour');
    aiAsk($this->teacher, 'Calendar colour!');
    expect($this->claude->requests)->toHaveCount(1);

    $this->travelTo(now()->addDays(31));
    aiAsk($this->admin, 'calendar colour');
    expect($this->claude->requests)->toHaveCount(2);
});

it('makes no call with AI switched off or no key', function () {
    ChatbotSetting::current()->update(['ai_enabled' => false]);
    aiAsk($this->admin, 'calendar colour');

    ChatbotSetting::current()->update(['ai_enabled' => true, 'api_key' => null]);
    aiAsk($this->admin, 'zebra stripes');

    expect($this->claude->requests)->toBe([])
        ->and(ChatbotAiCall::count())->toBe(0);
});

it('never lets a name or a long number reach Claude', function () {
    $this->claude->answers(null, 0.0);

    aiAsk($this->admin, 'Rahul Sharma calendar colour');
    aiAsk($this->admin, 'Rahool 9876543210 zebra');

    [$first, $second] = $this->claude->requests;

    expect($first->user)->toBe('Question: [name] [name] calendar colour')
        ->and($second->user)->toContain('[name]', '[number]')
        ->and(strtolower($first->user.$second->user))->not->toContain('rahul', 'sharma', 'rahool', '9876543210')
        ->and(ChatbotAiCall::query()->pluck('shape')->implode(' '))->not->toContain('rahul', 'sharma', '9876543210');
});

it('learns a name-hidden shape that later questions about other children match', function () {
    $this->claude->answers(REPORT_KEY, 0.9);

    aiAsk($this->admin, 'Rahul calendar colour');
    expect(KbQuestion::sole()->normalized)->toBe('{student} calendar colour');

    $reply = aiAsk($this->admin, 'Bela calendar colour');
    expect($reply->matchedKey)->toBe(REPORT_KEY)
        ->and($this->claude->requests)->toHaveCount(1);
});

it('keeps only safe synonyms', function () {
    $this->claude->answers(null, 0.0, [
        ['word' => 'calendar', 'canonical' => 'attendance'],   // kept
        ['word' => 'today', 'canonical' => 'attendance'],      // already a word the bot knows
        ['word' => 'colour', 'canonical' => 'rainbow'],        // not a canonical word
        ['word' => 'rahul', 'canonical' => 'student'],         // a name
        ['word' => 'zebra', 'canonical' => 'attendance'],      // not in the question
        ['word' => 'two words', 'canonical' => 'attendance'],  // not one word
    ]);

    aiAsk($this->admin, 'Rahul today calendar colour');

    $synonym = KbSynonym::sole();
    expect($synonym->word)->toBe('calendar')
        ->and($synonym->canonical)->toBe('attendance')
        ->and($synonym->source)->toBe(KbQuestion::SOURCE_CLAUDE)
        ->and(app(Normalizer::class)->isKnownWord('calendar'))->toBeTrue();
});

it('keeps both shapes when a learned synonym changes the question’s shape', function () {
    $this->claude->answers(REPORT_KEY, 0.9, [['word' => 'calendar', 'canonical' => 'attendance']]);

    aiAsk($this->admin, 'calendar colour');

    expect(KbQuestion::query()->orderBy('id')->pluck('normalized')->all())->toBe(['calendar colour', 'attendance colour'])
        ->and(aiAsk($this->admin, 'calendar colour')->matchedKey)->toBe(REPORT_KEY)
        ->and($this->claude->requests)->toHaveCount(1);
});

it('falls back quietly when the call fails, and tries again next time', function () {
    $this->claude->next = DriverResult::failed('The API key was refused.');

    expect(aiAsk($this->admin, 'calendar colour')->outcome)->toBe(ChatReply::UNANSWERED);

    expect(ChatbotAiCall::sole())->ok->toBeFalse()->error->toBe('The API key was refused.');

    $this->claude->answers(REPORT_KEY, 0.9);
    expect(aiAsk($this->admin, 'calendar colour')->matchedKey)->toBe(REPORT_KEY);
});

it('treats a refusal, a cut-off or a reply of the wrong shape as no answer', function () {
    $this->claude->next = new DriverResult(true, null, 'Claude declined the question.');
    expect(aiAsk($this->admin, 'calendar colour')->outcome)->toBe(ChatReply::UNANSWERED);

    $this->claude->next = new DriverResult(true, null, 'The answer was cut short (max_tokens).');
    expect(aiAsk($this->admin, 'zebra stripes')->outcome)->toBe(ChatReply::UNANSWERED);

    $this->claude->next = ['answer' => REPORT_KEY, 'sure' => 'yes'];
    expect(aiAsk($this->admin, 'quokka xylophone')->outcome)->toBe(ChatReply::UNANSWERED);

    $this->claude->next = ['answer_key' => ['nested'], 'confidence' => 0.9, 'language' => 'en', 'synonyms' => []];
    expect(aiAsk($this->admin, 'guava tree')->outcome)->toBe(ChatReply::UNANSWERED);

    expect(KbQuestion::count())->toBe(0)
        ->and(ChatbotAiCall::query()->orderBy('id')->pluck('error')->all())
        ->toBe(['Claude declined the question.', 'The answer was cut short (max_tokens).', 'The answer could not be read.', 'The answer could not be read.'])
        ->and(ChatbotAiCall::query()->where('ok', false)->count())->toBe(0);
});

it('does not overrule a pairing the school rejected', function () {
    KbQuestion::create(['answer_key' => REPORT_KEY, 'text' => 'calendar colour', 'normalized' => 'calendar colour', 'language' => 'en', 'status' => KbQuestion::REJECTED]);
    $this->claude->answers(REPORT_KEY, 0.95);

    expect(aiAsk($this->admin, 'calendar colour')->outcome)->toBe(ChatReply::UNANSWERED)
        ->and(KbQuestion::sole()->status)->toBe(KbQuestion::REJECTED);
});

it('tests the key with one small logged call', function () {
    $this->actingAs($this->admin);
    $this->claude->next = null;

    expect(app(AiTrainer::class)->test())->toBe(['ok' => true, 'message' => 'Connected. claude-opus-5-5 answered.']);
    expect(ChatbotAiCall::sole())->shape->toBe(AiTrainer::TEST_SHAPE)->user_id->toBe($this->admin->id);
    expect($this->claude->requests[0]->cacheSystem)->toBeFalse()
        ->and($this->claude->requests[0]->schema)->toBeNull();

    $this->claude->next = DriverResult::failed('The model was not found. Check the model name.');
    expect(app(AiTrainer::class)->test())->toBe(['ok' => false, 'message' => 'The model was not found. Check the model name.']);

    ChatbotSetting::current()->update(['api_key' => null]);
    expect(app(AiTrainer::class)->test()['ok'])->toBeFalse()
        ->and($this->claude->requests)->toHaveCount(2);
});

// ------------------------------------------------------------ settings

it('keeps the key encrypted at rest, masked on screen and out of serialisation', function () {
    $settings = ChatbotSetting::current();

    expect(DB::table('chatbot_settings')->where('id', $settings->id)->value('api_key'))
        ->not->toBe('sk-ant-api03-secret-a1b2')
        ->not->toContain('secret')
        ->and($settings->fresh()->api_key)->toBe('sk-ant-api03-secret-a1b2')
        ->and($settings->maskedKey())->toBe('sk-ant-…a1b2')
        ->and($settings->hasKey())->toBeTrue()
        ->and($settings->toArray())->not->toHaveKey('api_key')
        ->and($settings->toJson())->not->toContain('secret');

    expect(ChatbotSetting::current()->id)->toBe($settings->id)
        ->and(ChatbotSetting::count())->toBe(1);

    $settings->update(['api_key' => null]);
    expect($settings->maskedKey())->toBeNull()->and($settings->hasKey())->toBeFalse();
});

it('defaults to off, the default model and 200 calls a day', function () {
    ChatbotSetting::query()->delete();

    expect(ChatbotSetting::current())
        ->ai_enabled->toBeFalse()
        ->model->toBe('claude-opus-5-5')
        ->daily_limit->toBe(200)
        ->hasKey()->toBeFalse();
});

// ------------------------------------------------------------ knowledge packs

it('exports approved learning with no personal data', function () {
    $this->claude->answers(REPORT_KEY, 0.9, [['word' => 'calendar', 'canonical' => 'attendance']]);
    aiAsk($this->admin, 'Rahul calendar colour');

    // Learned from people before Claude: its shape still holds a typed name.
    KbQuestion::create(['answer_key' => 'intent:absentees_today', 'text' => 'chirag gayab', 'normalized' => 'chirag gayab', 'language' => 'hi', 'status' => KbQuestion::APPROVED, 'created_by' => $this->admin->id]);
    KbQuestion::create(['answer_key' => REPORT_KEY, 'text' => 'pending one', 'normalized' => 'pending one', 'language' => 'en', 'status' => KbQuestion::PENDING]);

    $pack = app(KnowledgePack::class)->export();
    $json = json_encode($pack);

    expect($pack['format'])->toBe('school-erp-chatbot-pack')
        ->and($pack['version'])->toBe(1)
        ->and(array_column($pack['questions'], 'shape'))->toEqualCanonicalizing(['{student} calendar colour', '{student} attendance colour', '{student} gayab'])
        ->and($pack['synonyms'])->toBe([['word' => 'calendar', 'canonical' => 'attendance', 'source' => 'claude']])
        ->and(strtolower($json))->not->toContain('rahul', 'chirag', 'test school', 'pending one', 'created_by', 'user_id', 'school_id');
});

it('imports a pack: skips unknown answers, respects rejections, and is idempotent', function () {
    KbQuestion::create(['answer_key' => REPORT_KEY, 'text' => 'x', 'normalized' => 'rejected here', 'language' => 'en', 'status' => KbQuestion::REJECTED]);
    KbQuestion::create(['answer_key' => REPORT_KEY, 'text' => 'x', 'normalized' => 'waiting here', 'language' => 'en', 'status' => KbQuestion::PENDING]);

    $pack = [
        'format' => 'school-erp-chatbot-pack', 'version' => 1, 'exported_at' => '2026-10-05T10:00:00+00:00', 'app_version' => null,
        'questions' => [
            ['shape' => 'calendar colour', 'answer_key' => REPORT_KEY, 'language' => 'en', 'source' => 'claude'],
            ['shape' => '{student} gayab', 'answer_key' => 'intent:absentees_today', 'language' => 'hi', 'source' => 'people'],
            ['shape' => 'fee receipt reprint', 'answer_key' => 'help:fees#reprint-a-receipt-that-does-not-exist', 'language' => 'en', 'source' => 'claude'],
            ['shape' => 'rejected here', 'answer_key' => REPORT_KEY, 'language' => 'en', 'source' => 'claude'],
            ['shape' => 'waiting here', 'answer_key' => REPORT_KEY, 'language' => 'en', 'source' => 'claude'],
            'garbage',
        ],
        'synonyms' => [
            ['word' => 'nadarad', 'canonical' => 'absent', 'source' => 'claude'],
            ['word' => 'aaj', 'canonical' => 'absent', 'source' => 'claude'],      // already known
            ['word' => 'rokad', 'canonical' => 'nonsense', 'source' => 'claude'],  // no such canonical
        ],
    ];

    $first = app(KnowledgePack::class)->import($pack, $this->admin);
    expect($first)->toBe(['added' => 2, 'updated' => 1, 'skipped' => 3, 'synonyms' => 1]);

    expect(KbQuestion::query()->where('normalized', 'calendar colour')->sole())
        ->status->toBe(KbQuestion::APPROVED)->source->toBe(KbQuestion::SOURCE_PACK)
        ->and(KbQuestion::query()->where('normalized', 'rejected here')->value('status'))->toBe(KbQuestion::REJECTED)
        ->and(KbSynonym::sole())->word->toBe('nadarad')->source->toBe(KbQuestion::SOURCE_PACK);

    $second = app(KnowledgePack::class)->import($pack, $this->admin);
    expect($second)->toBe(['added' => 0, 'updated' => 0, 'skipped' => 6, 'synonyms' => 0])
        ->and(KbQuestion::count())->toBe(4);

    // What came in answers at once, without Claude - for any child's name.
    ChatbotSetting::current()->update(['ai_enabled' => false]);
    expect(aiAsk($this->admin, 'calendar colour')->matchedKey)->toBe(REPORT_KEY)
        ->and(aiAsk($this->teacher, 'Chirag gayab')->matchedKey)->toBe('intent:absentees_today');
});

it('refuses a file that is not a pack, or from a newer version', function () {
    $pack = app(KnowledgePack::class);

    expect(fn () => $pack->import(['format' => 'something-else', 'version' => 1], $this->admin))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $pack->import(['format' => 'school-erp-chatbot-pack', 'version' => 2], $this->admin))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $pack->import(['format' => 'school-erp-chatbot-pack', 'version' => 1, 'questions' => 'x'], $this->admin))->toThrow(InvalidArgumentException::class);
});

it('lists pending paraphrases with their source', function () {
    KbQuestion::create(['answer_key' => REPORT_KEY, 'text' => 'x', 'normalized' => 'waiting here', 'language' => 'en', 'status' => KbQuestion::PENDING]);

    expect(app(TrainingService::class)->pendingQuestions()->sole()->source)->toBe('people');
});

// ------------------------------------------------------------ the wire

it('Claude driver: low effort, a cached system block and the JSON schema - no effort to Haiku', function () {
    $transport = new class implements ClientInterface
    {
        /** @var list<array<string, mixed>> */
        public array $bodies = [];

        public int $status = 200;

        public string $stopReason = 'end_turn';

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->bodies[] = json_decode((string) $request->getBody(), true);

            if ($this->status !== 200) {
                return new Response($this->status, ['content-type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']]));
            }

            return new Response(200, ['content-type' => 'application/json'], json_encode([
                'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
                'content' => [['type' => 'text', 'text' => '{"answer_key":null,"confidence":0,"language":"en","synonyms":[]}']],
                'stop_reason' => $this->stopReason, 'stop_sequence' => null,
                'usage' => ['input_tokens' => 12, 'output_tokens' => 9, 'cache_read_input_tokens' => 3000, 'cache_creation_input_tokens' => 0],
            ]));
        }
    };

    $driver = new ClaudeDriver($transport);
    $request = fn (string $model) => new DriverRequest('sk-ant-test', $model, 'SYSTEM', 'Question: x', ['type' => 'object'], 1024);

    $result = $driver->classify($request('claude-opus-5-5'));
    $body = $transport->bodies[0];

    expect((array) $result)->toMatchArray(['reached' => true, 'error' => null, 'inputTokens' => 12, 'cacheReadTokens' => 3000])
        ->and($result->json)->toBe(['answer_key' => null, 'confidence' => 0, 'language' => 'en', 'synonyms' => []])
        ->and($body['model'])->toBe('claude-opus-5-5')
        ->and($body['max_tokens'])->toBe(1024)
        ->and($body['system'])->toBe([['type' => 'text', 'text' => 'SYSTEM', 'cache_control' => ['type' => 'ephemeral']]])
        ->and($body['messages'])->toBe([['role' => 'user', 'content' => 'Question: x']])
        ->and($body['output_config'])->toBe(['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => ['type' => 'object']]])
        ->and($body)->not->toHaveKey('thinking');

    $driver->classify($request('claude-haiku-4-5'));
    expect($transport->bodies[1]['output_config'])->not->toHaveKey('effort');

    $transport->stopReason = 'refusal';
    expect((array) $driver->classify($request('claude-opus-5-5')))->toMatchArray(['reached' => true, 'json' => null, 'error' => 'Claude declined the question.']);

    $transport->status = 401;
    expect((array) $driver->classify($request('claude-opus-5-5')))->toMatchArray(['reached' => false, 'json' => null, 'error' => 'The API key was refused.']);
});

// ------------------------------------------------------------ OpenRouter

function openRouterReply(?string $content, array $extra = []): array
{
    return array_merge([
        'id' => 'gen-1', 'model' => 'meta-llama/llama-3.3-70b-instruct:free',
        'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $content]]],
        'usage' => ['prompt_tokens' => 2100, 'completion_tokens' => 30, 'total_tokens' => 2130],
    ], $extra);
}

it('OpenRouter driver: reads the free daily allowance, and a 429 stops calls until its reset', function () {
    $reset = (time() + 2 * 3600) * 1000;

    Http::fake([
        'openrouter.ai/api/v1/key' => Http::response(['data' => ['is_free_tier' => true, 'free_model_daily_requests' => ['used' => 10, 'limit' => 50, 'remaining' => 40]]]),
        'openrouter.ai/api/v1/chat/completions' => Http::response(['error' => ['code' => 429, 'message' => 'Rate limit exceeded: free-models-per-day']], 429, ['X-RateLimit-Reset' => (string) $reset]),
    ]);

    $driver = new OpenRouterDriver;
    $quota = $driver->quota('sk-or-v1-secret-9z9z');

    // No reset time known yet: the allowance comes back at the next 05:30 on the school's clock.
    $turn = now()->setTime(5, 30);
    $nextTurn = $turn->greaterThan(now()) ? $turn : $turn->addDay();

    expect($quota)->toMatchArray(['used' => 10, 'limit' => 50, 'remaining' => 40, 'freeTier' => true, 'reached' => false, 'resetKnown' => false])
        ->and($quota['resetAt'])->toBe($nextTurn->getTimestamp());

    // A 429 with OpenRouter's reset time: remembered, exact.
    $driver->classify(new DriverRequest('sk-or-v1-secret-9z9z', 'x:free', 'SYSTEM', 'Question: x', ['type' => 'object'], 1024));
    expect(OpenRouterDriver::limitResetAt())->toBe(intdiv($reset, 1000))
        ->and($driver->quota('sk-or-v1-secret-9z9z'))->toMatchArray(['reached' => true, 'resetKnown' => true, 'resetAt' => intdiv($reset, 1000)]);
});

it('makes no OpenRouter call while its daily limit is used up', function () {
    ChatbotSetting::current()->update(['provider' => 'openrouter', 'openrouter_api_key' => 'sk-or-v1-x', 'openrouter_model' => 'x:free', 'ai_enabled' => true]);
    Cache::put(OpenRouterDriver::RESET_CACHE, time() + 600, 600);
    $this->openrouter->answers(REPORT_KEY, 0.95);

    aiAsk($this->admin, 'calendar colour');

    expect($this->openrouter->requests)->toHaveCount(0)
        ->and(ChatbotAiCall::count())->toBe(0);
});

it('OpenRouter driver: sends the key, attribution headers and a JSON request; reads fenced or plain JSON', function () {
    config(['app.url' => 'https://school.example.test', 'app.name' => 'School ERP']);
    $answer = '{"answer_key":"'.REPORT_KEY.'","confidence":0.8,"language":"hi","synonyms":[]}';

    Http::fake(['openrouter.ai/*' => Http::sequence()
        ->push(openRouterReply("Sure! Here it is:\n```json\n".$answer."\n```"))
        ->push(openRouterReply($answer))
        ->push(openRouterReply('I think it is the attendance report.'))
        ->push(openRouterReply(null))
        // Empty content, the JSON at the end of the reasoning (seen live).
        ->push(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => '', 'reasoning' => 'The user asks for a report. '.$answer]]]])
        // Prose with braces in the reasoning is not taken.
        ->push(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => '', 'reasoning' => 'Maybe {"x": 1} fits.']]]]),
    ]);

    $driver = new OpenRouterDriver;
    $request = new DriverRequest('sk-or-v1-secret-9z9z', 'meta-llama/llama-3.3-70b-instruct:free', 'SYSTEM', 'Question: x', ['type' => 'object'], 1024);

    $fenced = $driver->classify($request);
    expect((array) $fenced)->toMatchArray([
        'reached' => true, 'error' => null, 'inputTokens' => 2100, 'outputTokens' => 30, 'cacheReadTokens' => 0,
        'model' => 'meta-llama/llama-3.3-70b-instruct:free',
        'json' => ['answer_key' => REPORT_KEY, 'confidence' => 0.8, 'language' => 'hi', 'synonyms' => []],
    ]);

    expect($driver->classify($request)->json['answer_key'])->toBe(REPORT_KEY);
    // Unreadable is not "reached": asked again next time, not cached as unknown.
    expect((array) $driver->classify($request))->toMatchArray(['reached' => false, 'json' => null, 'error' => 'The answer could not be read.']);
    expect((array) $driver->classify($request))->toMatchArray(['reached' => false, 'json' => null, 'error' => 'The model sent no answer.']);
    expect($driver->classify($request)->json['answer_key'] ?? null)->toBe(REPORT_KEY);
    expect((array) $driver->classify($request))->toMatchArray(['reached' => false, 'json' => null]);

    Http::assertSent(function (HttpRequest $sent) {
        $body = $sent->data();

        return $sent->url() === 'https://openrouter.ai/api/v1/chat/completions'
            && $sent->method() === 'POST'
            && $sent->hasHeader('Authorization', 'Bearer sk-or-v1-secret-9z9z')
            && $sent->hasHeader('HTTP-Referer', 'https://school.example.test')
            && $sent->hasHeader('X-Title', 'School ERP')
            && $body['model'] === 'meta-llama/llama-3.3-70b-instruct:free'
            && $body['temperature'] === 0
            && $body['max_tokens'] === OpenRouterDriver::MIN_TOKENS && $body['reasoning'] === ['effort' => 'low']
            && $body['response_format'] === ['type' => 'json_object']
            && $body['messages'][0]['role'] === 'system' && str_starts_with($body['messages'][0]['content'], 'SYSTEM')
            && $body['messages'][1] === ['role' => 'user', 'content' => 'Question: x'];
    });
    Http::assertSentCount(6);
});

it('OpenRouter driver: maps refusals of the call to short messages and never throws', function (int $status, string $message) {
    Http::fake(['openrouter.ai/*' => Http::response(['error' => ['code' => $status, 'message' => 'nope']], $status)]);

    $result = (new OpenRouterDriver)->classify(new DriverRequest('sk-or-v1-x', 'some/model:free', 'S', 'U', ['type' => 'object'], 100));

    expect((array) $result)->toMatchArray(['reached' => false, 'json' => null, 'error' => $message]);
})->with([
    'refused key' => [401, 'The OpenRouter key was refused.'],
    'forbidden' => [403, 'The OpenRouter key was refused.'],
    'no credits' => [402, 'The OpenRouter account has no credits left.'],
    'rate limited' => [429, 'OpenRouter is rate limiting this key (free models have low limits).'],
    'busy' => [502, 'OpenRouter or the model is busy. Try again later.'],
]);

it('OpenRouter driver: an error inside a 200 reply, or no network, is a failed call', function () {
    Http::fake(['openrouter.ai/*' => Http::sequence()
        ->push(['error' => ['code' => 429, 'message' => 'Rate limit exceeded: free-models-per-day']], 200)
        ->whenEmpty(fn () => throw new ConnectionException('timed out')),
    ]);

    $driver = new OpenRouterDriver;
    $request = new DriverRequest('sk-or-v1-x', 'some/model:free', 'S', 'U', ['type' => 'object'], 100);

    expect((array) $driver->classify($request))->toMatchArray(['reached' => false, 'error' => 'OpenRouter is rate limiting this key (free models have low limits).'])
        ->and((array) $driver->classify($request))->toMatchArray(['reached' => false, 'error' => 'Could not reach OpenRouter.']);
});

it('reads the first JSON object out of a chatty reply', function () {
    expect(JsonReply::decode('```json'."\n".'{"a": "x } y", "b": {"c": 1}}'."\n".'``` and {"later": 1}'))->toBe(['a' => 'x } y', 'b' => ['c' => 1]])
        ->and(JsonReply::decode('no json here'))->toBeNull()
        ->and(JsonReply::decode('{"broken": '))->toBeNull()
        ->and(JsonReply::decode(null))->toBeNull();
});

// ------------------------------------------------------------ providers

it('offers the providers from the ai_provider list and learns through the chosen one', function () {
    expect(ChatbotSetting::providers())->toBe([
        ['code' => 'claude', 'label' => 'Claude (Anthropic)'],
        ['code' => 'openrouter', 'label' => 'OpenRouter'],
    ]);

    $settings = ChatbotSetting::current();
    $settings->update(['provider' => 'openrouter', 'openrouter_api_key' => 'sk-or-v1-secret-9z9z', 'openrouter_model' => 'meta-llama/llama-3.3-70b-instruct:free']);

    expect($settings->hasKey())->toBeTrue()
        ->and($settings->maskedKey())->toBe('sk-or-…9z9z')
        ->and($settings->maskedKeyFor('claude'))->toBe('sk-ant-…a1b2')
        ->and($settings->maskedKeyFor('openrouter'))->toBe('sk-or-…9z9z')
        ->and($settings->activeModel())->toBe('meta-llama/llama-3.3-70b-instruct:free')
        ->and($settings->toArray())->not->toHaveKeys(['api_key', 'openrouter_api_key'])
        ->and(DB::table('chatbot_settings')->where('id', $settings->id)->value('openrouter_api_key'))->not->toContain('secret');

    $this->openrouter->answers(REPORT_KEY, 0.85);
    $reply = aiAsk($this->admin, 'calendar colour');

    expect($reply->matchedKey)->toBe(REPORT_KEY)
        ->and($this->claude->requests)->toBe([])
        ->and($this->openrouter->requests)->toHaveCount(1)
        ->and($this->openrouter->requests[0]->apiKey)->toBe('sk-or-v1-secret-9z9z')
        ->and($this->openrouter->requests[0]->model)->toBe('meta-llama/llama-3.3-70b-instruct:free')
        ->and(KbQuestion::sole()->source)->toBe(KbQuestion::SOURCE_OPENROUTER)
        ->and(ChatbotAiCall::sole())->provider->toBe('openrouter')->model->toBe('meta-llama/llama-3.3-70b-instruct:free');
});

it('counts every provider against one daily limit', function () {
    ChatbotSetting::current()->update(['daily_limit' => 2, 'openrouter_api_key' => 'sk-or-v1-x', 'openrouter_model' => 'some/model:free']);
    $this->claude->answers(null, 0.0);
    $this->openrouter->answers(null, 0.0);

    aiAsk($this->admin, 'calendar colour');
    ChatbotSetting::current()->update(['provider' => 'openrouter']);
    aiAsk($this->admin, 'zebra stripes');
    aiAsk($this->admin, 'quokka xylophone');

    expect(count($this->claude->requests) + count($this->openrouter->requests))->toBe(2)
        ->and(app(AiTrainer::class)->usageToday()['calls'])->toBe(2);
});

it('is not ready without the chosen provider’s key and model, or with an unknown provider', function () {
    $settings = ChatbotSetting::current();

    $settings->update(['provider' => 'openrouter', 'openrouter_api_key' => 'sk-or-v1-x', 'openrouter_model' => null]);
    expect($settings->isReady())->toBeFalse()
        ->and(app(AiTrainer::class)->test())->toBe(['ok' => false, 'message' => 'No model is set.']);

    $settings->update(['openrouter_model' => 'some/model:free', 'openrouter_api_key' => null]);
    expect($settings->isReady())->toBeFalse()->and($settings->maskedKey())->toBeNull();

    $settings->update(['provider' => 'gemini']);
    expect($settings->isReady())->toBeFalse()
        ->and(app(AiTrainer::class)->test())->toBe(['ok' => false, 'message' => 'Choose an AI provider first.']);

    aiAsk($this->admin, 'calendar colour');
    expect($this->claude->requests)->toBe([])->and($this->openrouter->requests)->toBe([]);
});
