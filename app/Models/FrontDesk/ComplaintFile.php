<?php

namespace App\Models\FrontDesk;

use App\Models\Concerns\BelongsToSchool;
use App\Support\Files\Attachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A file or photo kept with a complaint, on the private uploads disk. */
class ComplaintFile extends Model
{
    use BelongsToSchool;

    /** A letter (PDF, Word) or a photo. Sniffed, never trusted by the name. */
    public const MIMES = Attachment::DOCUMENTS + Attachment::PHOTOS;

    public const MAX_KB = 10240;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['attachment_bytes' => 'integer'];
    }

    public function label(): string
    {
        return Attachment::label($this->attachment_mime, $this->attachment_name, (int) $this->attachment_bytes);
    }

    public function isPhoto(): bool
    {
        return Attachment::isPhoto($this->attachment_mime);
    }

    /** @return BelongsTo<Complaint, $this> */
    public function complaint(): BelongsTo
    {
        return $this->belongsTo(Complaint::class);
    }
}
