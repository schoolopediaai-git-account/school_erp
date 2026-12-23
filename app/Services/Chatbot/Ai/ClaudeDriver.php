<?php

namespace App\Services\Chatbot\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\ErrorType;
use Psr\Http\Client\ClientInterface;

/**
 * Claude, over the official SDK (anthropic-ai/sdk), the same way
 * App\Support\Admissions\Reading\ClaudeAdmissionFormReader calls it.
 *
 * Cost is kept low on purpose:
 *  - effort `low` (a classification needs no deep thinking). Haiku 4.5
 *    rejects `effort`, so it is left out for a claude-haiku model;
 *  - the system block - instructions plus the whole answer catalogue, the
 *    big part of every request - carries cache_control, so after the first
 *    call it is read from the prompt cache at a tenth of the price;
 *  - the reply is a small JSON object under a json_schema, capped by
 *    max_tokens.
 *
 * No server-side refusal fallback (unlike the admission reader): a refused
 * classification just means "no answer", and the rule engine's own reply
 * stands - paying a second model to retry it is not worth it.
 */
final class ClaudeDriver implements ClassifierDriver
{
    public function __construct(
        // For tests: a PSR-18 client that answers instead of the network.
        private readonly ?ClientInterface $transporter = null,
    ) {}

    public function classify(DriverRequest $request): DriverResult
    {
        $outputConfig = [];

        if (! str_starts_with($request->model, 'claude-haiku')) {
            $outputConfig['effort'] = 'low';
        }

        if ($request->schema !== null) {
            $outputConfig['format'] = ['type' => 'json_schema', 'schema' => $request->schema];
        }

        $system = ['type' => 'text', 'text' => $request->system];

        if ($request->cacheSystem) {
            $system['cacheControl'] = ['type' => 'ephemeral'];
        }

        try {
            $message = $this->client($request->apiKey)->messages->create(
                model: $request->model,
                maxTokens: $request->maxTokens,
                system: [$system],
                messages: [['role' => 'user', 'content' => $request->user]],
                outputConfig: $outputConfig === [] ? null : $outputConfig,
                workspaceID: filled($request->workspaceId) ? $request->workspaceId : null,
            );
        } catch (APIStatusException $e) {
            return DriverResult::failed($this->statusMessage($e));
        } catch (APIConnectionException) {
            // Timeouts are connection errors too; the SDK has retried twice already.
            return DriverResult::failed('Could not reach the Anthropic API.');
        }

        $text = null;

        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text = $block->text;
                break;
            }
        }

        // Check why it stopped before reading what it said.
        [$json, $error] = match ($message->stopReason) {
            'refusal' => [null, 'Claude declined the question.'],
            'max_tokens' => [null, 'The answer was cut short (max_tokens).'],
            default => [JsonReply::decode($text), null],
        };

        if ($error === null && $json === null && $request->schema !== null) {
            $error = 'The answer could not be read.';
        }

        return new DriverResult(
            reached: true,
            json: $json,
            error: $error,
            model: $message->model,
            inputTokens: $message->usage->inputTokens,
            outputTokens: $message->usage->outputTokens,
            cacheReadTokens: (int) ($message->usage->cacheReadInputTokens ?? 0),
            cacheWriteTokens: (int) ($message->usage->cacheCreationInputTokens ?? 0),
        );
    }

    private function client(string $apiKey): Client
    {
        return new Client(
            apiKey: $apiKey,
            requestOptions: $this->transporter ? ['transporter' => $this->transporter] : null,
        );
    }

    private function statusMessage(APIStatusException $e): string
    {
        $type = $e->type;

        return match (true) {
            $type === ErrorType::AUTHENTICATION_ERROR => 'The API key was refused.',
            $type === ErrorType::PERMISSION_ERROR => 'The API key may not use this model.',
            $type === ErrorType::BILLING_ERROR => 'The Anthropic account has a billing problem.',
            $type === ErrorType::NOT_FOUND_ERROR => 'The model was not found. Check the model name.',
            $type === ErrorType::RATE_LIMIT_ERROR || $e->status === 429 => 'The Anthropic API is rate limiting this key.',
            in_array($type, [ErrorType::OVERLOADED_ERROR, ErrorType::API_ERROR, ErrorType::TIMEOUT_ERROR], true),
            ($e->status ?? 0) >= 500 => 'The Anthropic API is busy. Try again later.',
            $type === ErrorType::INVALID_REQUEST_ERROR => 'The Anthropic API refused the request (invalid request).',
            default => 'The Anthropic API refused the request ('.($e->status ?? '?').').',
        };
    }
}
