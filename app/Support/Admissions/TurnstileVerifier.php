<?php

namespace App\Support\Admissions;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Cloudflare Turnstile, the public admission form's bot check.
 *
 * With no secret configured (local development, the test suite) there is
 * nothing to ask and every request passes - the rate limits and the honeypot
 * still apply. With one, the token the widget put in the form is sent to
 * Cloudflare and only a "success" gets through.
 */
class TurnstileVerifier
{
    public const ENDPOINT = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public function isConfigured(): bool
    {
        return filled(config('services.turnstile.secret'));
    }

    public function siteKey(): ?string
    {
        return $this->isConfigured() ? config('services.turnstile.site_key') : null;
    }

    public function passes(?string $token, ?string $ip = null): bool
    {
        if (! $this->isConfigured()) {
            return true;
        }

        if (blank($token)) {
            return false;
        }

        try {
            $response = Http::asForm()->timeout(10)->post(self::ENDPOINT, array_filter([
                'secret' => config('services.turnstile.secret'),
                'response' => $token,
                'remoteip' => $ip,
            ]));
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return $response->successful() && $response->json('success') === true;
    }
}
