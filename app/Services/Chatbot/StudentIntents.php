<?php

namespace App\Services\Chatbot;

use App\Models\Enrollment;
use App\Models\Student;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\AttendanceService;
use App\Support\Access\TeachingScope;
use App\Support\Chatbot\ChatReply;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Privacy\Mask;

/**
 * The student answers: how many on a roll, and one student's details.
 *
 * Details follow plan §3.1 field by field. Class, roll, admission number and
 * parents' names come with the record (`students.view`, and the student in
 * scope). A phone number or an address needs `students.view:contact` on top;
 * the Aadhaar needs `students.view:aadhaar`, and without it is shown masked.
 * Every full sensitive value shown is written to the activity log - who,
 * which student, which field - and never the value itself.
 */
final class StudentIntents
{
    public const CONTACT = 'students.view:contact';

    /** Field word => [Student::lookupLabel attribute, phrase key]. */
    private const LOOKUP_FIELDS = [
        'gender' => ['gender', 'field_gender'],
        'bloodgroup' => ['blood_group', 'field_blood_group'],
        'category' => ['category_code', 'field_category'],
        'religion' => ['religion_code', 'field_religion'],
    ];

    public const AADHAAR = 'students.view:aadhaar';

    public function __construct(
        private readonly TeachingScope $scope,
        private readonly SchoolContext $context,
        private readonly ClassScope $classes,
        private readonly StudentFinder $finder,
        private readonly Access $access,
        private readonly AttendanceService $attendance,
        private readonly ActivityLogger $activity,
        private readonly LookupCatalogue $lookups,
    ) {}

    public function count(User $user, Slots $slots, string $language): ChatReply
    {
        if ($slots->class && ! $this->classes->allows($user, $slots->class, $slots->section)) {
            return new ChatReply(ChatReply::DENIED, $language, $this->classes->denial($user, $language));
        }

        $sessionId = $this->context->sessionId();
        // The on-roll count every page quotes (owner, 2026-11-24).
        $query = Enrollment::query()->onRoll($sessionId);
        $this->scope->onEnrollments($query, $user, $sessionId);

        if ($slots->class) {
            $query->where('school_class_id', $slots->class->id);
        }

        if ($slots->section) {
            $query->where('section_id', $slots->section->id);
        }

        // Girls or boys only: the student's own gender, from the record.
        $genderId = $slots->gender === null ? null : $this->lookups->id('gender', $slots->gender);
        $count = $query->whereHas('student', fn ($q) => $q->when($slots->gender !== null, fn ($q) => $q->where('gender_id', $genderId ?? 0)))->count();

        // "6 female students" - the word as the school's own list says it.
        $suffix = $slots->gender === null ? '' : '_gender';
        $gender = $slots->gender === null ? '' : mb_strtolower((string) $this->lookups->label($genderId));

        $text = $slots->class
            ? Phrases::get('count_section'.$suffix, $language, [
                'section' => $slots->section ? $this->attendance->label($slots->class, $slots->section) : $slots->class->code,
                'count' => $count,
                'gender' => $gender,
            ])
            : Phrases::get('count_all'.$suffix, $language, [
                'count' => $count,
                'gender' => $gender,
                'scope' => Phrases::get($this->scope->sections($user) === null ? 'count_scope_all' : 'count_scope_mine', $language),
            ]);

        return new ChatReply(ChatReply::ANSWERED, $language, $text, links: [
            ['label' => Phrases::get('open_students', $language), 'url' => route('students.index', array_filter([
                'class' => $slots->class?->id, 'section' => $slots->section?->id,
            ]))],
        ], matchedKey: 'intent:student_count');
    }

    /**
     * One student's details. The student is already resolved inside the
     * person's scope; the fields are checked one by one here.
     *
     * @param  list<string>  $fields  canonical field words (SlotParser::FIELDS, plus "class")
     */
    public function info(User $user, Student $student, array $fields, string $language): ChatReply
    {
        $student = Student::query()->with(['father', 'mother', 'guardians'])->findOrFail($student->id);
        $enrollment = $this->finder->enrollment($student);
        $missing = Phrases::get('field_missing', $language);
        $lines = [$this->finder->label($student)];

        $fields = $fields === [] ? ['class', 'rollno', 'admissionno', 'father'] : $fields;
        $wantsPhone = in_array('phone', $fields, true);
        $contactAllowed = $this->access->allows($user, self::CONTACT);
        $contactDeniedSaid = false;

        foreach ($fields as $field) {
            switch ($field) {
                case 'rollno':
                    $lines[] = Phrases::get('field_roll', $language, ['value' => $enrollment?->roll_no ?: $missing]);
                    break;
                case 'admissionno':
                    $lines[] = Phrases::get('field_admission', $language, ['value' => $student->admission_no ?: $missing]);
                    break;
                case 'class':
                    $lines[] = Phrases::get('field_class', $language, ['value' => $enrollment?->classLabel() ?? $missing]);
                    break;
                    // The rest read as the student drawer shows them.
                case 'admissiondate':
                    $lines[] = Phrases::get('field_admission_date', $language, ['value' => $student->admission_date?->format('d/m/Y') ?? $missing]);
                    break;
                case 'dob':
                    $lines[] = Phrases::get('field_dob', $language, ['value' => $student->dob?->format('d/m/Y') ?? $missing]);
                    break;
                case 'gender':
                case 'bloodgroup':
                case 'category':
                case 'religion':
                    [$attribute, $phrase] = self::LOOKUP_FIELDS[$field];
                    $lines[] = Phrases::get($phrase, $language, ['value' => $student->lookupLabel($attribute) ?: $missing]);
                    break;
                case 'house':
                    $lines[] = Phrases::get('field_house', $language, ['value' => $enrollment?->lookupLabel('house_code') ?: $missing]);
                    break;
                case 'father':
                case 'mother':
                    // "Father's phone" asks for the phone, not the name.
                    if ($wantsPhone) {
                        break;
                    }
                    $lines[] = Phrases::get('field_'.$field, $language, ['value' => $student->{$field}?->name ?: $missing]);
                    break;
                case 'guardian':
                    if ($wantsPhone) {
                        break;
                    }
                    $names = $student->guardians->pluck('name')->filter()->implode(', ');
                    $lines[] = Phrases::get('field_guardian', $language, ['value' => $names !== '' ? $names : $missing]);
                    break;
                case 'phone':
                case 'address':
                    if (! $contactAllowed) {
                        if (! $contactDeniedSaid) {
                            $lines[] = Phrases::get('field_contact_denied', $language);
                            $contactDeniedSaid = true;
                        }
                        break;
                    }
                    array_push($lines, ...($field === 'phone'
                        ? $this->phones($student, $fields, $language, $missing)
                        : [$this->address($student, $language, $missing)]));
                    break;
                case 'aadhaar':
                    $lines[] = $this->aadhaar($user, $student, $language, $missing);
                    break;
            }
        }

        return new ChatReply(ChatReply::ANSWERED, $language, implode("\n", $lines), matchedKey: 'intent:student_info');
    }

    public function bulkRefusal(string $language): ChatReply
    {
        return new ChatReply(ChatReply::DENIED, $language, Phrases::get('bulk_refused', $language), matchedKey: 'intent:student_info');
    }

    /**
     * @param  list<string>  $fields
     * @return list<string>
     */
    private function phones(Student $student, array $fields, string $language, string $missing): array
    {
        $whose = array_values(array_intersect($fields, ['father', 'mother']));
        $people = [];

        foreach ($whose === [] ? ['father', 'mother'] : $whose as $who) {
            $guardian = $student->{$who};
            $people[] = [$guardian?->name ?: ucfirst($who), $guardian?->mobile, $who];
        }

        $lines = [];

        foreach ($people as [$name, $mobile, $who]) {
            if ($mobile) {
                $this->logShown($student, $who.' mobile');
            }

            $lines[] = Phrases::get('field_phone', $language, ['who' => $name, 'value' => $mobile ? '+91 '.$mobile : $missing]);
        }

        return $lines;
    }

    private function address(Student $student, string $language, string $missing): string
    {
        $address = trim(implode(', ', array_filter([
            $student->permanent_address, $student->permanent_city, $student->permanent_district, $student->permanent_pin,
        ])));

        if ($address !== '') {
            $this->logShown($student, 'address');
        }

        return Phrases::get('field_address', $language, ['value' => $address !== '' ? $address : $missing]);
    }

    private function aadhaar(User $user, Student $student, string $language, string $missing): string
    {
        $number = preg_replace('/\D/', '', (string) $student->aadhaar);

        if ($number === '' || $number === null) {
            return Phrases::get('field_aadhaar', $language, ['value' => $missing]);
        }

        if (! $this->access->allows($user, self::AADHAAR)) {
            return Phrases::get('field_aadhaar_masked', $language, ['value' => (string) Mask::aadhaar($number)]);
        }

        $this->logShown($student, 'Aadhaar');

        return Phrases::get('field_aadhaar', $language, ['value' => trim(chunk_split($number, 4, ' '))]);
    }

    /** Who saw which field of which student - never the value (plan §3.1). */
    private function logShown(Student $student, string $field): void
    {
        $this->activity->log('viewed', "Chatbot showed the {$field} of a student", $student);
    }
}
