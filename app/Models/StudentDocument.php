<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentDocument extends Model
{
    use BelongsToSchool, HasFactory, HasLookups, RecordsActivity, SoftDeletesKeepingKeys;

    protected $guarded = [];

    /** @return array<string, array{0: string, 1: string}> */
    public static function lookupAttributes(): array
    {
        return ['type' => ['student_document_type', 'type_id']];
    }

    /** "Birth certificate" - the school's name for the type. */
    public function typeLabel(): string
    {
        return $this->lookupLabel('type') ?? (string) $this->type;
    }

    /** Whether this is the student's own photograph. */
    public function isPhoto(): bool
    {
        return app(LookupCatalogue::class)->mapsTo('student_document_type', $this->type) === 'PHOTO';
    }

    /**
     * What the activity log calls a document: its type, "Birth certificate".
     * Uploads and removals show on Students -> Student change log against
     * the student it belongs to.
     */
    public function activityLabel(): string
    {
        return $this->typeLabel();
    }

    /** "Added document Birth certificate", in the log's own words. */
    public function activitySummary(string $event): ?string
    {
        return match ($event) {
            'created' => 'Added document '.$this->typeLabel(),
            'deleted' => 'Removed document '.$this->typeLabel(),
            'restored' => 'Brought back document '.$this->typeLabel(),
            default => null,
        };
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** The only URL this file has: streamed by the app, never from public/. */
    public function url(): string
    {
        return route('files.show', ['document' => $this]);
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime, 'image/');
    }

    /** How much the upload handler saved, as a percentage of the original. */
    public function reductionPercent(): int
    {
        if ($this->original_bytes <= 0) {
            return 0;
        }

        return (int) round((1 - ($this->bytes / $this->original_bytes)) * 100);
    }
}
