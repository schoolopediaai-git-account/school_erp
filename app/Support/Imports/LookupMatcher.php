<?php

namespace App\Support\Imports;

use App\Support\Lookups\LookupCatalogue;

/**
 * A value typed on an import sheet, found on the school's own list (ADR-017)
 * by its name or its code, case and spacing ignored - or not found, and the
 * sentence that says so.
 *
 * One instance per import run: each list is read once and kept.
 */
final class LookupMatcher
{
    /** @var array<string, array<string, string>> type => normalised name or code => code */
    private array $index = [];

    public function __construct(private readonly LookupCatalogue $catalogue) {}

    /** The code of the list value whose name or code this is. */
    public function code(string $type, string $value): ?string
    {
        if (! isset($this->index[$type])) {
            $byName = [];
            $byCode = [];

            foreach ($this->catalogue->codes($type) as $code) {
                $byCode[Sheet::normal($code)] ??= $code;
                $name = $this->catalogue->labelFor($type, $code);

                if ($name !== null) {
                    $byName[Sheet::normal($name)] ??= $code;
                }
            }

            // A name wins over a code that happens to read the same.
            $this->index[$type] = $byName + $byCode;
        }

        return $this->index[$type][Sheet::normal($value)] ?? null;
    }

    /** `Gender "Mle" is not on the Genders list.` */
    public function notOnList(string $heading, string $value, string $type): string
    {
        $lists = [
            'admission_type' => __('Admission types'),
            'student_status' => __('Student statuses'),
            'staff_status' => __('Staff statuses'),
            'stream' => __('Streams'),
            'house' => __('Houses'),
            'gender' => __('Genders'),
            'blood_group' => __('Blood groups'),
            'category' => __('Categories'),
            'religion' => __('Religions'),
            'mother_tongue' => __('Mother tongues'),
            'nationality' => __('Nationalities'),
            'state' => __('States'),
            'relationship' => __('Relationships'),
            'bank' => __('Banks'),
            'board' => __('Boards'),
            'concession_type' => __('Fee concessions'),
            'designation' => __('Designations'),
            'department' => __('Departments'),
            'employment_type' => __('Employment types'),
            'marital_status' => __('Marital statuses'),
            'qualification' => __('Qualifications'),
        ];

        return __(':column ":value" is not on the :list list.', [
            'column' => $heading,
            'value' => $value,
            'list' => $lists[$type] ?? $type,
        ]);
    }
}
