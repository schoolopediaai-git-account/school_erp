<?php

namespace App\Services\Chatbot\Ai;

/**
 * The driver for a provider's behaviour code (lookups.maps_to of the
 * `ai_provider` list): the code branches on these built-in behaviours only,
 * never on a list value's name or code.
 */
final class ClassifierDrivers
{
    public const CLAUDE = 'claude';

    public const OPENROUTER = 'openrouter';

    /** @return list<string> */
    public static function behaviours(): array
    {
        return [self::CLAUDE, self::OPENROUTER];
    }

    public function for(?string $behaviour): ?ClassifierDriver
    {
        $class = match ($behaviour) {
            self::CLAUDE => ClaudeDriver::class,
            self::OPENROUTER => OpenRouterDriver::class,
            default => null,
        };

        if ($class === null) {
            return null;
        }

        $driver = app($class);

        return $driver instanceof ClassifierDriver ? $driver : null;
    }
}
