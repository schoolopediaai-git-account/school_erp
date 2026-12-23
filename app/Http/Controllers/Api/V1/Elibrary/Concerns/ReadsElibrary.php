<?php

namespace App\Http\Controllers\Api\V1\Elibrary\Concerns;

use App\Models\User;
use App\Support\Access\ElibraryScope;
use Illuminate\Http\Request;
use Laravel\Sanctum\Exceptions\MissingAbilityException;

/**
 * The reader behind an E-library call. The route has already let the token
 * through (licence, then elibrary.view or elibrary.child); this asks the
 * role too - a token may predate the tick being taken away - and the right
 * one for the person: elibrary.child for a parent, elibrary.view for staff
 * and students. Without it `403 missing_ability`.
 */
trait ReadsElibrary
{
    protected function reader(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        $scope = app(ElibraryScope::class);
        $ability = $scope->readAbility($user);

        if ($ability === null || ! $scope->canReadAny($user) || ! $user->tokenCan($ability)) {
            throw new MissingAbilityException([$ability ?? 'elibrary.view']);
        }

        return $user;
    }
}
