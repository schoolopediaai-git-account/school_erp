<?php

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One string the application says, and the school's own wording for it.
 *
 * Not scoped to a school: this application serves one school (ADR-012), and
 * the strings are the application's, not a school's record.
 */
class UiText extends Model
{
    use RecordsActivity;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'seen_on' => 'array',
            'has_placeholders' => 'boolean',
        ];
    }

    /** The key a string is stored and looked up under. */
    public static function hash(string $source): string
    {
        return sha1($source);
    }

    /** What the screen shows: the school's wording, or the code's. */
    public function text(): string
    {
        return $this->value ?? $this->source;
    }

    public function isChanged(): bool
    {
        return $this->value !== null && $this->value !== $this->source;
    }

    /** @param  Builder<UiText>  $query */
    public function scopeChanged(Builder $query): void
    {
        $query->whereNotNull('value');
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** The activity log says what was reworded, not a row id. */
    public function activityLabel(): string
    {
        return Str::limit($this->source, 60);
    }
}
