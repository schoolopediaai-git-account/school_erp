<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class School extends Model
{
    use HasFactory;

    protected $guarded = [];

    /** @return HasMany<AcademicSession, $this> */
    public function academicSessions(): HasMany
    {
        return $this->hasMany(AcademicSession::class);
    }

    public function hasLogo(): bool
    {
        return $this->logo_path !== null;
    }

    /** Single line for a letterhead: city, state, PIN. */
    public function locality(): string
    {
        return collect([$this->city, $this->state, $this->pin])->filter()->implode(', ');
    }
}
