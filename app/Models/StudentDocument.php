<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentDocument extends Model
{
    use BelongsToSchool, HasFactory;

    protected $guarded = [];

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
