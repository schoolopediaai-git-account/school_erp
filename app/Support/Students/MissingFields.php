<?php

namespace App\Support\Students;

use App\Http\Requests\StudentRequest;
use App\Models\Student;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The details Students -> Incomplete data counts, and how each one is found
 * blank, filled in and checked.
 *
 * Not a school list: every entry is a query written below, so a new one is
 * code, not a row in Settings (like StudentList::LISTS).
 *
 * Each entry says
 *
 *   label   - what the office calls it;
 *   on      - where the value lives: the student's own row, the enrolment of
 *             the session being worked in (roll no, house), the family's
 *             father or mother, any parent of the family, the student's
 *             photograph, or the permanent address with its PIN;
 *   editor  - the input the drill-down draws for it;
 *   parts   - part => [the column read, the StudentRequest rule key, what
 *             StudentService::updateDetails is sent]. One part for almost
 *             everything; the address is two, saved each on its own;
 *   lookup  - for a vocabulary, the lookup type its options come from;
 *   choices - fixed options instead (RTE's Yes / No).
 *
 * "Blank" is null, or an empty string for a text column - an import can leave
 * either. A vocabulary column is an id, so only null.
 */
final class MissingFields
{
    /**
     * @return array<string, array{label: string, on: string, editor: string, parts: array<string, array{column: string, rule: string, send: string}>, lookup?: string}>
     */
    public static function all(): array
    {
        $one = fn (string $column, string $rule, ?string $send = null) => ['value' => ['column' => $column, 'rule' => $rule, 'send' => $send ?? $rule]];

        return [
            'dob' => ['label' => __('Date of birth'), 'on' => 'student', 'editor' => 'date', 'parts' => $one('dob', 'dob')],
            'gender' => ['label' => __('Gender'), 'on' => 'student', 'editor' => 'select', 'lookup' => 'gender', 'parts' => $one('gender_id', 'gender')],
            'blood_group' => ['label' => __('Blood group'), 'on' => 'student', 'editor' => 'select', 'lookup' => 'blood_group', 'parts' => $one('blood_group_id', 'blood_group')],
            'religion' => ['label' => __('Religion'), 'on' => 'student', 'editor' => 'select', 'lookup' => 'religion', 'parts' => $one('religion_id', 'religion_code')],
            'category' => ['label' => __('Category'), 'on' => 'student', 'editor' => 'select', 'lookup' => 'category', 'parts' => $one('category_id', 'category_code')],
            'aadhaar' => ['label' => __('Aadhaar'), 'on' => 'student', 'editor' => 'digits', 'parts' => $one('aadhaar', 'aadhaar')],
            'pen' => ['label' => __('PEN'), 'on' => 'student', 'editor' => 'text', 'parts' => $one('pen', 'pen')],
            'apaar_id' => ['label' => __('APAAR ID'), 'on' => 'student', 'editor' => 'text', 'parts' => $one('apaar_id', 'apaar_id')],
            'father_mobile' => ['label' => __('Father’s mobile'), 'on' => 'father', 'editor' => 'phone', 'parts' => $one('mobile', 'father_mobile')],
            'mother_mobile' => ['label' => __('Mother’s mobile'), 'on' => 'mother', 'editor' => 'phone', 'parts' => $one('mobile', 'mother_mobile')],
            // Either parent's will do; it is written to the father's record,
            // or the mother's when the family has no father on it.
            'parent_email' => ['label' => __('Parent email'), 'on' => 'parents', 'editor' => 'email', 'parts' => $one('email', 'father_email', 'parent_email')],
            'photo' => ['label' => __('Photograph'), 'on' => 'photo', 'editor' => 'photo', 'parts' => []],
            'address' => ['label' => __('Permanent address + PIN'), 'on' => 'student', 'editor' => 'address', 'parts' => [
                'address' => ['column' => 'permanent_address', 'rule' => 'permanent_address', 'send' => 'permanent_address'],
                'pin' => ['column' => 'permanent_pin', 'rule' => 'permanent_pin', 'send' => 'permanent_pin'],
            ]],
            // Board and RTE: an Excel import leaves them empty when the cell is
            // (owner, 2026-10-29). The board list is the school's own boards.
            'board' => ['label' => __('Board'), 'on' => 'student', 'editor' => 'select', 'lookup' => 'board', 'parts' => $one('board_id', 'board_code')],
            'rte' => ['label' => __('RTE admission'), 'on' => 'student', 'editor' => 'select', 'choices' => ['1' => __('Yes'), '0' => __('No')], 'parts' => $one('is_rte', 'is_rte')],
            'roll_no' => ['label' => __('Roll no'), 'on' => 'enrollment', 'editor' => 'text', 'parts' => $one('roll_no', 'roll_no')],
            'house' => ['label' => __('House'), 'on' => 'enrollment', 'editor' => 'select', 'lookup' => 'house', 'parts' => $one('house_id', 'house_code')],
        ];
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

    /** @return array{label: string, on: string, editor: string, parts: array<string, array{column: string, rule: string, send: string}>, lookup?: string} */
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
     * Narrow a query on the roll (students joined to this session's
     * enrolments, as `enrollments`) to those missing this detail.
     *
     * @param  Builder<Student>  $query
     * @return Builder<Student>
     */
    public static function whereBlank(Builder $query, string $key): Builder
    {
        $field = self::get($key);
        $blank = function (Builder $q, string $column, bool $text) {
            $q->where(fn (Builder $w) => $text
                ? $w->whereNull($column)->orWhere($column, '')
                : $w->whereNull($column));
        };
        $filled = fn (string $column) => fn (Builder $g) => $g->whereNotNull($column)->where($column, '!=', '');

        return match ($field['on']) {
            'student' => $query->where(function (Builder $any) use ($field, $blank) {
                // The address is blank when either of its two parts is.
                foreach ($field['parts'] as $part) {
                    $any->orWhere(fn (Builder $q) => $blank($q, 'students.'.$part['column'], self::isText($part['column'])));
                }
            }),
            'enrollment' => $query->where(fn (Builder $q) => $blank($q, 'enrollments.'.$field['parts']['value']['column'], $field['parts']['value']['column'] === 'roll_no')),
            'father' => $query->whereDoesntHave('father', $filled('mobile')),
            'mother' => $query->whereDoesntHave('mother', $filled('mobile')),
            'parents' => $query->whereDoesntHave('guardians', $filled('email')),
            'photo' => $query->whereDoesntHave('documents', fn (Builder $d) => $d->whereIn(
                'type_id', app(LookupCatalogue::class)->idsMappedTo('student_document_type', 'PHOTO') ?: [0],
            )),
        };
    }

    /**
     * What this detail holds now, part by part - read from a student loaded
     * with currentEnrollment, father, mother, guardians and photo. Codes for a
     * vocabulary, Y-m-d for a date, as the inputs want them.
     *
     * @return array<string, ?string>
     */
    public static function current(Student $student, string $key): array
    {
        $field = self::get($key);

        if ($field['on'] === 'photo') {
            return ['value' => $student->photo ? (string) $student->photo->id : null];
        }

        $values = [];

        foreach ($field['parts'] as $part => $spec) {
            $values[$part] = match ($field['on']) {
                'student' => match ($spec['column']) {
                    'dob' => $student->dob?->format('Y-m-d'),
                    // Yes / No as the picker's '1' / '0'; empty is not given.
                    'is_rte' => $student->is_rte === null ? null : ($student->is_rte ? '1' : '0'),
                    default => self::lookupOrValue($student, $spec),
                },
                'enrollment' => $student->currentEnrollment
                    ? self::lookupOrValue($student->currentEnrollment, $spec)
                    : null,
                'father' => $student->father?->mobile,
                'mother' => $student->mother?->mobile,
                'parents' => $student->guardians->pluck('email')->first(fn ($email) => filled($email)),
            };
        }

        return array_map(fn ($value) => blank($value) ? null : (string) $value, $values);
    }

    /** Whether this student still lacks the detail (the row stays red). */
    public static function isBlank(Student $student, string $key): bool
    {
        foreach (self::current($student, $key) as $value) {
            if ($value === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The admission form's own rules for one part (StudentRequest), made
     * required - filling a gap with nothing is not filling it.
     *
     * @return list<mixed>
     */
    public static function rules(string $key, string $part): array
    {
        $rule = self::get($key)['parts'][$part]['rule'];
        $rules = StudentRequest::rulesFor()[$rule] ?? [];

        $kept = array_filter($rules, fn ($r) => ! is_string($r) || (
            $r !== 'nullable' && $r !== 'required' && ! str_starts_with($r, 'required_if')
        ));

        return ['required', ...array_values($kept)];
    }

    /** The admission form's message for a rule of this part, where it has one. */
    public static function messages(string $key, string $part, string $attribute): array
    {
        $rule = self::get($key)['parts'][$part]['rule'];
        $messages = [];

        foreach (StudentRequest::messagesFor() as $name => $message) {
            if (str_starts_with($name, $rule.'.')) {
                $messages[$attribute.'.'.substr($name, strlen($rule) + 1)] = __($message);
            }
        }

        return $messages;
    }

    /**
     * Whether a column is text, where an empty string is blank too. An id, a
     * date or a yes/no is blank only when null - '' would match No (0).
     */
    private static function isText(string $column): bool
    {
        return ! str_ends_with($column, '_id') && ! in_array($column, ['dob', 'is_rte'], true);
    }

    /**
     * @param  array{column: string, rule: string, send: string}  $spec
     */
    private static function lookupOrValue(Model $model, array $spec): mixed
    {
        // A vocabulary column holds an id; the input speaks its code (ADR-017).
        return str_ends_with($spec['column'], '_id')
            ? app(LookupCatalogue::class)->code($model->getAttribute($spec['column']))
            : $model->getAttribute($spec['column']);
    }
}
