<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\LoginRequest;
use App\Models\User;
use App\Support\Access\Abilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Tokens for the mobile apps (ADR-003).
 *
 * The screens do not come through here - they use the session guard, an
 * HttpOnly cookie and CSRF, and a token in a browser was explicitly rejected
 * because an XSS on the fee screen could read it.
 *
 * A token is minted with exactly the abilities the account's role allows
 * (Support\Access\Abilities), so a stolen phone carries no more than the
 * person did, and a narrower token can be issued deliberately later.
 */
class AuthController extends Controller
{
    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::query()->where('email', $request->string('email'))->first();

        // One message for a wrong address and a wrong password alike: telling
        // them apart is how somebody learns which staff emails are real.
        if (! $user || ! Hash::check($request->string('password'), $user->password)) {
            throw ValidationException::withMessages([
                'email' => __('Those details do not match any account.'),
            ]);
        }

        $abilities = Abilities::for($user);

        if ($abilities === []) {
            throw ValidationException::withMessages([
                'email' => __('This account has no role, so it can do nothing yet. Ask the office.'),
            ]);
        }

        $token = $user->createToken($request->string('device_name'), $abilities);

        return response()->json([
            'data' => [
                'token' => $token->plainTextToken,
                'user' => self::profile($user),
            ],
        ], 201);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => self::profile($request->user())]);
    }

    /** Sign out this device only. The others stay signed in. */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => __('Signed out on this device.')]);
    }

    /** The phone was lost: every token this account holds is revoked. */
    public function logoutEverywhere(Request $request): JsonResponse
    {
        $request->user()->tokens()->delete();

        return response()->json(['message' => __('Signed out everywhere.')]);
    }

    /**
     * Who the caller is and what they may do - the one shape both login and
     * /auth/me return, so a client has a single parser.
     *
     * @return array<string, mixed>
     */
    private static function profile(User $user): array
    {
        $staff = $user->staff;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role?->code,
            'abilities' => Abilities::for($user),
            'staff' => $staff ? [
                'id' => $staff->id,
                'employee_code' => $staff->employee_code,
                'post' => $staff->postLabel(),
                'is_teaching' => (bool) $staff->is_teaching,
            ] : null,
        ];
    }
}
