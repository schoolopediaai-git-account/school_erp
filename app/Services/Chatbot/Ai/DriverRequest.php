<?php

namespace App\Services\Chatbot\Ai;

/**
 * One classification request. `system` is frozen text (instructions and
 * the answer catalogue) with nothing per request in it, so a provider with
 * prompt caching can cache it; the question goes in `user`.
 */
final class DriverRequest
{
    /**
     * @param  ?array<string, mixed>  $schema  the JSON schema the reply must follow, or null for a connection test
     */
    public function __construct(
        public readonly string $apiKey,
        public readonly string $model,
        public readonly string $system,
        public readonly string $user,
        public readonly ?array $schema,
        public readonly int $maxTokens,
        public readonly bool $cacheSystem = true,
        // Claude only: for a key that is not scoped to a workspace.
        public readonly ?string $workspaceId = null,
    ) {}
}
