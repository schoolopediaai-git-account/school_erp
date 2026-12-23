<?php

namespace App\Services\Chatbot\Ai;

use Anthropic\Client;
use App\Models\ChatbotAiCall;
use App\Models\ChatbotSetting;
use App\Services\Chatbot\AiTrainer;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Psr\Http\Client\ClientInterface;
use Throwable;

/**
 * The chatbot's fixed phrases ("This is not part of your role...", "Which
 * class?") in another language, written once by Claude for Bot training ->
 * Bot phrases -> "Make phrases" (chatbot-rag-plan.md §8.6). The admin can
 * edit every one afterwards; the stored copy lives in chatbot_phrases_i18n.
 *
 * One Claude call, under the same switch, key, model, daily limit and call
 * log as AiAnswerer (chatbot_ai_calls.kind 'phrases'). Only the English
 * phrases go to Claude - never school data. A phrase whose :placeholders
 * came back changed is dropped, so a filled phrase never loses its value.
 * Never throws: anything that goes wrong gives [].
 */
final class PhraseMaker
{
    public const ANSWER_KEY = 'ai:phrases';

    private const MAX_TOKENS = 8192;

    public function __construct(
        private readonly AiTrainer $trainer,
        private readonly SchoolContext $context,
        // For tests: a PSR-18 client that answers instead of the network.
        private readonly ?ClientInterface $transporter = null,
    ) {}

    /**
     * @param  string  $language  a language code: 'hi', 'hi-Latn' (Hinglish), 'bn'...
     * @param  array<string, string>  $englishPhrases  phrase_key => English text
     * @return array<string, string> phrase_key => text in $language, only the keys given
     */
    public function make(string $language, array $englishPhrases): array
    {
        try {
            return $this->call($language, $englishPhrases);
        } catch (Throwable $e) {
            Log::warning('Chatbot phrases could not be made.', ['language' => $language, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return [];
        }
    }

    /**
     * @param  array<string, string>  $englishPhrases
     * @return array<string, string>
     */
    private function call(string $language, array $englishPhrases): array
    {
        $language = trim($language);
        $phrases = array_filter($englishPhrases, fn ($text, $key) => is_string($key) && is_string($text) && trim($text) !== '', ARRAY_FILTER_USE_BOTH);
        $settings = ChatbotSetting::current();

        if ($phrases === [] || $language === '' || $language === 'en' || preg_match('/^[a-z]{2,3}(-[A-Za-z]{2,8})?$/', $language) !== 1) {
            return [];
        }

        if (! $settings->isReady() || $settings->behaviour() !== ClassifierDrivers::CLAUDE
            || $this->trainer->usageToday()['calls'] >= $settings->daily_limit) {
            return [];
        }

        $model = (string) $settings->activeModel();
        $usage = ['input' => 0, 'output' => 0, 'cacheRead' => 0, 'cacheWrite' => 0];
        $out = [];
        $error = null;

        try {
            $message = (new Client(
                apiKey: (string) $settings->activeKey(),
                requestOptions: $this->transporter ? ['transporter' => $this->transporter] : null,
            ))->messages->create(
                model: $model,
                maxTokens: self::MAX_TOKENS,
                system: [['type' => 'text', 'text' => $this->system()]],
                messages: [['role' => 'user', 'content' => $this->userTurn($language, $phrases)]],
                outputConfig: $this->outputConfig($model, array_keys($phrases)),
                workspaceID: filled($settings->workspace_id) ? trim((string) $settings->workspace_id) : null,
            );

            $model = (string) $message->model;
            $usage = [
                'input' => (int) $message->usage->inputTokens,
                'output' => (int) $message->usage->outputTokens,
                'cacheRead' => (int) ($message->usage->cacheReadInputTokens ?? 0),
                'cacheWrite' => (int) ($message->usage->cacheCreationInputTokens ?? 0),
            ];

            $text = null;

            foreach ($message->content as $block) {
                if ($block->type === 'text') {
                    $text = (string) $block->text;
                    break;
                }
            }

            $json = match ($message->stopReason) {
                'refusal', 'max_tokens' => null,
                default => JsonReply::decode($text),
            };

            if ($json === null) {
                $error = match ($message->stopReason) {
                    'refusal' => 'Claude declined to write the phrases.',
                    'max_tokens' => 'The phrases were cut short (max_tokens).',
                    default => 'The phrases could not be read.',
                };
            }

            foreach ($phrases as $key => $english) {
                $translated = $json[$key] ?? null;

                if (is_string($translated) && trim($translated) !== '' && $this->placeholders($translated) === $this->placeholders($english)) {
                    $out[$key] = trim(mb_substr($translated, 0, 2000));
                }
            }
        } catch (Throwable $e) {
            $error = 'The phrases could not be made: '.mb_substr($e->getMessage(), 0, 150);
        }

        $this->record($settings, $language, $model, $usage, $error);

        return $error === null ? $out : [];
    }

    private function system(): string
    {
        return <<<'TXT'
        You translate the fixed messages of a school ERP's chat assistant. The readers are school staff and parents in India.
        Rules:
        - Same meaning, short and plain, polite, the everyday words people in a school use.
        - Keep every placeholder that starts with a colon (like :name, :classes, :date) exactly as it is, untranslated.
        - Keep page names, button names and menu names in English, as on the screens (for example "Collect fees", "Bot training").
        - "hi-Latn" means Hindi written in Roman (English) letters, the way people type it on a phone (Hinglish). "hi" means Hindi in Devanagari.
        - Answer with one JSON object only: each key exactly as given, its value the translated message.
        TXT;
    }

    /** @param  array<string, string>  $phrases */
    private function userTurn(string $language, array $phrases): string
    {
        return 'Language code: '.$language."\nMessages (JSON, key => English):\n".json_encode($phrases, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function outputConfig(string $model, array $keys): array
    {
        $config = [
            'format' => [
                'type' => 'json_schema',
                'schema' => [
                    'type' => 'object',
                    'properties' => (object) array_fill_keys($keys, ['type' => 'string']),
                    'required' => $keys,
                    'additionalProperties' => false,
                ],
            ],
        ];

        if (! str_starts_with($model, 'claude-haiku')) {
            $config['effort'] = 'low';
        }

        return $config;
    }

    /** @return list<string> the :placeholders of a phrase, sorted */
    private function placeholders(string $text): array
    {
        preg_match_all('/:[a-z_]+/', $text, $m);
        $found = array_values(array_unique($m[0]));
        sort($found);

        return $found;
    }

    /** @param  array{input: int, output: int, cacheRead: int, cacheWrite: int}  $usage */
    private function record(ChatbotSetting $settings, string $language, string $model, array $usage, ?string $error): void
    {
        $row = [
            'school_id' => $this->context->schoolId(),
            'user_id' => Auth::id(),
            'provider' => mb_substr($settings->provider, 0, 40),
            'shape' => mb_substr('bot phrases: '.$language, 0, 400),
            'answer_key' => self::ANSWER_KEY,
            'model' => mb_substr($model, 0, 80),
            'input_tokens' => $usage['input'],
            'output_tokens' => $usage['output'],
            'cache_read_tokens' => $usage['cacheRead'],
            'cache_write_tokens' => $usage['cacheWrite'],
            'ok' => $error === null,
            'error' => $error === null ? null : mb_substr($error, 0, 255),
        ];

        if (Schema::hasColumn('chatbot_ai_calls', 'kind')) {
            $row['kind'] = 'phrases';
        }

        if (Schema::hasColumn('chatbot_ai_calls', 'language')) {
            $row['language'] = mb_substr($language, 0, 12);
        }

        ChatbotAiCall::create($row);
    }
}
