<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Access\TeachingScope;

/**
 * The classes a phone may offer in a picker: the active ones, in the
 * school's order, each with the sections it runs that this person may open
 * (TeachingScope). A teacher gets only what they are class teacher of; the
 * office gets the school.
 *
 * One list for the student list's filters and the timetable's class picker,
 * so the two never offer a teacher different classes.
 */
trait ListsScopedClasses
{
    /**
     * Empty `sections` means the class is not split - one register, no
     * section to pick. A split class none of whose sections this person may
     * open is left out altogether.
     *
     * @return list<array{id: int, code: string, name: string, sections: list<array{id: int, name: string}>}>
     */
    protected function scopedClasses(?User $user): array
    {
        $scope = app(TeachingScope::class);
        $classIds = $scope->classIds($user);

        return SchoolClass::query()
            ->where('is_active', true)
            ->when($classIds !== null, fn ($q) => $q->whereKey($classIds ?: [0]))
            ->with('sections')
            ->ordered()
            ->get()
            ->map(function (SchoolClass $class) use ($scope, $user) {
                $runs = $class->sections->where('pivot.is_active', true);
                $sections = $runs
                    ->filter(fn ($section) => $scope->allowsSection($user, $class->id, $section->id))
                    ->map(fn ($section) => ['id' => $section->id, 'name' => $section->name])
                    ->values()
                    ->all();

                return $runs->isNotEmpty() && $sections === [] ? null : [
                    'id' => $class->id,
                    'code' => $class->code,
                    'name' => $class->name,
                    'sections' => $sections,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }
}
