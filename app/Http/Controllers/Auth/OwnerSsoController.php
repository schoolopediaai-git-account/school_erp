<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Auth\OwnerSsoToken;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Insidedigit\ErpLicence\License;

/**
 * One-click sign-in from the Owner Portal: the portal posts a signed,
 * single-use token here and the owner lands on the dashboard as the login
 * the token names (contract v1, docs/DEPLOY.md section 6).
 *
 * A form POST, not a link, so the token never reaches history, server logs
 * or a Referer header - and CSRF-exempt because the post comes from the
 * portal's page, not one of ours; the signature is what proves it.
 *
 * Every refusal reads the same to the person, so a probe learns nothing; the
 * reason goes to the log. The licence is asked here by hand: Auth::login()
 * does not fire the Validated event the licence package listens to.
 */
class OwnerSsoController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        // 1. Off unless this school has the portal's public key.
        $publicKey = OwnerSsoToken::publicKey();

        abort_if($publicKey === null, 404);

        $raw = $request->input('token');

        if (! is_string($raw) || $raw === '' || strlen($raw) > 4096) {
            return $this->refuse($request, 'no token');
        }

        // 2-5. The token itself.
        $audiences = array_values(array_unique(array_filter([
            OwnerSsoToken::audience(url('/')),
            OwnerSsoToken::audience((string) config('app.url')),
        ])));

        $token = OwnerSsoToken::verify($raw, $publicKey, $audiences, now()->getTimestamp());

        if (is_string($token)) {
            return $this->refuse($request, $token);
        }

        // 6. Single use: the id is taken before anybody is signed in, so two
        // posts of one token cannot both get through (the unique key decides).
        DB::table('owner_sso_tokens')->where('expires_at', '<', now()->subDay())->delete();

        try {
            $usedId = DB::table('owner_sso_tokens')->insertGetId([
                'jti' => $token->jti,
                'expires_at' => Carbon::createFromTimestamp($token->expiresAt),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->refuse($request, 'token already used', $token);
        }

        // 7. A login that exists and may use the website.
        $user = User::query()->where('email', $token->email)->first();

        if ($user === null || Str::lower($user->email) !== Str::lower($token->email)) {
            return $this->refuse($request, 'no login with this email', $token);
        }

        if (! $user->canUseWeb()) {
            return $this->refuse($request, $user->isBlocked() ? 'login is blocked' : 'login is for the phone app only', $token);
        }

        // 8. The licence, as on every other sign-in. Its sentence is shown:
        // it says what the school has to do, not anything about the token.
        $refusal = app(License::class)->checkAtLogin();

        if ($refusal !== null) {
            Log::warning('Owner Portal sign-in refused: licence', ['jti' => $token->jti, 'email' => $token->email, 'ip' => $request->ip()]);

            return redirect()->route('login')->withErrors(['email' => $refusal]);
        }

        // Whoever was signed in on this browser is replaced, never mixed in.
        Auth::guard('web')->logout();
        $request->session()->invalidate();

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        DB::table('owner_sso_tokens')->where('id', $usedId)->update(['user_id' => $user->id, 'updated_at' => now()]);

        Log::info('Signed in from the Owner Portal', ['user_id' => $user->id, 'jti' => $token->jti, 'ip' => $request->ip()]);

        return redirect()->route('dashboard');
    }

    private function refuse(Request $request, string $reason, ?OwnerSsoToken $token = null): RedirectResponse
    {
        Log::warning('Owner Portal sign-in refused: '.$reason, array_filter([
            'jti' => $token?->jti,
            'email' => $token?->email,
            'ip' => $request->ip(),
        ]));

        return redirect()->route('login')->withErrors([
            'email' => __('This one-click sign-in did not work. Open the school again from the Owner Portal.'),
        ]);
    }
}
