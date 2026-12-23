<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Support\Files\StoredFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A document attached to an admission application. Stored through
 * UploadHandler, like a student's own documents, and of a type from the same
 * school list (student_document_type).
 */
class AdmissionDocument extends Model
{
    use BelongsToSchool, HasLookups, SoftDeletes;

    protected $guarded = [];

    /** @return array<string, array{0: string, 1: string}> */
    public static function lookupAttributes(): array
    {
        return ['type' => ['student_document_type', 'type_id']];
    }

    /** @return BelongsTo<AdmissionApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(AdmissionApplication::class, 'admission_application_id');
    }

    public function typeLabel(): string
    {
        return $this->lookupLabel('type') ?? (string) $this->type;
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->mime, 'image/');
    }

    /** The stored file, for copying onto a student's record. */
    public function storedFile(): StoredFile
    {
        return new StoredFile(
            disk: $this->disk,
            path: $this->path,
            mime: $this->mime,
            extension: $this->extension,
            bytes: (int) $this->bytes,
            originalName: $this->original_name,
            originalBytes: (int) $this->original_bytes,
            originalMime: $this->original_mime,
            width: $this->width,
            height: $this->height,
        );
    }
}
