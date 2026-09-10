<?php

namespace App\Support\Lookups;

use App\Models\Lookup;
use App\Models\Staff;
use App\Models\Student;
use Illuminate\Support\Facades\DB;

/**
 * Which columns point at which vocabulary (ADR-017).
 *
 * A master screen that lets somebody delete "OBC" while four hundred students
 * hold it is not a master screen, it is a way to lose data. This is the map
 * that makes the refusal possible - and the place a new module adds itself when
 * it starts using a vocabulary.
 */
class LookupUsage
{
    /** @return array<string, list<array{0: class-string, 1: string}>> */
    public static function map(): array
    {
        return [
            // Staff only
            'designation' => [[Staff::class, 'designation_id']],
            'department' => [[Staff::class, 'department_id']],
            'employment_type' => [[Staff::class, 'employment_type_id']],
            'qualification' => [[Staff::class, 'highest_qualification_id']],
            'marital_status' => [[Staff::class, 'marital_status_id']],

            // Both populations
            'gender' => [[Student::class, 'gender_id'], [Staff::class, 'gender_id']],
            'blood_group' => [[Student::class, 'blood_group_id'], [Staff::class, 'blood_group_id']],
            'category' => [[Student::class, 'category_id'], [Staff::class, 'category_id']],
            'religion' => [[Student::class, 'religion_id'], [Staff::class, 'religion_id']],
            'nationality' => [[Student::class, 'nationality_id'], [Staff::class, 'nationality_id']],
            'relationship' => [
                [Student::class, 'emergency_relationship_id'],
                [Staff::class, 'emergency_relationship_id'],
            ],

            // Students only
            'mother_tongue' => [[Student::class, 'mother_tongue_id']],
        ];
    }

    /** How many records hold this value, soft-deleted ones included. */
    public static function count(Lookup $lookup): int
    {
        $total = 0;

        foreach (self::map()[$lookup->type] ?? [] as [$model, $column]) {
            // withTrashed: a removed student still holds their category, and
            // restoring them must not resolve to a value that was deleted
            // while they were away.
            $total += $model::withTrashed()->where($column, $lookup->id)->count();
        }

        return $total;
    }

    /**
     * The same count for a whole type at once, so a list of forty values does
     * not fire eighty queries.
     *
     * @return array<int, int> keyed by lookup id
     */
    public static function countsFor(string $type): array
    {
        $counts = [];

        foreach (self::map()[$type] ?? [] as [$model, $column]) {
            $rows = $model::withTrashed()
                ->whereNotNull($column)
                ->select($column, DB::raw('count(*) as aggregate'))
                ->groupBy($column)
                ->pluck('aggregate', $column);

            foreach ($rows as $id => $count) {
                $counts[(int) $id] = ($counts[(int) $id] ?? 0) + (int) $count;
            }
        }

        return $counts;
    }
}
