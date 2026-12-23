<?php

namespace App\Models\SmartClass;

use App\Models\Concerns\SoftDeletesKeepingKeys;
use Database\Factories\SmartClass\SubjectFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A Smart class subject (docs/design/smart-class-elibrary-plan.md 3.3, 6.1),
 * shared by E-library, Games and Quiz, and kept apart from the Academics
 * subjects.
 *
 * Two kinds, by sc_class_id:
 *  - a class subject belongs to one E-library class (elibraryClass()):
 *    Class -> Subject -> Chapter -> Topic, PDFs on a topic or on the whole
 *    chapter. "Mathematics" of Class V and of Class VI are two subjects.
 *  - a general subject (Novel ...) has no class (sc_class_id NULL):
 *    Subject -> optional Chapter -> optional Topic, PDFs on any of the three.
 *
 * is_class_subject is worked out by the database from sc_class_id (a stored
 * generated column) - set sc_class_id, never is_class_subject. On the model
 * it is read from sc_class_id too, so a row just made answers right before
 * it is read back.
 *
 * The name is unique per class, and once among the general subjects
 * (class_scope, name, alive).
 *
 * Lives in the smart class database; created_by and updated_by are the main
 * database's users.id (names from Support\SmartClass\MainNames).
 *
 * @property int $id
 * @property ?int $sc_class_id
 * @property-read int $class_scope
 * @property string $name
 * @property-read bool $is_class_subject
 * @property ?string $short_name
 * @property ?string $colour
 * @property ?string $icon_path the logo on the private disk (E14.1), null = the flat book
 * @property int $sort_order
 * @property bool $is_active
 * @property ?int $created_by
 * @property ?int $updated_by
 * @property ?int $alive
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property ?Carbon $deleted_at
 * @property-read ?ElibraryClass $elibraryClass
 */
class Subject extends Model
{
    /** @use HasFactory<SubjectFactory> */
    use HasFactory, SoftDeletesKeepingKeys;

    /** The name is unique among rows not removed (alive). */
    protected bool $keepsKeysAlive = true;

    protected $connection = 'smartclass';

    protected $table = 'sc_subjects';

    /** Worked out by the database from sc_class_id - never written. */
    public const GENERATED = ['class_scope', 'is_class_subject'];

    protected $guarded = ['id', 'alive', ...self::GENERATED];

    /**
     * A generated column is never sent to the database, even when a row read
     * back carries it (replicate(), a copy) - the database would refuse it.
     */
    protected static function booted(): void
    {
        static::saving(function (Subject $subject) {
            foreach (self::GENERATED as $column) {
                unset($subject->attributes[$column]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'sc_class_id' => 'integer',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'created_by' => 'integer',
            'updated_by' => 'integer',
            'alive' => 'integer',
        ];
    }

    /** @return BelongsTo<ElibraryClass, $this> the E-library class of a class subject */
    public function elibraryClass(): BelongsTo
    {
        return $this->belongsTo(ElibraryClass::class, 'sc_class_id');
    }

    /** @return HasMany<Chapter, $this> */
    public function chapters(): HasMany
    {
        return $this->hasMany(Chapter::class);
    }

    /** @return HasMany<Document, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /** @return Attribute<bool, never> */
    protected function isClassSubject(): Attribute
    {
        return Attribute::get(fn (): bool => $this->sc_class_id !== null);
    }

    public function isGeneral(): bool
    {
        return $this->sc_class_id === null;
    }

    /**
     * Class subjects: those in an E-library class.
     *
     * @param  Builder<Subject>  $query
     * @return Builder<Subject>
     */
    public function scopeClassSubjects(Builder $query): Builder
    {
        return $query->whereNotNull('sc_subjects.sc_class_id');
    }

    /**
     * General subjects: no class.
     *
     * @param  Builder<Subject>  $query
     * @return Builder<Subject>
     */
    public function scopeGeneral(Builder $query): Builder
    {
        return $query->whereNull('sc_subjects.sc_class_id');
    }

    /**
     * Shown to readers.
     *
     * @param  Builder<Subject>  $query
     * @return Builder<Subject>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('sc_subjects.is_active', true);
    }

    /**
     * The class subjects of one E-library class.
     *
     * @param  Builder<Subject>  $query
     * @return Builder<Subject>
     */
    public function scopeForClass(Builder $query, int $elibraryClassId): Builder
    {
        return $query->where('sc_subjects.sc_class_id', $elibraryClassId);
    }

    /**
     * @param  Builder<Subject>  $query
     * @return Builder<Subject>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sc_subjects.sort_order')->orderBy('sc_subjects.name');
    }
}
