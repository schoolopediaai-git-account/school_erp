<?php

namespace App\Support\Diagnostics;

use Throwable;

/**
 * Reads OPcache's state without ever throwing.
 *
 * On shared hosting opcache_get_status() is often switched off
 * (disable_functions) or limited to some scripts (opcache.restrict_api); it
 * then returns false with a warning, which Laravel turns into an exception.
 * Every reading here is wrapped, so the Server check page always renders.
 * Swapped for a fake in tests.
 */
class OpcacheProbe
{
    public function loaded(): bool
    {
        try {
            return extension_loaded('Zend OPcache');
        } catch (Throwable) {
            return false;
        }
    }

    public function ini(string $key): ?string
    {
        try {
            $value = ini_get($key);

            return $value === false ? null : (string) $value;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * opcache_get_status(false), or why it could not be read.
     *
     * @return array{status: ?array<string, mixed>, reason: ?string}
     */
    public function status(): array
    {
        if (! function_exists('opcache_get_status')) {
            return ['status' => null, 'reason' => __('opcache_get_status() is not available on this server (disabled or OPcache not loaded).')];
        }

        try {
            $status = @opcache_get_status(false);
        } catch (Throwable $e) {
            return ['status' => null, 'reason' => __('opcache_get_status() refused: :reason', ['reason' => mb_substr($e->getMessage(), 0, 160)])];
        }

        if (! is_array($status)) {
            return ['status' => null, 'reason' => __('opcache_get_status() gave no answer (often opcache.restrict_api on shared hosting).')];
        }

        return ['status' => $status, 'reason' => null];
    }
}
