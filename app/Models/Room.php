<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A place a period happens: a classroom, a lab, the ground. The kind is what
 * a subject asks for ("Science practical needs a science lab"), so the
 * generator can find one free.
 *
 * Kinds are a list the school manages (Settings -> Lists -> Room kinds): a
 * "Music room" is matched as itself. Each says what it looks like - the
 * built-in kind for its icon, and whether it is a classroom a section can
 * call home.
 */
class Room extends Model
{
    use BelongsToSchool, HasLookups, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    /** The built-in kinds a school's own kind can look like. */
    public const KINDS = ['CLASSROOM', 'SCIENCE_LAB', 'COMPUTER_LAB', 'LIBRARY', 'GROUND', 'ACTIVITY', 'HALL'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'capacity' => 'integer'];
    }

    /**
     * `kind` reads and writes the school's room kind by code.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function lookupAttributes(): array
    {
        return ['kind' => ['room_kind', 'kind_id']];
    }

    /** The built-in kinds, as a person reads them. @return array<string, string> */
    public static function builtInKinds(): array
    {
        return [
            'CLASSROOM' => __('Classroom'),
            'SCIENCE_LAB' => __('Science lab'),
            'COMPUTER_LAB' => __('Computer lab'),
            'LIBRARY' => __('Library'),
            'GROUND' => __('Playground'),
            'ACTIVITY' => __('Activity room'),
            'HALL' => __('Hall'),
        ];
    }

    /** The school's room kinds, active ones. @return array<string, string> */
    public static function kinds(): array
    {
        return app(LookupCatalogue::class)->options('room_kind');
    }

    public function kindLabel(): string
    {
        return $this->lookupLabel('kind') ?? (string) $this->kind;
    }

    /** The built-in kind it looks like - CLASSROOM, SCIENCE_LAB... */
    public function looksLike(): ?string
    {
        return app(LookupCatalogue::class)->mapsTo('room_kind', $this->kind);
    }

    /** A room a section can call home. */
    public function isClassroom(): bool
    {
        return $this->looksLike() === 'CLASSROOM';
    }

    public function scopeOrdered(Builder $query): Builder
    {
        $classrooms = app(LookupCatalogue::class)->idsMappedTo('room_kind', 'CLASSROOM');

        return $query
            ->when($classrooms, fn (Builder $q) => $q->orderByRaw('kind_id in ('.implode(',', array_map('intval', $classrooms)).') desc'))
            ->orderBy('name');
    }
}
