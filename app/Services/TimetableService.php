<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Timetable;
use App\Models\TimetableEntry;
use App\Support\Context\SchoolContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The routine that is running, and the drafts waiting to replace it.
 *
 * Reading a timetable and publishing one live here; building one is
 * TimetableGenerator. Publishing never overwrites: the routine in force is
 * archived with the day the new one starts, so "what did Class VI run in
 * August" stays answerable (ADR-011).
 */
class TimetableService
{
    public function __construct(private readonly SchoolContext $context) {}

    /** The routine in force today, if there is one. */
    public function current(): ?Timetable
    {
        return Timetable::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->published()
            ->whereDate('effective_from', '<=', today())
            ->orderByDesc('effective_from')->orderByDesc('id')
            ->first();
    }

    /** A routine published to start later, if one is waiting. */
    public function upcoming(): ?Timetable
    {
        return Timetable::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->published()
            ->whereDate('effective_from', '>', today())
            ->orderBy('effective_from')
            ->first();
    }

    public function draft(): ?Timetable
    {
        return Timetable::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->draft()
            ->latest('id')
            ->first();
    }

    /** Every version this session, newest first. */
    public function versions(): Collection
    {
        return Timetable::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->orderByRaw("field(status, 'DRAFT', 'PUBLISHED', 'ARCHIVED')")
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Put a draft into service from a date. Anything running is archived from
     * that day; the old rows stay exactly as they were.
     */
    public function publish(Timetable $timetable, CarbonInterface $from, ?int $userId = null): Timetable
    {
        if (! $timetable->isDraft()) {
            throw new DomainRefusal(__('Only a draft can be published.'));
        }

        if ($timetable->entries()->count() === 0) {
            throw new DomainRefusal(__('This draft has no periods in it yet.'));
        }

        return DB::transaction(function () use ($timetable, $from, $userId) {
            Timetable::query()
                ->where('academic_session_id', $timetable->academic_session_id)
                ->published()
                ->whereKeyNot($timetable->id)
                ->update(['status' => Timetable::ARCHIVED]);

            $timetable->update([
                'status' => Timetable::PUBLISHED,
                'effective_from' => $from->toDateString(),
                'published_at' => now(),
                'published_by' => $userId,
            ]);

            return $timetable->fresh();
        });
    }

    public function discard(Timetable $timetable): void
    {
        if ($timetable->isPublished()) {
            throw new DomainRefusal(__('A running timetable cannot be thrown away. Publish another one over it.'));
        }

        DB::transaction(fn () => $timetable->delete());
    }

    /**
     * One section's week: [weekday][period] => entry.
     *
     * @return array<int, array<int, TimetableEntry>>
     */
    public function sectionGrid(Timetable $timetable, SchoolClass $class, ?Section $section): array
    {
        $entries = $timetable->entries()
            ->where('school_class_id', $class->id)
            ->when($section, fn ($q) => $q->where('section_id', $section->id), fn ($q) => $q->whereNull('section_id'))
            ->with(['subject', 'staff.photo', 'room'])
            ->get();

        return $this->bySlot($entries);
    }

    /**
     * One teacher's week: [weekday][period] => entry.
     *
     * @return array<int, array<int, TimetableEntry>>
     */
    public function teacherGrid(Timetable $timetable, Staff $staff): array
    {
        $entries = $timetable->entries()
            ->where('staff_id', $staff->id)
            ->with(['subject', 'schoolClass', 'section', 'room'])
            ->get();

        return $this->bySlot($entries);
    }

    /** @param  Collection<int, TimetableEntry>  $entries */
    private function bySlot(Collection $entries): array
    {
        $grid = [];

        foreach ($entries as $entry) {
            $grid[$entry->weekday][$entry->period_no] = $entry;
        }

        return $grid;
    }

    /**
     * Every section in a timetable with how full its week is - the review
     * screen's list, and what says "3 free periods" on a class.
     *
     * @return Collection<int, array{class: SchoolClass, section: ?Section, label: string, placed: int, free: int, capacity: int}>
     */
    public function sectionSummary(Timetable $timetable, TimetableSetupService $setup): Collection
    {
        $counts = $timetable->entries()
            ->selectRaw('school_class_id, section_id, count(*) as n')
            ->groupBy('school_class_id', 'section_id')
            ->get()
            ->keyBy(fn ($r) => $r->school_class_id.'-'.($r->section_id ?? 0));

        return SchoolClass::query()->where('is_active', true)->ordered()->get()
            ->flatMap(function (SchoolClass $class) use ($counts, $setup) {
                $capacity = $setup->scheduleFor($class)?->weekPeriods() ?? 0;
                $sections = $class->sections()->wherePivot('is_active', true)->get();

                return ($sections->isEmpty() ? collect([null]) : $sections)->map(function (?Section $section) use ($class, $counts, $capacity) {
                    $placed = (int) ($counts->get($class->id.'-'.($section?->id ?? 0))?->n ?? 0);

                    return [
                        'class' => $class,
                        'section' => $section,
                        'label' => $class->code.($section ? ' / '.$section->name : ''),
                        'placed' => $placed,
                        'free' => max(0, $capacity - $placed),
                        'capacity' => $capacity,
                    ];
                });
            })
            ->values();
    }

    /** Teachers with periods in this timetable, and how their week sits. */
    public function teacherWeeks(Timetable $timetable): Collection
    {
        return $timetable->entries()
            ->selectRaw('staff_id, weekday, count(*) as n')
            ->whereNotNull('staff_id')
            ->groupBy('staff_id', 'weekday')
            ->get()
            ->groupBy('staff_id')
            ->map(fn ($rows) => [
                'total' => (int) $rows->sum('n'),
                'busiest' => (int) $rows->max('n'),
                'days' => $rows->count(),
            ]);
    }
}
