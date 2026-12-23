<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use App\Support\Files\Attachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One piece of homework set to one class-section. Written only through
 * HomeworkService.
 */
class Homework extends Model
{
    use BelongsToSchool, BelongsToSession, SoftDeletesKeepingKeys;

    protected $table = 'homeworks';

    /** What may be attached: a PDF or a Word file, sniffed rather than trusted. */
    public const ATTACHMENT_MIMES = Attachment::DOCUMENTS;

    public const MAX_ATTACHMENT_KB = 10240;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'assigned_on' => 'date',
            'due_on' => 'date',
            'attachment_bytes' => 'integer',
        ];
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    /** @return BelongsTo<Section, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The children marked done by their parents. Read it through
     * HomeworkService, which knows who is still in the section.
     *
     * @return HasMany<HomeworkCompletion, $this>
     */
    public function completions(): HasMany
    {
        return $this->hasMany(HomeworkCompletion::class);
    }

    public function hasAttachment(): bool
    {
        return $this->attachment_path !== null;
    }

    /** "VI / A" */
    public function classLabel(): string
    {
        return trim(($this->schoolClass?->code ?? '').' / '.($this->section?->name ?? ''), ' /');
    }

    /** "PDF · 240 KB", or null with nothing attached. */
    public function attachmentLabel(): ?string
    {
        if (! $this->hasAttachment()) {
            return null;
        }

        return Attachment::label($this->attachment_mime, $this->attachment_name, (int) $this->attachment_bytes);
    }
}
