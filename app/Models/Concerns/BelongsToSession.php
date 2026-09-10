<?php

namespace App\Models\Concerns;

use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Model;

/**
 * Academic records carry academic_session_id and default to the current
 * session on create. There is deliberately no global scope here: "last year's
 * attendance" and "last year's marksheet" are ordinary requests, and a scope
 * would make them the awkward path.
 */
trait BelongsToSession
{
    public static function bootBelongsToSession(): void
    {
        static::creating(function (Model $model) {
            if ($model->getAttribute('academic_session_id') === null) {
                $model->setAttribute('academic_session_id', app(SchoolContext::class)->sessionId());
            }
        });
    }
}
