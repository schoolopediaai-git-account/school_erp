<?php

namespace App\Http\Resources;

use App\Models\ClassTeacher;
use App\Models\Staff;
use App\Models\SubjectTeacher;
use App\Support\Context\SchoolContext;
use App\Support\Privacy\Mask;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The staff file a person opens on themselves - "My profile" in the app.
 *
 * It carries more than StaffResource, because the reader is the subject: the
 * date of birth, the addresses and the emergency contact are theirs. It still
 * carries **no payroll** - not the salary, not the bank account, not the PF or
 * ESI number. Payroll is its own module with its own ability (M16), and a
 * phone in a staff room is exactly where it must not be.
 *
 * Aadhaar and PAN stay masked even here: the app never holds them in full
 * (MOBILE_APP.md §10), and the person already knows their own numbers.
 *
 * `teaching.assignments` is what the school actually gave them this session -
 * the class-teacher and subject-teacher rows the timetable and TeachingScope
 * read - rather than the free text on the staff form, which is a description.
 *
 * @mixin Staff
 */
class MyProfileResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $context = app(SchoolContext::class);

        return [
            'id' => $this->id,
            'employee_code' => $this->employee_code,
            'name' => [
                'first' => $this->first_name,
                'middle' => $this->middle_name,
                'last' => $this->last_name,
                'full' => $this->fullName(),
            ],
            'photo_url' => $this->photo ? route('api.profile.photo') : null,
            'post' => $this->postLabel(),
            'designation' => $this->lookupLabel('designation_code'),
            'department' => $this->lookupLabel('department_code'),
            'employment_type' => $this->lookupLabel('employment_type_code'),
            'is_teaching' => (bool) $this->is_teaching,
            'status' => $this->status,
            'status_label' => $this->statusLabel(),
            'joined_on' => $this->joined_on?->toDateString(),
            'left_on' => $this->left_on?->toDateString(),
            'service_years' => $this->serviceYears(),
            'reports_to' => $this->reportsTo?->fullName(),

            'school' => [
                'name' => $context->school()?->name,
                'session' => $context->session()?->name,
            ],

            'personal' => [
                'dob' => $this->dob?->toDateString(),
                'gender' => $this->lookupLabel('gender'),
                'blood_group' => $this->lookupLabel('blood_group'),
                'marital_status' => $this->lookupLabel('marital_status_code'),
                'father_name' => $this->father_name,
                'spouse_name' => $this->spouse_name,
            ],

            'contact' => [
                'mobile' => $this->mobile,
                'alternate_mobile' => $this->alternate_mobile,
                'email' => $this->email,
                'address' => $this->addressLine(),
                // Null, not an empty object, when the office never filled it
                // in - one branch for the client either way.
                'emergency' => $this->emergency_name || $this->emergency_mobile ? [
                    'name' => $this->emergency_name,
                    'relationship' => $this->lookupLabel('emergency_relationship'),
                    'mobile' => $this->emergency_mobile,
                ] : null,
            ],

            'teaching' => [
                'subjects' => $this->subjects_taught,
                'classes' => $this->classes_taught,
                'qualification' => $this->lookupLabel('highest_qualification_code'),
                'professional_qualification' => $this->professional_qualification,
                'specialisation' => $this->specialisation,
                'experience_years' => $this->experience_years === null ? null : (float) $this->experience_years,
                'is_tet_qualified' => (bool) $this->is_tet_qualified,
                'teacher_code' => $this->teacher_code,
                'assignments' => $this->assignments(),
            ],

            'aadhaar_masked' => Mask::aadhaar($this->aadhaar),
            'pan_masked' => Mask::pan($this->pan),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /** The address on one line, or null when the office never filled it in. */
    private function addressLine(): ?string
    {
        $line = collect([
            $this->current_address,
            $this->current_city,
            $this->current_district,
            $this->lookupLabel('current_state_code') ?? $this->current_state,
            $this->current_pin,
        ])->filter()->implode(', ');

        return $line === '' ? null : $line;
    }

    /**
     * Their class-teacher and subject-teacher rows for the session being
     * worked in - the same rows TeachingScope reads to decide which children
     * they may see, so the profile and the student list agree.
     *
     * @return list<array<string, mixed>>
     */
    private function assignments(): array
    {
        $sessionId = app(SchoolContext::class)->sessionId();

        if (! $sessionId) {
            return [];
        }

        $classTeacher = ClassTeacher::query()
            ->where('academic_session_id', $sessionId)
            ->where('staff_id', $this->id)
            ->with(['schoolClass', 'section'])
            ->get()
            ->map(fn (ClassTeacher $row) => [
                'role' => 'class_teacher',
                'role_label' => __('Class teacher'),
                'class' => $row->schoolClass?->code,
                'class_name' => $row->schoolClass?->name,
                'section' => $row->section?->name,
                'subject' => null,
            ]);

        $subjectTeacher = SubjectTeacher::query()
            ->where('academic_session_id', $sessionId)
            ->where('staff_id', $this->id)
            ->with(['schoolClass', 'section', 'subject'])
            ->get()
            ->map(fn (SubjectTeacher $row) => [
                'role' => 'subject_teacher',
                'role_label' => __('Subject'),
                'class' => $row->schoolClass?->code,
                'class_name' => $row->schoolClass?->name,
                'section' => $row->section?->name,
                'subject' => $row->subject?->name,
            ]);

        return $classTeacher
            ->concat($subjectTeacher)
            ->filter(fn (array $row) => $row['class'] !== null)
            ->values()
            ->all();
    }
}
