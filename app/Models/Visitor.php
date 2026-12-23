<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use App\Services\VisitorService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One visit in the visitor book (front-desk-module.md §5; M23-29). Written
 * only through VisitorService.
 *
 * in_at / out_at are on the school's clock (IST, app.timezone - no UTC
 * anywhere, owner 2026-11-17); visited_on is the date of in_at. Only the
 * last 4 characters of an ID number are ever held (id_proof_last4).
 *
 * @property int $id
 * @property int $school_id
 * @property string $name
 * @property ?string $mobile
 * @property int $people_count
 * @property ?int $visitor_type_id
 * @property int $purpose_id
 * @property ?int $meet_staff_id
 * @property ?int $student_id
 * @property ?string $id_proof_last4
 * @property ?string $photo_disk
 * @property ?string $photo_path
 * @property Carbon $visited_on
 * @property Carbon $in_at
 * @property ?Carbon $out_at
 * @property ?string $note
 * @property ?int $created_by
 */
class Visitor extends Model
{
    use BelongsToSchool, RecordsActivity, SoftDeletesKeepingKeys;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'visited_on' => 'date',
            'in_at' => 'datetime',
            'out_at' => 'datetime',
            'people_count' => 'integer',
        ];
    }

    /** @return BelongsTo<Lookup, $this> */
    public function purpose(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'purpose_id');
    }

    /**
     * Who the visitor is (the visitor_type list); null on visits written
     * before the list existed.
     *
     * @return BelongsTo<Lookup, $this>
     */
    public function visitorType(): BelongsTo
    {
        // withTrashed: a value taken off the list still names the visits that hold it.
        return $this->belongsTo(Lookup::class, 'visitor_type_id')->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function meetStaff(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'meet_staff_id');
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<AcademicSession, $this> */
    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isInside(): bool
    {
        return $this->out_at === null;
    }

    public function hasPhoto(): bool
    {
        return $this->photo_path !== null;
    }

    /** The photo, through the route that checks who is asking; cache-busted on change. */
    public function photoUrl(): ?string
    {
        return $this->hasPhoto()
            ? route('frontdesk.visitors.photo', ['visitor' => $this->id, 'v' => $this->updated_at?->timestamp])
            : null;
    }

    /** "10:05" - the in time on the school's clock. */
    public function inLabel(): string
    {
        return $this->in_at->copy()->timezone(VisitorService::TZ)->format('H:i');
    }

    public function outLabel(): ?string
    {
        return $this->out_at?->copy()->timezone(VisitorService::TZ)->format('H:i');
    }

    /** "4:35 pm" - a time on the school's clock, as the gate app says it. */
    public function clockLabel(?Carbon $at): ?string
    {
        return $at?->copy()->timezone(VisitorService::TZ)->format('g:i a');
    }

    /** Minutes inside: to the out time, or to now while still inside. */
    public function minutesInside(): int
    {
        return max(0, (int) $this->in_at->diffInMinutes($this->out_at ?? now(), true));
    }

    /** "45 min", "2 h 10 min". */
    public function durationLabel(): string
    {
        $minutes = $this->minutesInside();

        return $minutes < 60
            ? __(':m min', ['m' => $minutes])
            : ($minutes % 60 === 0
                ? __(':h h', ['h' => intdiv($minutes, 60)])
                : __(':h h :m min', ['h' => intdiv($minutes, 60), 'm' => $minutes % 60]));
    }

    /** What the activity log calls a visit. */
    public function activityLabel(): string
    {
        return $this->name.' ('.$this->visited_on->format('d/m/Y').')';
    }
}
