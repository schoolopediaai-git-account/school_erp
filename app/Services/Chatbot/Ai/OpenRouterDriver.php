<?php

namespace App\Services\Chatbot\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * OpenRouter (openrouter.ai) - many models, some free, behind one
 * OpenAI-compatible endpoint. There is no Anthropic SDK for it, so this is
 * Laravel's HTTP client.
 *
 * Free models are the reason it is here (owner, 2026-10-05), and they are
 * loose about format: many ignore response_format, so the reply is read
 * robustly (JsonReply) and then checked by AiTrainer exactly like Claude's -
 * anything off is "no answer". temperature 0: a classification should not
 * vary from one asking to the next.
 */
final class OpenRouterDriver implements ClassifierDriver
{
    public const URL = 'https://openrouter.ai/api/v1/chat/completions';

    public const KEY_URL = 'https://openrouter.ai/api/v1/key';

    /** Set on a 429: the timestamp the free daily limit comes back. */
    public const RESET_CACHE = 'chatbot.openrouter.limit_reset_at';

    // Runs in a queued job (LearnChatbotQuestion), so a slow free model can take its time.
    public const TIMEOUT_SECONDS = 90;

    public const MIN_TOKENS = 4096;

    public function classify(DriverRequest $request): DriverResult
    {
        $system = $request->system;

        if ($request->schema !== null) {
            // response_format json_object carries no schema: say it in words too.
            $system .= "\n\nReply with only a JSON object with exactly these keys: answer_key (string or null), confidence (number from 0 to 1), language (\"en\" or \"hi\"), synonyms (array of {\"word\", \"canonical\"}). No other text.";
        }

        $body = [
            'model' => $request->model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $request->user],
            ],
            // Free models are often reasoning models that spend 1,000+ tokens
            // thinking before the JSON (2026-10-05: cut short at 1,024). Free,
            // so the room costs nothing; OpenRouter's `reasoning` asks for
            // little thinking and is ignored by models that do none.
            'max_tokens' => max($request->maxTokens, self::MIN_TOKENS),
            'reasoning' => ['effort' => 'low'],
            'temperature' => 0,
        ];

        if ($request->schema !== null) {
            $body['response_format'] = ['type' => 'json_object'];
        }

        try {
            $response = Http::withToken($request->apiKey)
                ->withHeaders([
                    // OpenRouter's app attribution headers.
                    'HTTP-Referer' => (string) config('app.url'),
                    'X-Title' => (string) config('app.name'),
                ])
                ->acceptJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->post(self::URL, $body);
        } catch (ConnectionException) {
            return DriverResult::failed('Could not reach OpenRouter.');
        } catch (Throwable) {
            return DriverResult::failed('The call to OpenRouter failed.');
        }

        $data = $response->json();
        $data = is_array($data) ? $data : [];

        if (! $response->successful() || isset($data['error'])) {
            $status = (int) ($data['error']['code'] ?? 0) ?: $response->status();

            if ($status === 429) {
                self::rememberLimitReached($response->header('X-RateLimit-Reset'));
            }

            return DriverResult::failed($this->statusMessage($status));
        }

        $message = $data['choices'][0]['message'] ?? [];
        $content = is_string($message['content'] ?? null) ? $message['content'] : null;
        $json = JsonReply::decode($content);
        $finish = $data['choices'][0]['finish_reason'] ?? null;

        // A free reasoning model now and then leaves `content` empty and
        // writes the JSON at the end of its reasoning (2026-10-05). Taken
        // only when it is the object asked for, never prose that happens
        // to hold braces.
        if ($json === null && is_string($message['reasoning'] ?? null)) {
            $fromReasoning = JsonReply::decode($message['reasoning']);
            $json = is_array($fromReasoning) && array_key_exists('answer_key', $fromReasoning) ? $fromReasoning : null;
        }

        $error = match (true) {
            $json !== null => null,
            $content === null || trim($content) === '' => 'The model sent no answer.',
            $finish === 'length' => 'The answer was cut short (max_tokens).',
            $request->schema !== null => 'The answer could not be read.',
            default => null,
        };

        return new DriverResult(
            // No readable answer is not an answer: not "reached", so the
            // question is asked again next time instead of being remembered
            // as unknown for a month.
            reached: $json !== null || $request->schema === null,
            json: $json,
            error: $error,
            model: is_string($data['model'] ?? null) ? $data['model'] : $request->model,
            inputTokens: (int) ($data['usage']['prompt_tokens'] ?? 0),
            outputTokens: (int) ($data['usage']['completion_tokens'] ?? 0),
        );
    }

    /**
     * This key's free-model allowance for today, for the super admin's
     * Usage card. OpenRouter counts free models in requests a day, not
     * tokens (50 a day; 1,000 once the account has bought $10 of credits),
     * and says so on GET /key as `free_model_daily_requests`.
     *
     * `resetAt` is when the allowance comes back: exact once OpenRouter has
     * said so on a 429 (X-RateLimit-Reset), else the next 05:30 IST (when
     * OpenRouter's day turns) -
     * `resetKnown` false marks that as an estimate.
     *
     * @return array{used: int, limit: int, remaining: int, freeTier: bool, reached: bool, resetAt: int, resetKnown: bool}|null
     */
    public function quota(string $apiKey): ?array
    {
        $info = Cache::remember('chatbot.openrouter.key.'.md5($apiKey), 60, function () use ($apiKey) {
            try {
                $response = Http::withToken($apiKey)->acceptJson()->timeout(15)->get(self::KEY_URL);
            } catch (Throwable) {
                return null;
            }

            return $response->successful() && is_array($response->json('data')) ? $response->json('data') : null;
        });

        if (! is_array($info)) {
            return null;
        }

        $daily = is_array($info['free_model_daily_requests'] ?? null) ? $info['free_model_daily_requests'] : [];
        $limit = (int) ($daily['limit'] ?? 0);
        $used = (int) ($daily['used'] ?? 0);
        $remaining = (int) ($daily['remaining'] ?? max(0, $limit - $used));
        $known = self::limitResetAt();

        return [
            'used' => $used,
            'limit' => $limit,
            'remaining' => $remaining,
            'freeTier' => (bool) ($info['is_free_tier'] ?? false),
            'reached' => $known !== null || ($limit > 0 && $remaining <= 0),
            'resetAt' => $known ?? self::nextDayTurn(),
            'resetKnown' => $known !== null,
        ];
    }

    /**
     * When OpenRouter's day next turns and its daily allowance comes back:
     * 05:30 on the school's clock (IST; no UTC anywhere, owner 2026-11-17).
     */
    private static function nextDayTurn(): int
    {
        $now = CarbonImmutable::now('Asia/Kolkata');
        $turn = $now->setTime(5, 30);

        return ($turn->greaterThan($now) ? $turn : $turn->addDay())->getTimestamp();
    }

    /** When the daily limit comes back, if OpenRouter has said it is reached; null otherwise. */
    public static function limitResetAt(): ?int
    {
        $at = Cache::get(self::RESET_CACHE);

        return is_int($at) && $at > time() ? $at : null;
    }

    /** A 429: no more calls until the reset OpenRouter gave (ms since epoch), or 05:30 IST. */
    private static function rememberLimitReached(?string $resetHeader): void
    {
        $at = is_numeric($resetHeader) ? intdiv((int) $resetHeader, 1000) : 0;

        if ($at <= time()) {
            $at = self::nextDayTurn();
        }

        Cache::put(self::RESET_CACHE, $at, CarbonImmutable::createFromTimestamp($at));
    }

    private function statusMessage(int $status): string
    {
        return match (true) {
            $status === 401, $status === 403 => 'The OpenRouter key was refused.',
            $status === 402 => 'The OpenRouter account has no credits left.',
            $status === 429 => 'OpenRouter is rate limiting this key (free models have low limits).',
            $status === 404 => 'The model was not found on OpenRouter. Check the model name.',
            $status === 400 => 'OpenRouter refused the request (invalid request). Check the model name.',
            $status >= 500 => 'OpenRouter or the model is busy. Try again later.',
            default => 'OpenRouter refused the request ('.$status.').',
        };
    }
}
