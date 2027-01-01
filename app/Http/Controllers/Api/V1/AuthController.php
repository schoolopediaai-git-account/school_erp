<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\LoginRequest;
use App\Models\Student;
use App\Models\User;
use App\Services\DeviceService;
use App\Support\Access\Abilities;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use App\Support\Access\ViewAs;
use App\Support\Context\SchoolContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Insidedigit\ErpLicence\License;

/**
 * Tokens for the mobile apps (ADR-003).
 *
 * The screens do not come through here - they use the session guard, an
 * HttpOnly cookie and CSRF, and a token in a browser was explicitly rejected
 * because an XSS on the fee screen could read it.
 *
 * A token is minted with exactly the abilities the account's role allows
 * before the licence has its say (Abilities::granted); the licence is applied
 * to the token on every request (User::tokenCan), so a module switched on in
 * the License Admin reaches a phone already signed in, and one switched off
 * stops it at once.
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

        // The office may have closed this door (Staff -> Login access).
        if (! $user->canUseApp()) {
            throw ValidationException::withMessages([
                'email' => $user->isBlocked()
                    ? __('This login has been blocked. Ask the school office.')
                    : __('This login is for the School ERP only. Ask the school office if you need the app.'),
            ]);
        }

        $abilities = Abilities::granted($user);

        if ($abilities === []) {
            throw ValidationException::withMessages([
                'email' => __('This account has no role, so it can do nothing yet. Ask the office.'),
            ]);
        }

        // Always a staff token for staff (Abilities::granted ignores the
        // view). The answer below follows X-View like every other request,
        // so an app that signs in again while on Parent gets the parent face.
        $token = $user->createToken($request->string('device_name'), $abilities);
        $header = $request->header(ViewAs::HEADER);
        $viewAs = app(ViewAs::class);
        $viewAs->apply($user, is_string($header) ? strtolower(trim($header)) : null);
        $profile = self::profile($user);
        $viewAs->clear();

        return response()->json([
            'data' => [
                'token' => $token->plainTextToken,
                'user' => $profile,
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

    /**
     * The phone was lost: every token this account holds is revoked, and
     * every phone registered for its push notifications is forgotten.
     */
    public function logoutEverywhere(Request $request, DeviceService $devices): JsonResponse
    {
        $request->user()->tokens()->delete();
        $devices->forgetAll($request->user());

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
        $asParent = app(ViewAs::class)->isParent($user);
        $session = app(SchoolContext::class)->defaultSession();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            // In the app's Parent view, the parent role - as a parent's own login.
            'role' => $asParent ? 'parent' : $user->role?->code,
            // A member of staff linked to a parent record with a child here:
            // the app offers the Staff / Parent switch, and sends
            // X-View: parent on every request while on Parent (ViewAs).
            'can_switch' => ViewAs::canSwitch($user),
            // Which face this request was answered as: "parent" for a
            // parent's own login and for staff in the Parent view, else "staff".
            'view' => app(TeachingScope::class)->isParent($user) ? ViewAs::PARENT : ViewAs::STAFF,
            // Still on the shared first password: every other endpoint
            // answers 403 password_change_required until the app sends a
            // new one to POST /me/password (EnsurePasswordChanged).
            'must_change_password' => $user->mustChangePassword(),
            'abilities' => Abilities::for($user),
            // The app's "licence ending" banner (Support\License).
            'license' => app(License::class)->current()->forApp(),
            'staff' => $staff ? [
                'id' => $staff->id,
                'employee_code' => $staff->employee_code,
                'post' => $staff->postLabel(),
                'is_teaching' => (bool) $staff->is_teaching,
            ] : null,
            // The session the app works in, {id, name}: always the school
            // default, never the user's pick on the website (SchoolContext).
            // Null only for a school with no session yet.
            'session' => $session ? ['id' => (int) $session->id, 'name' => (string) $session->name] : null,
            // A parent's login, told apart without reading a role name: the
            // app opens the parent screens on this (ParentScope). A member of
            // staff who is also a parent at the school is read as staff,
            // except in the app's Parent view.
            'is_parent' => $isParent = app(TeachingScope::class)->isParent($user),
            // The child switcher: every child of the family, whatever class -
            // only this parent's own. Empty for staff.
            'children' => $isParent ? self::children($user) : [],
        ];
    }

    /**
     * The parent's children, by first name. `class` / `section` are where the
     * child sits this session - null for a child with no class this session.
     *
     * @return list<array<string, mixed>>
     */
    private static function children(User $user): array
    {
        return app(ParentScope::class)->onStudents(Student::query(), $user)
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'photo'])
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get()
            ->map(fn (Student $student) => [
                'id' => (int) $student->id,
                'name' => $student->fullName(),
                'admission_no' => $student->admission_no,
                'photo_url' => $student->photo ? route('api.students.photo', $student) : null,
                'class' => $student->currentEnrollment?->schoolClass ? [
                    'id' => (int) $student->currentEnrollment->schoolClass->id,
                    'code' => $student->currentEnrollment->schoolClass->code,
                    'name' => $student->currentEnrollment->schoolClass->name,
                ] : null,
                'section' => $student->currentEnrollment?->section ? [
                    'id' => (int) $student->currentEnrollment->section->id,
                    'name' => $student->currentEnrollment->section->name,
                ] : null,
                'roll_no' => $student->currentEnrollment?->roll_no !== null ? (string) $student->currentEnrollment->roll_no : null,
            ])
            ->values()
            ->all();
    }
}
