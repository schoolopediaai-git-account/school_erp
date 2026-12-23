<?php

namespace App\Support\Staff;

use App\Http\Requests\StaffRequest;
use App\Models\Staff;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * The details Staff -> Incomplete data counts, and how each one is found
 * blank, filled in and checked - the staff twin of Support\Students\
 * MissingFields.
 *
 * Not a school list: every entry is a query written below, so a new one is
 * code, not a row in Settings.
 *
 * Each entry says
 *
 *   label   - what the office calls it;
 *   on      - where the value lives: the staff row, the photograph, or
 *             Payroll's salary versions (only for a payroll.view holder);
 *   editor  - the input the drill-down draws for it;
 *   parts   - part => [the column read, the StaffRequest rule key, which is
 *             also what StaffService::update is sent]. One part for almost
 *             everything; the address and the bank account are two, saved
 *             each on its own;
 *   lookup  - for a vocabulary, the lookup type its options come from;
 *   secret  - shown masked once saved, never put back in a box.
 *
 * "Blank" is null, or an empty string for a text column - an import can leave
 * either. A vocabulary column is an id, so only null.
 */
final class MissingStaffFields
{
    /** Columns never put back in a box nor shown in full (DPDP, 8.9). */
    public const SECRET_COLUMNS = ['aadhaar', 'pan', 'bank_account_no'];

    /**
     * @return array<string, array{label: string, on: string, editor: string, parts: array<string, array{column: string, rule: string}>, lookup?: string, secret?: bool}>
     */
    public static function all(): array
    {
        $one = fn (string $column, string $rule) => ['value' => ['column' => $column, 'rule' => $rule]];

        $fields = [
            'dob' => ['label' => __('Date of birth'), 'on' => 'staff', 'editor' => 'date', 'parts' => $one('dob', 'dob')],
            'gender' => ['label' => __('Gender'), 'on' => 'staff', 'editor' => 'select', 'lookup' => 'gender', 'parts' => $one('gender_id', 'gender')],
            'blood_group' => ['label' => __('Blood group'), 'on' => 'staff', 'editor' => 'select', 'lookup' => 'blood_group', 'parts' => $one('blood_group_id', 'blood_group')],
            'department' => ['label' => __('Department'), 'on' => 'staff', 'editor' => 'select', 'lookup' => 'department', 'parts' => $one('department_id', 'department_code')],
            'qualification' => ['label' => __('Highest qualification'), 'on' => 'staff', 'editor' => 'select', 'lookup' => 'qualification', 'parts' => $one('highest_qualification_id', 'highest_qualification_code')],
            'mobile' => ['label' => __('Mobile'), 'on' => 'staff', 'editor' => 'phone', 'parts' => $one('mobile', 'mobile')],
            'email' => ['label' => __('Email'), 'on' => 'staff', 'editor' => 'email', 'parts' => $one('email', 'email')],
            'aadhaar' => ['label' => __('Aadhaar'), 'on' => 'staff', 'editor' => 'digits', 'secret' => true, 'parts' => $one('aadhaar', 'aadhaar')],
            'pan' => ['label' => __('PAN'), 'on' => 'staff', 'editor' => 'text', 'secret' => true, 'parts' => $one('pan', 'pan')],
            'photo' => ['label' => __('Photograph'), 'on' => 'photo', 'editor' => 'photo', 'parts' => []],
            'address' => ['label' => __('Address + PIN'), 'on' => 'staff', 'editor' => 'address', 'parts' => [
                'address' => ['column' => 'current_address', 'rule' => 'current_address'],
                'pin' => ['column' => 'current_pin', 'rule' => 'current_pin'],
            ]],
            'pf_uan' => ['label' => __('PF UAN'), 'on' => 'staff', 'editor' => 'digits', 'parts' => $one('pf_uan', 'pf_uan')],
            'bank' => ['label' => __('Bank account + IFSC'), 'on' => 'staff', 'editor' => 'bank', 'secret' => true, 'parts' => [
                'account' => ['column' => 'bank_account_no', 'rule' => 'bank_account_no'],
                'ifsc' => ['column' => 'bank_ifsc', 'rule' => 'bank_ifsc'],
            ]],
        ];

        // Salaries are Payroll's: counted only for somebody who may see them.
        // Missing = no salary version at all (SalarySetupService).
        if (Gate::allows('payroll.view')) {
            $fields['salary'] = ['label' => __('Monthly salary'), 'on' => 'salary', 'editor' => 'salary', 'parts' => $one('gross_salary', 'monthly_salary')];
        }

        return $fields;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    public static function exists(?string $key): bool
    {
        return $key !== null && array_key_exists($key, self::all());
    }

    /** @return array{label: string, on: string, editor: string, parts: array<string, array{column: string, rule: string}>, lookup?: string, secret?: bool} */
    public static function get(string $key): array
    {
        return self::all()[$key];
    }

    /** @return array<string, string> key => label, for a dropdown */
    public static function options(): array
    {
        return array_map(fn (array $field) => $field['label'], self::all());
    }

    /**
     * Narrow a query on staff to those missing this detail.
     *
     * @param  Builder<Staff>  $query
     * @return Builder<Staff>
     */
    public static function whereBlank(Builder $query, string $key): Builder
    {
        $field = self::get($key);

        if ($field['on'] === 'photo') {
            return $query->whereDoesntHave('documents', fn (Builder $d) => $d->whereIn(
                'type_id', app(LookupCatalogue::class)->idsMappedTo('staff_document_type', 'PHOTO') ?: [0],
            ));
        }

        if ($field['on'] === 'salary') {
            return $query->whereDoesntHave('salaryStructures');
        }

        // The address and the bank account are blank when either part is.
        return $query->where(function (Builder $any) use ($field) {
            foreach ($field['parts'] as $part) {
                $column = 'staff.'.$part['column'];
                $text = ! str_ends_with($part['column'], '_id') && $part['column'] !== 'dob';

                $any->orWhere(fn (Builder $q) => $text
                    ? $q->whereNull($column)->orWhere($column, '')
                    : $q->whereNull($column));
            }
        });
    }

    /**
     * What this detail holds now, part by part - codes for a vocabulary, Y-m-d
     * for a date, as the inputs want them.
     *
     * @return array<string, ?string>
     */
    public static function current(Staff $staff, string $key): array
    {
        $field = self::get($key);

        if ($field['on'] === 'photo') {
            return ['value' => $staff->photo ? (string) $staff->photo->id : null];
        }

        if ($field['on'] === 'salary') {
            $gross = $staff->salaryStructures()->latest('effective_from')->value('gross');

            return ['value' => $gross === null ? null : (string) $gross];
        }

        $values = [];

        foreach ($field['parts'] as $part => $spec) {
            $values[$part] = match (true) {
                $spec['column'] === 'dob' => $staff->dob?->format('Y-m-d'),
                // A vocabulary column holds an id; the input speaks its code (ADR-017).
                str_ends_with($spec['column'], '_id') => app(LookupCatalogue::class)->code($staff->getAttribute($spec['column'])),
                default => $staff->getAttribute($spec['column']),
            };
        }

        return array_map(fn ($value) => blank($value) ? null : (string) $value, $values);
    }

    /** Whether this person still lacks the detail (the row stays red). */
    public static function isBlank(Staff $staff, string $key): bool
    {
        foreach (self::current($staff, $key) as $value) {
            if ($value === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The staff form's own rules for one part (StaffRequest), made required -
     * filling a gap with nothing is not filling it. The email stays unique,
     * leaving this person's own record out.
     *
     * @return list<mixed>
     */
    public static function rules(string $key, string $part, ?int $staffId = null): array
    {
        $rule = self::get($key)['parts'][$part]['rule'];
        $rules = StaffRequest::rulesFor($staffId)[$rule] ?? [];

        $kept = array_filter($rules, fn ($r) => ! is_string($r) || (
            $r !== 'nullable' && $r !== 'required' && ! str_starts_with($r, 'required_')
        ));

        return ['required', ...array_values($kept)];
    }

    /** The staff form's message for a rule of this part, where it has one. */
    public static function messages(string $key, string $part, string $attribute): array
    {
        $rule = self::get($key)['parts'][$part]['rule'];
        $messages = [];

        foreach (StaffRequest::messageSet() as $name => $message) {
            if (str_starts_with($name, $rule.'.')) {
                $messages[$attribute.'.'.substr($name, strlen($rule) + 1)] = $message;
            }
        }

        return $messages;
    }
}
