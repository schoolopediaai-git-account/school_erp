<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Family;
use App\Models\Guardian;
use App\Models\Staff;
use App\Models\User;
use App\Support\Files\UploadHandler;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * My profile: what a signed-in person may change about themselves - their
 * name, mobile, photograph and password - and nothing else (ADR-002: the page
 * and /api/v1/me/* both call this).
 *
 * **Where it is kept depends on who they are.** The login is only how a
 * person signs in; the person is elsewhere when there is one:
 *
 *   - staff:   the staff record (StaffLoginService). Name, mobile and photo
 *              are written there through StaffService, so the staff file,
 *              the directory and the activity log all see the change; the
 *              login's name follows the staff record.
 *   - parent:  their guardian row. A father or mother goes through
 *              StudentService::updateFamily / setParentPhoto, exactly as the
 *              Parents page does, so every child in the family has it.
 *   - account: no person behind the login (a super admin, an office login
 *              never given a staff file) - the user row's own name, phone
 *              and photo columns.
 *
 * Email, role, school and permissions are never written here: they belong to
 * the office's login screens.
 */
class AccountProfileService
{
    public const KIND_STAFF = 'staff';

    public const KIND_PARENT = 'parent';

    public const KIND_ACCOUNT = 'account';

    public function __construct(
        private readonly StaffService $staff,
        private readonly StudentService $students,
        private readonly LoginControlService $control,
        private readonly UploadHandler $uploads,
    ) {}

    // ------------------------------------------------------------ who

    public function kind(User $user): string
    {
        return match (true) {
            $this->staffOf($user) !== null => self::KIND_STAFF,
            $this->guardianOf($user) !== null => self::KIND_PARENT,
            default => self::KIND_ACCOUNT,
        };
    }

    public function staffOf(User $user): ?Staff
    {
        return $user->staff;
    }

    public function guardianOf(User $user): ?Guardian
    {
        return $this->staffOf($user) === null ? $user->guardian : null;
    }

    /**
     * Everything the page and GET /me/profile show, in one shape.
     *
     * @return array{kind: string, name: string, first_name: ?string, middle_name: ?string, last_name: ?string, mobile: ?string, email: string, role: ?string, role_name: ?string, relationship: ?string, employee_code: ?string, has_photo: bool, photo_version: ?string, must_change_password: bool}
     */
    public function details(User $user): array
    {
        $staff = $this->staffOf($user);
        $guardian = $this->guardianOf($user);

        return [
            'kind' => $this->kind($user),
            'name' => $staff?->fullName() ?: ($guardian?->name ?: (string) $user->name),
            'first_name' => $staff?->first_name,
            'middle_name' => $staff?->middle_name,
            'last_name' => $staff?->last_name,
            'mobile' => $this->text($staff ? $staff->mobile : ($guardian ? $guardian->mobile : $user->getAttribute('phone'))),
            'email' => (string) $user->email,
            'role' => $user->role?->code,
            'role_name' => $user->role?->name,
            'relationship' => $guardian?->relationshipLabel(),
            'employee_code' => $staff?->employee_code,
            'has_photo' => $this->photoFile($user) !== null,
            'photo_version' => $this->photoVersion($user),
            'must_change_password' => (bool) $user->getAttribute('must_change_password'),
        ];
    }

    private function text(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }

    // ------------------------------------------------------------ details

    /**
     * Name and mobile. Only the keys given are written - PATCH leaves the rest.
     * Validated already (UpdateProfileRequest::rulesFor).
     *
     * @param  array<string, mixed>  $data
     */
    public function update(User $user, array $data): User
    {
        $data = array_map(fn ($value) => is_string($value) ? trim($value) : $value, $data);

        DB::transaction(function () use ($user, $data) {
            if ($staff = $this->staffOf($user)) {
                $fields = array_intersect_key($data, array_flip(['first_name', 'middle_name', 'last_name', 'mobile']));

                if ($fields !== []) {
                    $staff = $this->staff->update($staff, $fields, $user->id);
                }

                // The staff record is the person; the login is named after it.
                $user->forceFill(['name' => $staff->fullName()])->save();

                return;
            }

            if ($guardian = $this->guardianOf($user)) {
                $this->updateGuardian($guardian, $data, $user);
                $user->forceFill(['name' => $guardian->fresh()?->name ?? $user->name])->save();

                return;
            }

            $changes = [];

            if (($data['name'] ?? '') !== '') {
                $changes['name'] = $data['name'];
            }

            if (array_key_exists('mobile', $data)) {
                $changes['phone'] = $data['mobile'] ?: null;
            }

            $user->forceFill($changes)->save();
        });

        $this->forget($user);

        return $user->refresh();
    }

    /** The person behind the login is read again on the next ask. */
    private function forget(User $user): void
    {
        $user->unsetRelation('staff')->unsetRelation('guardian');
    }

    /** A father or mother through the family, as the Parents page does; anyone else directly. */
    private function updateGuardian(Guardian $guardian, array $data, User $user): void
    {
        $prefix = $this->familyPrefix($guardian);

        if ($prefix !== null) {
            $payload = [
                // Always sent: a missing name would mean "remove this parent".
                "{$prefix}_name" => ($data['name'] ?? '') !== '' ? $data['name'] : $guardian->name,
            ];

            if (array_key_exists('mobile', $data)) {
                $payload["{$prefix}_mobile"] = $data['mobile'];
            }

            $this->students->updateFamily($this->familyOf($guardian), $payload, $user->id);

            return;
        }

        $guardian->update(array_intersect_key($data, array_flip(['name', 'mobile'])));
    }

    /** "father" / "mother" for a parent the family's own columns describe; null otherwise. */
    private function familyPrefix(Guardian $guardian): ?string
    {
        if (! $guardian->family_id || ! $guardian->family) {
            return null;
        }

        return match ($guardian->relationship) {
            'FATHER' => 'father',
            'MOTHER' => 'mother',
            default => null,
        };
    }

    /** Only asked once familyPrefix() has said there is a family. */
    private function familyOf(Guardian $guardian): Family
    {
        return $guardian->family ?? throw new DomainRefusal(__('Your parent record is not linked to a family. Ask the school office.'));
    }

    // ------------------------------------------------------------ photo

    public function setPhoto(User $user, UploadedFile $file): void
    {
        $this->storePhoto($user, $file);
        $this->forget($user);
    }

    private function storePhoto(User $user, UploadedFile $file): void
    {
        if ($staff = $this->staffOf($user)) {
            $type = app(LookupCatalogue::class)->firstMappedTo('staff_document_type', 'PHOTO')
                ?? throw new DomainRefusal(__('The school has no "Photograph" document type for staff. Ask the admin to add one on Settings → Lists.'));

            // A new document on the staff file: the latest photograph is the one shown.
            $this->staff->attachDocument($staff, $type, $file, $user->id);

            return;
        }

        if ($guardian = $this->guardianOf($user)) {
            $prefix = $this->familyPrefix($guardian);

            if ($prefix !== null) {
                $this->students->setParentPhoto($this->familyOf($guardian), strtoupper($prefix), $file);

                return;
            }

            $stored = $this->uploads->store($file, "families/{$guardian->family_id}/photos");
            $guardian->update(['photo_disk' => $stored->disk, 'photo_path' => $stored->path]);

            return;
        }

        // The photograph it replaces stays on disk: nothing removed from a
        // page leaves the school's storage.
        $stored = $this->uploads->store($file, "users/{$user->id}/photo");
        $user->forceFill(['photo_disk' => $stored->disk, 'photo_path' => $stored->path])->save();
    }

    /**
     * Take the photograph off. Unlinked, not erased: for staff every
     * photograph on their file is moved out of the list (soft delete), or the
     * one before it would simply show again.
     */
    public function removePhoto(User $user): void
    {
        $this->unlinkPhoto($user);
        $this->forget($user);
    }

    private function unlinkPhoto(User $user): void
    {
        if ($staff = $this->staffOf($user)) {
            $photoTypes = app(LookupCatalogue::class)->idsMappedTo('staff_document_type', 'PHOTO');

            DB::transaction(fn () => $staff->documents()->whereIn('type_id', $photoTypes)->get()
                ->each(fn ($document) => $this->staff->removeDocument($document)));

            return;
        }

        if ($guardian = $this->guardianOf($user)) {
            $prefix = $this->familyPrefix($guardian);

            $prefix !== null
                ? $this->students->removeParentPhoto($this->familyOf($guardian), strtoupper($prefix))
                : $guardian->update(['photo_disk' => null, 'photo_path' => null]);

            return;
        }

        $user->forceFill(['photo_disk' => null, 'photo_path' => null])->save();
    }

    /**
     * Where this person's photograph is, or null - what the photo routes stream.
     *
     * @return array{disk: string, path: string, mime: string}|null
     */
    public function photoFile(User $user): ?array
    {
        if ($staff = $this->staffOf($user)) {
            $photo = $staff->photo;

            return $photo ? ['disk' => (string) $photo->disk, 'path' => (string) $photo->path, 'mime' => (string) $photo->mime] : null;
        }

        if ($guardian = $this->guardianOf($user)) {
            return $guardian->hasPhoto()
                ? ['disk' => (string) ($guardian->photo_disk ?: config('uploads.disk', 'local')), 'path' => (string) $guardian->photo_path, 'mime' => 'image/webp']
                : null;
        }

        $path = $user->getAttribute('photo_path');

        return $path
            ? ['disk' => (string) ($user->getAttribute('photo_disk') ?: config('uploads.disk', 'local')), 'path' => (string) $path, 'mime' => 'image/webp']
            : null;
    }

    /** Changes whenever the photograph does, so a browser never shows the old one. */
    private function photoVersion(User $user): ?string
    {
        $file = $this->photoFile($user);

        return $file ? substr(md5($file['path']), 0, 10) : null;
    }

    /** For the website: the avatar in the top bar and the page itself. */
    public function photoUrl(User $user): ?string
    {
        $version = $this->photoVersion($user);

        return $version ? route('profile.photo', ['v' => $version]) : null;
    }

    // ------------------------------------------------------------ password

    /**
     * A new password, after the current one is proved. This browser (or this
     * phone) stays signed in; every other one is signed out, and every other
     * phone's token is deleted.
     *
     * @throws DomainRefusal when the current password is wrong
     */
    public function changePassword(User $user, string $current, string $new, ?string $keepSessionId = null, ?int $keepTokenId = null): void
    {
        // Five wrong guesses a minute, on the page and the app alike: an
        // unattended signed-in computer must not become a way to find out
        // the password by trying.
        $key = 'profile-password:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new DomainRefusal(__('Too many wrong tries. Wait :seconds seconds and try again.', ['seconds' => RateLimiter::availableIn($key)]), 'current_password');
        }

        if (! Hash::check($current, (string) $user->password)) {
            RateLimiter::hit($key);

            throw new DomainRefusal(__('That is not your current password. Type it again.'), 'current_password');
        }

        RateLimiter::clear($key);

        DB::transaction(function () use ($user, $new, $keepSessionId, $keepTokenId) {
            $user->forceFill(['password' => Hash::make($new)]);

            // Staff logins may be made with "change it on first sign-in"
            // (the staff logins page owns that column); changing it here is
            // exactly that, so the flag is cleared when the column exists.
            if (array_key_exists('must_change_password', $user->getAttributes())) {
                $user->forceFill(['must_change_password' => false]);
            }

            $user->save();

            $this->control->signOutOthers($user, $keepSessionId, $keepTokenId);
        });
    }
}
