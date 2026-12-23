<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Services\AccountProfileService;
use App\Support\Access\Abilities;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in person's own editable profile (GET/PATCH /api/v1/me/profile).
 *
 * Domain-shaped: who they are, what they may change (name, mobile, photo) and
 * what only the office may change (email, role) - not the layout of any one
 * screen. `kind` says where the details are kept, and so which name fields a
 * client sends back: staff send first/middle/last, everyone else `name`.
 *
 * @mixin User
 */
class AccountProfileResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $this->resource;
        $details = app(AccountProfileService::class)->details($user);

        return [
            'id' => $user->id,
            'kind' => $details['kind'],
            'name' => $details['name'],
            'first_name' => $details['first_name'],
            'middle_name' => $details['middle_name'],
            'last_name' => $details['last_name'],
            'mobile' => $details['mobile'],
            'email' => $details['email'],
            'role' => $details['role'],
            'role_name' => $details['role_name'],
            'relationship' => $details['relationship'],
            'employee_code' => $details['employee_code'],
            // Null when there is none: show the initial, not a broken image.
            // A private file - the request for it carries the bearer token.
            'photo_url' => $details['has_photo'] ? route('api.me.profile.photo', ['v' => $details['photo_version']]) : null,
            'must_change_password' => $details['must_change_password'],
            // What this endpoint will accept, so a client never offers more.
            // Nothing without "Edit their own profile on the app" (owner,
            // 2026-12-21): My profile is then read only.
            'editable' => match (true) {
                ! $user->tokenCan(Abilities::PROFILE_APP_EDIT) => [],
                $details['kind'] === AccountProfileService::KIND_STAFF => ['first_name', 'middle_name', 'last_name', 'mobile', 'photo'],
                default => ['name', 'mobile', 'photo'],
            },
        ];
    }
}
