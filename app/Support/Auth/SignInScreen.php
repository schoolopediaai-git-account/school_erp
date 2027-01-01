<?php

namespace App\Support\Auth;

use App\Services\AppearanceService;
use App\Support\Context\SchoolContext;

/**
 * What the sign-in screen says and shows, in one place: the web page
 * (auth/login.blade.php, the auth layout's school band) and the phone app
 * (`GET /api/v1/sign-in`) both read it, so a school renamed or a logo
 * uploaded in Settings, or a sentence reworded here, reaches both at once.
 *
 * Nothing in it is personal - it is shown before anybody has signed in.
 */
class SignInScreen
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly AppearanceService $appearance,
    ) {}

    /**
     * The words on the screen, translated.
     *
     * @return array<string, string>
     */
    public static function texts(): array
    {
        return [
            'title' => __('Sign in'),
            'lead' => __('Please use the login credentials provided by your school.'),
            'email' => __('Email address'),
            'password' => __('Password'),
            'submit' => __('Sign in'),
            'error_title' => __('Could not sign in'),
            'help' => __('Trouble signing in? Contact your school office to reset your login credentials.'),
        ];
    }

    /**
     * Whose system this is: the school's name, its logo (or the first letter
     * when none is uploaded) and the facts under the name.
     *
     * @return array{name: string, initial: string, logo_url: string|null, facts: list<string>}
     */
    public function school(): array
    {
        $school = $this->context->school();
        $name = $school?->name ?? (string) config('app.name');

        return [
            'name' => $name,
            'initial' => (string) str($name)->substr(0, 1)->upper(),
            // Versioned like the web's <img>: the file is cached for an hour,
            // so a replaced logo needs a new address to show at once.
            'logo_url' => $school?->hasLogo()
                ? route('api.sign-in.logo', ['v' => $school->updated_at?->timestamp])
                : null,
            'facts' => $school?->identityFacts() ?? [],
        ];
    }

    /**
     * The whole screen, for the app.
     *
     * `look` is what a device that has never signed in sees - the web's
     * sign-in look without its cookie. A device that has signed in before
     * keeps its own last look, as the browser does.
     *
     * @return array<string, mixed>
     */
    public function forApp(): array
    {
        return [
            'school' => $this->school(),
            'look' => $this->appearance->signInLook(null),
            'texts' => self::texts(),
        ];
    }
}
