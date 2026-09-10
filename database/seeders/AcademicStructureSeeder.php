<?php

namespace Database\Seeders;

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use Illuminate\Database\Seeder;

/**
 * Classes and sections for a CBSE/ICSE school: pre-primary through XII, with
 * streams on XI and XII. Sequence is teaching order, not alphabetical.
 */
class AcademicStructureSeeder extends Seeder
{
    public function run(): void
    {
        $school = School::query()->firstOrFail();

        $sections = collect(['A', 'B', 'C', 'D'])->mapWithKeys(fn (string $name) => [
            $name => Section::query()->updateOrCreate(
                ['school_id' => $school->id, 'name' => $name],
                ['is_active' => true],
            ),
        ]);

        $classes = [
            ['NUR', 'Nursery', null, ['A', 'B']],
            ['LKG', 'Lower KG', null, ['A', 'B']],
            ['UKG', 'Upper KG', null, ['A', 'B']],
            ['I', 'Class I', null, ['A', 'B', 'C']],
            ['II', 'Class II', null, ['A', 'B', 'C']],
            ['III', 'Class III', null, ['A', 'B', 'C']],
            ['IV', 'Class IV', null, ['A', 'B', 'C']],
            ['V', 'Class V', null, ['A', 'B', 'C']],
            ['VI', 'Class VI', null, ['A', 'B', 'C']],
            ['VII', 'Class VII', null, ['A', 'B', 'C']],
            ['VIII', 'Class VIII', null, ['A', 'B', 'C']],
            ['IX', 'Class IX', null, ['A', 'B', 'C', 'D']],
            ['X', 'Class X', null, ['A', 'B', 'C', 'D']],
            ['XI', 'Class XI', 'SCI', ['A', 'B']],
            ['XII', 'Class XII', 'SCI', ['A', 'B']],
        ];

        foreach ($classes as $index => [$code, $name, $stream, $assigned]) {
            $class = SchoolClass::query()->updateOrCreate(
                ['school_id' => $school->id, 'code' => $code],
                [
                    'name' => $name,
                    'sequence' => ($index + 1) * 10,
                    'stream_code' => $stream,
                    'is_active' => true,
                ],
            );

            $class->sections()->syncWithoutDetaching(
                $sections->only($assigned)->mapWithKeys(fn (Section $section) => [
                    $section->id => [
                        'school_id' => $school->id,
                        'capacity' => 40,
                        'is_active' => true,
                    ],
                ])->all(),
            );
        }
    }
}
