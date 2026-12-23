<?php

namespace App\Services\Chatbot;

use App\Models\ChatbotAiCall;
use App\Models\ChatbotSetting;
use App\Models\KbQuestion;
use App\Models\KbSynonym;
use App\Models\User;
use App\Services\Chatbot\Ai\ClassifierDrivers;
use App\Services\Chatbot\Ai\DriverRequest;
use App\Services\Chatbot\Ai\DriverResult;
use App\Services\Chatbot\Ai\OpenRouterDriver;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * An AI teaches the chatbot what it could not answer (owner's decision,
 * 2026-10-05 - this replaces the admin "Teach" option). The provider is the
 * super admin's choice: Claude, or OpenRouter for its free models
 * (chatbot_settings.provider -> a ClassifierDriver).
 *
 * The AI never answers anybody and never sees school data. It only
 * CLASSIFIES: given a question - people's names replaced by [name], long
 * numbers by [number] - and the catalogue of every answer the bot has, it
 * says which answer key the question means, how sure it is, and which of
 * the question's words are another way of saying a word the bot knows. The
 * bot then answers with its own engine for that key, so permissions,
 * TeachingScope and the sensitive-field rules apply exactly as before.
 *
 * What is learned is a shape -> key pair (an approved KbQuestion, source
 * 'claude' or 'openrouter') and perhaps a synonym - never a value. It holds no data, so it
 * is kept even when the person who asked may not have that answer, and it
 * travels to other schools in a knowledge pack (KnowledgePack), so the AI
 * is paid once per way of asking, not once per school.
 *
 * Cost: a call happens only for an unanswered or "did you mean" question,
 * with AI switched on and a key set, under the school's daily limit, and
 * never twice for one shape within config('chatbot.ai.negative_cache_days').
 * With Claude the catalogue sits in a cached system block (ClaudeDriver).
 */
final class AiTrainer
{
    public const TEST_SHAPE = '(connection test)';

    /** The day for the daily limit is the school's day. */
    private const TIMEZONE = 'Asia/Kolkata';

    /** More name candidates than this and only the all-or-nothing forms are tried. */
    private const MAX_SUBSET_WORDS = 5;

    private ?string $system = null;

    /** @var array<string, true>|null */
    private ?array $knownKeys = null;

    public function __construct(
        private readonly ClassifierDrivers $drivers,
        private readonly TrainingService $training,
        private readonly HelpLibrary $library,
        private readonly IntentCatalogue $intents,
        private readonly Normalizer $normalizer,
        private readonly QuestionShape $shape,
        private readonly SchoolContext $context,
    ) {}

    // ------------------------------------------------------------ shapes

    /**
     * The shape a question is kept under in the knowledge base: only real
     * names (this school's students, guardians, staff) hidden, so "calendar
     * colour" stays itself and the row matches what AI learning and the pack
     * use. The chat log's own shape hides every unknown word, which is too
     * much to share.
     */
    public function knowledgeShapeFor(string $text): string
    {
        return $this->knowledgeFor($text)['shape'];
    }

    /**
     * The shape (as knowledgeShapeFor) and the question as a knowledge-base
     * row may show it: names as [name], long numbers as [number] - the same
     * text an AI-learned row keeps. Never the question as typed.
     *
     * @return array{shape: string, text: string}
     */
    public function knowledgeFor(string $text): array
    {
        [$tokens, $slots, $used] = $this->shape->read($text);
        $masked = $this->namesIn($this->candidates($slots));

        return ['shape' => $this->shapeOf($tokens, $used, $masked), 'text' => $this->maskedText($tokens, $masked)];
    }

    /**
     * A question's shape with the given words as {student} and long numbers
     * as {number} - the form a learned row is stored under, so it never holds
     * a name or a phone number.
     *
     * @param  list<array{raw: string, word: ?string, known: bool, fuzzy: bool}>  $tokens
     * @param  array<int, string>  $used
     * @param  list<string>  $masked
     */
    public function shapeOf(array $tokens, array $used, array $masked): string
    {
        $shape = (string) preg_replace('/\b\d{6,}\b/', '{number}', $this->shape->fromTokens($tokens, $used, $masked));
        $out = [];

        foreach (explode(' ', $shape) as $piece) {
            if ($piece !== '' && end($out) !== $piece) {
                $out[] = $piece;
            }
        }

        return implode(' ', $out);
    }

    /**
     * Every shape a learned row for this question could be stored under: the
     * name candidates are unknown words, and the ones that were names when
     * it was learned became {student} - so each subset of them is tried. No
     * names are looked up for this; it runs on every question.
     *
     * @param  list<array{raw: string, word: ?string, known: bool, fuzzy: bool}>  $tokens
     * @param  array<int, string>  $used
     * @return list<string>
     */
    public function lookupForms(array $tokens, array $used, Slots $slots): array
    {
        $candidates = $this->candidates($slots);

        if (count($candidates) > self::MAX_SUBSET_WORDS) {
            $subsets = [[], $candidates];
        } else {
            $subsets = [[]];

            foreach ($candidates as $word) {
                foreach ($subsets as $subset) {
                    $subsets[] = [...$subset, $word];
                }
            }
        }

        $forms = [];

        foreach ($subsets as $subset) {
            $forms[] = $this->shapeOf($tokens, $used, $subset);
        }

        return array_values(array_unique(array_filter($forms)));
    }

    // ------------------------------------------------------------ learning

    /**
     * Ask the AI which answer this question means, and learn it.
     *
     * Returns the key and confidence when the AI named a known key with
     * enough confidence (the caller answers through it), else null - and the
     * caller's own reply stands. Never throws for an API problem.
     *
     * @param  list<array{raw: string, word: ?string, known: bool, fuzzy: bool}>  $tokens
     * @param  array<int, string>  $used
     * @return array{key: string, confidence: float}|null
     */
    public function learn(User $user, string $text, array $tokens, array $used, Slots $slots, string $language): ?array
    {
        $settings = ChatbotSetting::current();

        if (! $settings->isReady()) {
            return null;
        }

        $masked = $this->namesIn($this->candidates($slots));
        $shape = $this->shapeOf($tokens, $used, $masked);

        if (! preg_match('/\p{L}/u', (string) preg_replace('/\{[a-z]+\}/', '', $shape))) {
            return null; // nothing but placeholders - nothing to classify
        }

        if ($this->alreadyLearned($this->lookupForms($tokens, $used, $slots))
            || $this->callsToday() >= $settings->daily_limit
            || $this->recentlySent($shape)
            // OpenRouter said the free daily limit is used up: no call until it resets.
            || ($settings->behaviour() === 'openrouter' && OpenRouterDriver::limitResetAt() !== null)) {
            return null;
        }

        $question = $this->maskedText($tokens, $masked);
        $driver = $this->drivers->for($settings->behaviour());

        if ($driver === null) {
            return null;
        }

        $result = $driver->classify(new DriverRequest(
            apiKey: (string) $settings->activeKey(),
            model: (string) $settings->activeModel(),
            workspaceId: filled($settings->workspace_id) ? trim((string) $settings->workspace_id) : null,
            system: $this->system(),
            user: 'Question: '.$question,
            schema: $this->schema(),
            maxTokens: (int) config('chatbot.ai.max_tokens', 1024),
        ));

        if (! $result->reached) {
            $this->record($user, $settings, $shape, $result);
            Log::warning('Chatbot: the AI call failed.', ['provider' => $settings->provider, 'error' => $result->error, 'school_id' => $this->context->schoolId()]);

            return null;
        }

        [$verdict, $problem] = $this->read($result);

        $key = $verdict['answer_key'] ?? null;
        $confidence = (float) ($verdict['confidence'] ?? 0.0);
        $known = is_string($key) && $this->isKnownKey($key);

        $this->record($user, $settings, $shape, $result, $problem ?? ($key !== null && ! $known ? 'Unknown answer key.' : null), $known ? $key : null, $verdict === null ? null : $confidence);

        if ($verdict === null) {
            return null;
        }

        // Synonyms are learned on their own merits, even when no answer fits:
        // "rokad" = "cash" is true whatever the rest of the question was.
        $source = (string) $settings->behaviour();
        $added = $this->learnSynonyms($verdict['synonyms'], $tokens, $masked, $user, $source);

        if (! $known || $confidence < (float) config('chatbot.ai.min_confidence', 0.7)) {
            return null;
        }

        if (! $this->remember($shape, (string) $key, $question, Phrases::ENGLISH, $user, $source)) {
            return null; // the school rejected this pairing on Bot training
        }

        // With a new synonym the same question has a new shape from now on:
        // keep that one too, or the next asking would pay for a second call.
        if ($added > 0) {
            [$t, $s, $u] = $this->shape->read($text);
            $again = $this->shapeOf($t, $u, $this->namesIn($this->candidates($s)));

            if ($again !== $shape && $again !== '') {
                $this->remember($again, (string) $key, $question, Phrases::ENGLISH, $user, $source);
            }
        }

        return ['key' => (string) $key, 'confidence' => round(min(1.0, max(0.0, $confidence)), 3)];
    }

    /**
     * One tiny call to check the key and the model, for the super admin's
     * screen. Logged like any call; works with AI switched off.
     *
     * @return array{ok: bool, message: string}
     */
    public function test(): array
    {
        $settings = ChatbotSetting::current();
        $driver = $this->drivers->for($settings->behaviour());

        if ($driver === null) {
            return ['ok' => false, 'message' => 'Choose an AI provider first.'];
        }

        if (! $settings->hasKey()) {
            return ['ok' => false, 'message' => 'No API key is set.'];
        }

        if ($settings->activeModel() === null) {
            return ['ok' => false, 'message' => 'No model is set.'];
        }

        $result = $driver->classify(new DriverRequest(
            apiKey: (string) $settings->activeKey(),
            model: (string) $settings->activeModel(),
            workspaceId: filled($settings->workspace_id) ? trim((string) $settings->workspace_id) : null,
            system: 'This is a connection test. Reply with the single word OK.',
            user: 'ping',
            schema: null,
            maxTokens: 64,
            cacheSystem: false,
        ));

        $user = auth()->user();
        $this->record($user instanceof User ? $user : null, $settings, self::TEST_SHAPE, $result);

        return $result->reached
            ? ['ok' => true, 'message' => 'Connected. '.($result->model ?? $settings->activeModel()).' answered.']
            : ['ok' => false, 'message' => (string) $result->error];
    }

    /** @return array{calls: int, input_tokens: int, output_tokens: int, limit: int} */
    public function usageToday(): array
    {
        $row = ChatbotAiCall::query()
            ->where('created_at', '>=', $this->startOfToday())
            ->toBase()
            ->selectRaw('COUNT(*) as calls, COALESCE(SUM(input_tokens), 0) as input_tokens, COALESCE(SUM(output_tokens), 0) as output_tokens')
            ->first();

        return [
            'calls' => (int) ($row->calls ?? 0),
            'input_tokens' => (int) ($row->input_tokens ?? 0),
            'output_tokens' => (int) ($row->output_tokens ?? 0),
            'limit' => ChatbotSetting::current()->daily_limit,
        ];
    }

    /**
     * The provider's own allowance for today, when it publishes one -
     * OpenRouter's free-model requests. Null for Claude (paid by use, no
     * daily allowance) or when the provider cannot be asked.
     *
     * @return array{used: int, limit: int, remaining: int, freeTier: bool, reached: bool, resetAt: int, resetKnown: bool}|null
     */
    public function providerQuota(): ?array
    {
        $settings = ChatbotSetting::current();
        $key = $settings->activeKey();

        if ($settings->behaviour() !== 'openrouter' || ! filled($key)) {
            return null;
        }

        return app(OpenRouterDriver::class)->quota((string) $key);
    }

    // ------------------------------------------------------------ the prompt

    /**
     * The frozen instructions and the whole catalogue, in a fixed order.
     * Nothing per request - no date, no user, no school - so every call
     * after the first reads it from the prompt cache.
     */
    public function system(): string
    {
        if ($this->system !== null) {
            return $this->system;
        }

        $lines = [];

        foreach ($this->catalogue() as $entry) {
            $lines[] = $entry['key'].' | '.$entry['label'].($entry['examples'] !== '' ? ' | '.$entry['examples'] : '');
        }

        $vocabulary = implode(', ', $this->normalizer->canonicalWords());
        $catalogue = implode("\n", $lines);

        return $this->system = <<<PROMPT
        You classify questions that staff of an Indian school type into the help chatbot of their school management software. The chatbot answers from its own catalogue of answers, listed below. Your only job is to say which catalogue entry a question is asking for. You never answer the question yourself, and nothing you write is shown to anyone.

        Questions are in English. Some words have already been replaced by the chatbot's own canonical words (for example "count" for "how many", "rollno" for "roll number"). People's names have been replaced by [name] and long numbers by [number]. Typing mistakes are common.

        Kinds of entry:
        - help:... explains how to do a task, step by step.
        - menu:... says where a screen is in the menu.
        - intent:... gives a live answer from the school's data (who is absent, a student's attendance, a student's details, how many students, an attendance report).

        Return:
        - answer_key: the key of the one entry the question asks for, copied exactly from the catalogue, or null when no entry fits. A wrong answer is worse than no answer: return null rather than an entry that is only loosely related.
        - confidence: from 0 to 1, how sure you are that this entry is what the person wants. Use 0 when answer_key is null.
        - synonyms: words of the question that are another spelling or a local term for one of the canonical words listed below, as {"word", "canonical"}. Only single words that appear in the question as typed (never [name] or [number]), and only canonical words from the list. An empty list when there are none.

        Canonical words: {$vocabulary}

        Catalogue (key | title | other ways of asking):
        {$catalogue}
        PROMPT;
    }

    /** @return array<string, mixed> */
    public function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['answer_key', 'confidence', 'synonyms'],
            'properties' => [
                'answer_key' => ['anyOf' => [['type' => 'string'], ['type' => 'null']]],
                'confidence' => ['type' => 'number'],
                'synonyms' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['word', 'canonical'],
                        'properties' => [
                            'word' => ['type' => 'string'],
                            'canonical' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Every answer key with its label and a few ways of asking, sorted by key.
     *
     * @return list<array{key: string, label: string, examples: string}>
     */
    private function catalogue(): array
    {
        $articles = [];

        foreach ($this->library->articles() as $article) {
            $articles[$article['key']] = implode('; ', array_slice(array_map('strval', $article['keywords']), 0, 6));
        }

        $entries = [];

        foreach ($this->training->answerKeys() as $row) {
            $key = $row['key'];
            $examples = str_starts_with($key, 'intent:')
                ? implode('; ', $this->intents->examples($key))
                : ($articles[$key] ?? '');

            $entries[$key] = [
                'key' => $key,
                'label' => $this->oneLine($row['label']),
                'examples' => $this->oneLine($examples),
            ];
        }

        ksort($entries, SORT_STRING);

        return array_values($entries);
    }

    // ------------------------------------------------------------ plumbing

    /** @return list<string> */
    private function candidates(Slots $slots): array
    {
        return array_values(array_unique(array_map('mb_strtolower', [...$slots->nameWords, ...$slots->maybeNameWords])));
    }

    /**
     * @param  list<string>  $candidates
     * @return list<string>
     */
    private function namesIn(array $candidates): array
    {
        return $candidates === [] ? [] : app(PeopleNames::class)->among($candidates);
    }

    /**
     * The question as the AI sees it: the normalized words, names as [name],
     * long numbers as [number], a typed date written out again.
     *
     * @param  list<array{raw: string, word: ?string, known: bool, fuzzy: bool}>  $tokens
     * @param  list<string>  $masked
     */
    private function maskedText(array $tokens, array $masked): string
    {
        $out = [];

        foreach ($tokens as $t) {
            $raw = $t['raw'];

            if (in_array($raw, $masked, true)) {
                $out[] = '[name]';
            } elseif (preg_match('/^dt(\d{4})(\d{2})(\d{2})$/', $raw, $m)) {
                $out[] = $m[3].'/'.$m[2].'/'.$m[1];
            } elseif (preg_match('/\d{6,}/', $raw)) {
                $out[] = '[number]';
            } else {
                $out[] = $raw;
            }
        }

        return mb_substr(implode(' ', $out), 0, 500);
    }

    /**
     * The AI's answer, checked against the expected shape - any provider's
     * reply the same way: [verdict, null] or [null, what was wrong].
     *
     * @return array{0: array{answer_key: ?string, confidence: float, synonyms: list<array{word: string, canonical: string}>}|null, 1: ?string}
     */
    private function read(DriverResult $result): array
    {
        $json = $result->json;

        if ($result->error !== null) {
            return [null, $result->error];
        }

        if (! is_array($json) || ! array_key_exists('answer_key', $json) || ! is_numeric($json['confidence'] ?? null)
            || ($json['answer_key'] !== null && ! is_string($json['answer_key']))) {
            return [null, 'The answer could not be read.'];
        }

        $synonyms = [];

        foreach (is_array($json['synonyms'] ?? null) ? $json['synonyms'] : [] as $pair) {
            if (is_array($pair) && is_string($pair['word'] ?? null) && is_string($pair['canonical'] ?? null)) {
                $synonyms[] = ['word' => $pair['word'], 'canonical' => $pair['canonical']];
            }
        }

        return [[
            'answer_key' => is_string($json['answer_key']) && $json['answer_key'] !== '' ? $json['answer_key'] : null,
            'confidence' => max(0.0, min(1.0, (float) $json['confidence'])),
            'synonyms' => $synonyms,
        ], null];
    }

    /**
     * Synonyms the AI saw, kept only when safe: one word of the question as
     * typed (not a name), not a word the vocabulary already has, pointing at
     * a canonical word that exists.
     *
     * @param  list<array{word: string, canonical: string}>  $pairs
     * @param  list<array{raw: string, word: ?string, known: bool, fuzzy: bool}>  $tokens
     * @param  list<string>  $masked
     */
    private function learnSynonyms(array $pairs, array $tokens, array $masked, User $user, string $source): int
    {
        $typed = array_diff(array_column($tokens, 'raw'), $masked);
        $added = 0;

        foreach ($pairs as $pair) {
            $word = mb_strtolower(trim($pair['word']));
            $canonical = mb_strtolower(trim($pair['canonical']));

            if (! preg_match('/^\p{L}{2,60}$/u', $word) || $word === $canonical
                || ! in_array($word, $typed, true)
                || $this->normalizer->isKnownWord($word)
                || ! $this->normalizer->isCanonical($canonical)
                || KbSynonym::query()->where('word', $word)->exists()) {
                continue;
            }

            try {
                KbSynonym::create([
                    'school_id' => $this->context->schoolId(),
                    'word' => $word,
                    'canonical' => $canonical,
                    'source' => $source,
                    'created_by' => $user->id,
                ]);
                $added++;
            } catch (UniqueConstraintViolationException) {
                // Learned by another request a moment ago.
            }
        }

        if ($added > 0) {
            $this->normalizer->forget();
        }

        return $added;
    }

    /**
     * Keep shape -> key as an approved paraphrase. False when the school has
     * rejected exactly this pairing: an AI does not overrule a person.
     */
    private function remember(string $shape, string $key, string $question, string $language, User $user, string $source): bool
    {
        $row = KbQuestion::query()->where('normalized', $shape)->where('answer_key', $key)->first();

        if ($row !== null) {
            if ($row->status === KbQuestion::REJECTED) {
                return false;
            }

            if ($row->status !== KbQuestion::APPROVED) {
                $row->forceFill(['status' => KbQuestion::APPROVED])->save();
            }

            return true;
        }

        try {
            KbQuestion::create([
                'school_id' => $this->context->schoolId(),
                'answer_key' => $key,
                'text' => $question,
                'normalized' => $shape,
                'language' => $language,
                'status' => KbQuestion::APPROVED,
                'confirm_count' => 0,
                'confirmed_by' => [],
                'source' => $source,
                'created_by' => $user->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            // The same question learned by another request a moment ago.
        }

        return true;
    }

    /** @param  list<string>  $forms */
    private function alreadyLearned(array $forms): bool
    {
        return $forms !== [] && KbQuestion::query()
            ->where('status', KbQuestion::APPROVED)
            ->whereIn('normalized', $forms)
            ->exists();
    }

    private function callsToday(): int
    {
        return ChatbotAiCall::query()->where('created_at', '>=', $this->startOfToday())->count();
    }

    /**
     * The negative cache: a shape an AI has already seen (and answered,
     * well or not) within the window is not sent again. A call that failed
     * - network, key, billing - does not count; it is the daily limit that
     * stops those from piling up.
     */
    private function recentlySent(string $shape): bool
    {
        return ChatbotAiCall::query()
            ->where('shape', $shape)
            ->where('ok', true)
            ->where('created_at', '>=', CarbonImmutable::now()->subDays((int) config('chatbot.ai.negative_cache_days', 30)))
            ->exists();
    }

    private function record(?User $user, ChatbotSetting $settings, string $shape, DriverResult $result, ?string $error = null, ?string $key = null, ?float $confidence = null): void
    {
        $error ??= $result->reached ? null : $result->error;

        ChatbotAiCall::create([
            'school_id' => $this->context->schoolId(),
            'user_id' => $user?->id,
            'provider' => mb_substr($settings->provider, 0, 40),
            'shape' => mb_substr($shape, 0, 400),
            'answer_key' => $key === null ? null : mb_substr($key, 0, 160),
            'confidence' => $confidence,
            'model' => mb_substr($result->model ?? (string) $settings->activeModel(), 0, 80),
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'cache_read_tokens' => $result->cacheReadTokens,
            'cache_write_tokens' => $result->cacheWriteTokens,
            'ok' => $result->reached,
            'error' => $error === null ? null : mb_substr($error, 0, 255),
        ]);
    }

    private function isKnownKey(string $key): bool
    {
        if ($this->knownKeys === null) {
            $this->knownKeys = array_fill_keys(array_column($this->training->answerKeys(), 'key'), true);
        }

        return isset($this->knownKeys[$key]);
    }

    private function startOfToday(): CarbonImmutable
    {
        // created_at is on the school's clock too (IST, no UTC - owner 2026-11-17).
        return CarbonImmutable::now(self::TIMEZONE)->startOfDay();
    }

    private function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace('|', '/', $text)));
    }
}
