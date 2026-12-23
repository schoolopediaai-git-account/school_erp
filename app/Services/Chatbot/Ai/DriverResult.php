<?php

namespace App\Services\Chatbot\Ai;

/**
 * What a provider gave back.
 *
 * `reached` is true when the provider answered at all - even with a refusal
 * or text that is not JSON - and false when the call itself failed (network,
 * key, credits, rate limit). Only a reached call counts for the negative
 * cache. `json` is the decoded JSON object, or null; `error` a short plain
 * English reason, safe to store and to show the super admin (never the key).
 */
final class DriverResult
{
    /**
     * @param  ?array<mixed>  $json
     */
    public function __construct(
        public readonly bool $reached,
        public readonly ?array $json,
        public readonly ?string $error = null,
        public readonly ?string $model = null,
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
        public readonly int $cacheReadTokens = 0,
        public readonly int $cacheWriteTokens = 0,
    ) {}

    public static function failed(string $error): self
    {
        return new self(false, null, $error);
    }
}
