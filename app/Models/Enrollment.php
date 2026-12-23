<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use App\Services\LwtcService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A student's class and section for one session. First-class on purpose (6.2):
 * a student is a permanent identity, their class is not.
 */
class Enrollment extends Model
{
    use BelongsToSchool, BelongsToSession, HasFactory, HasLookups, RecordsActivity;

    protected $guarded = [];

    /**
     * An import writes the student first and the enrolment after: a student
     * who came in as LWTC has their enrolment taken off the roll here, as
     * Mark as LWTC would (LwtcService::follow).
     */
    protected static function booted(): void
    {
        static::created(function (Enrollment $enrollment) {
            if ($enrollment->status === LwtcService::STATUS) {
                return;
            }

            $student = Student::query()->find($enrollment->student_id);

            if ($student !== null && $student->status === LwtcService::STATUS) {
                app(LwtcService::class)->follow($student);
            }
        });
    }

    /**
     * On the roll (owner, 2026-11-24): the one rule every student count uses
     * - an ACTIVE enrolment (of $sessionId when given) of a student not
     * removed, whose status is not LWTC or TC taken (TRANSFERRED). Dashboard,
     * attendance, the app, the chatbot and Class/Section master all count
     * this, so they show the same number.
     *
     * @param  Builder<Enrollment>  $query
     */
    public function scopeOnRoll($query, ?int $sessionId = null): void
    {
        $lookups = app(LookupCatalogue::class);
        $gone = [
            ...$lookups->idsMappedTo('student_status', 'LWTC'),
            ...$lookups->idsMappedTo('student_status', 'TRANSFERRED'),
        ];

        $query->where($query->qualifyColumn('status'), 'ACTIVE')
            ->when($sessionId !== null, fn ($q) => $q->where($query->qualifyColumn('academic_session_id'), $sessionId))
            // whereHas leaves out a removed (soft-deleted) student.
            ->whereHas('student', fn ($s) => $s->where(fn ($w) => $w->whereNull('status_id')->orWhereNotIn('status_id', $gone ?: [0])));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function lookupAttributes(): array
    {
        return [
            'stream_code' => ['stream', 'stream_id'],
            'house_code' => ['house', 'house_id'],
        ];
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

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    /** @return BelongsTo<FeeChart, $this> the fee chart the student follows this session; null = the class's main chart */
    public function feeChart(): BelongsTo
    {
        return $this->belongsTo(FeeChart::class, 'fee_chart_id');
    }

    /**
     * The stream (Science, Commerce, Arts...) - a row of Settings -> Lists,
     * joined by stream_id, so a renamed stream shows its new name everywhere.
     *
     * @return BelongsTo<Lookup, $this>
     */
    public function stream(): BelongsTo
    {
        // withTrashed: a stream removed from the list still names the students on it.
        return $this->belongsTo(Lookup::class, 'stream_id')->withTrashed();
    }

    /** @return BelongsTo<Section, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /** What the register shows: "VI / A". */
    public function classLabel(): string
    {
        $class = $this->schoolClass?->code;

        if (! $class) {
            return '—';
        }

        $section = $this->section?->name;

        return $section ? "{$class} / {$section}" : $class;
    }
}
