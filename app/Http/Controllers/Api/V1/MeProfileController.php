<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\ChangePasswordRequest;
use App\Http\Requests\Profile\UpdateProfileRequest;
use App\Http\Resources\AccountProfileResource;
use App\Models\User;
use App\Services\AccountProfileService;
use App\Support\Access\Abilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * My profile on the app: the signed-in person's own name, mobile, photograph
 * and password - the same AccountProfileService the web page calls.
 *
 * Reading it and changing the password need no ability, like /auth/me:
 * being signed in is the permission, and the subject is always the token's
 * own user. There is no id in any address here, so nothing to tamper with.
 * Changing the name, mobile or photo needs profile.app-edit (owner,
 * 2026-12-21), or `403 missing_ability`.
 *
 * Not to be confused with /auth/profile, the read-only staff file.
 */
class MeProfileController extends Controller
{
    public function __construct(private readonly AccountProfileService $profiles) {}

    public function show(Request $request): AccountProfileResource
    {
        return new AccountProfileResource($this->user($request));
    }

    public function update(UpdateProfileRequest $request): AccountProfileResource
    {
        $this->mayEdit($request);

        $user = $this->profiles->update($this->user($request), $request->safe()->only(['first_name', 'middle_name', 'last_name', 'name', 'mobile']));

        return new AccountProfileResource($user);
    }

    /** multipart/form-data with `photo`. POST, not PATCH: PHP reads files only from a POST. */
    public function photo(Request $request): AccountProfileResource
    {
        $this->mayEdit($request);

        $request->validate(
            ['photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096']],
            [
                'photo.required' => __('Choose a photo first.'),
                'photo.image' => __('A photo must be a picture — JPG, PNG or WebP.'),
                'photo.mimes' => __('A photo must be a picture — JPG, PNG or WebP.'),
                'photo.max' => __('The photo must be smaller than 4 MB.'),
            ],
        );

        /** @var UploadedFile $file validated above: one image */
        $file = $request->file('photo');

        $user = $this->user($request);
        $this->profiles->setPhoto($user, $file);

        return new AccountProfileResource($user);
    }

    public function removePhoto(Request $request): AccountProfileResource
    {
        $this->mayEdit($request);

        $user = $this->user($request);
        $this->profiles->removePhoto($user);

        return new AccountProfileResource($user);
    }

    public function showPhoto(Request $request): StreamedResponse
    {
        $file = $this->profiles->photoFile($this->user($request));

        abort_unless($file !== null, 404, __('You have no photo yet.'));

        $disk = Storage::disk($file['disk']);

        abort_unless($disk->exists($file['path']), 404);

        return $disk->response($file['path'], null, [
            'Content-Type' => $file['mime'],
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /** This phone stays signed in; every other phone and browser is signed out. */
    public function password(ChangePasswordRequest $request): JsonResponse
    {
        $token = $this->user($request)->currentAccessToken();

        $this->profiles->changePassword(
            $this->user($request),
            (string) $request->string('current_password'),
            (string) $request->string('password'),
            keepTokenId: $token instanceof PersonalAccessToken ? (int) $token->getKey() : null,
        );

        return response()->json(['message' => __('Password changed. This phone stays signed in; every other phone and computer is signed out.')]);
    }

    /** Name, mobile and photo: only with "Edit their own profile on the app". */
    private function mayEdit(Request $request): void
    {
        if (! $this->user($request)->tokenCan(Abilities::PROFILE_APP_EDIT)) {
            throw new MissingAbilityException([Abilities::PROFILE_APP_EDIT]);
        }
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
