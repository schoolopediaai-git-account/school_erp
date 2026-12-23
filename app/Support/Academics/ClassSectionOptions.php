<?php

namespace App\Support\Academics;

use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;

/**
 * The Class and Section dropdowns, the same on every screen: the classes in
 * school order, and then the sections of the chosen class only - none until
 * a class is picked. Two dropdowns, never one combined list.
 *
 * Pass a user to narrow both to what they teach (TeachingScope); leave it
 * out on a screen that is not about one teacher's own classes (fees, the
 * office's reports).
 *
 * A screen clears its Section the moment its Class changes; this class only
 * says what each dropdown offers.
 */
final class ClassSectionOptions
{
    public function __construct(
        private readonly TeachingScope $scope,
        private readonly SchoolContext $context,
    ) {}

    /** @return array<int, string> class id => name, in school order - only the classes the school still runs */
    public function classes(?User $for = null): array
    {
        $ids = $for === null ? null : $this->scope->classIds($for);

        return SchoolClass::query()
            ->where('is_active', true)
            ->when($ids !== null, fn ($q) => $q->whereKey($ids ?: [0]))
            ->ordered()
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * The sections the class runs now (a section switched off for it is left
     * out), by name; none without a class.
     *
     * @return array<int, string> section id => name
     */
    public function sections(?int $classId, ?User $for = null): array
    {
        if (! $classId) {
            return [];
        }

        return SchoolClass::query()->with('sections')->find($classId)?->sections
            ->where('pivot.is_active', true)
            ->when($for !== null, fn ($sections) => $sections->filter(
                fn ($section) => $this->scope->allowsSection($for, $classId, $section->id),
            ))
            ->pluck('name', 'id')
            ->all() ?? [];
    }

    /**
     * The Stream dropdown: the streams (Science, Commerce, Arts...) the
     * class's - or the section's - active students are on this session, by
     * name. Empty for a class without streams, so a screen shows the
     * dropdown only where there is something to pick (XI and XII).
     *
     * @return array<int, string> stream id => name
     */
    public function streams(?int $classId, ?int $sectionId = null): array
    {
        if (! $classId) {
            return [];
        }

        $catalogue = app(LookupCatalogue::class);

        return Enrollment::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->where('school_class_id', $classId)
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->where('status', 'ACTIVE')
            ->whereNotNull('stream_id')
            ->distinct()
            ->pluck('stream_id')
            ->mapWithKeys(fn ($id) => [(int) $id => (string) ($catalogue->label((int) $id) ?? __('Stream'))])
            ->sort()
            ->all();
    }
}
