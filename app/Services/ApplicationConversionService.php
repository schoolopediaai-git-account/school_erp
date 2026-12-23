<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\StudentRequest;
use App\Models\AdmissionApplication;
use App\Models\AdmissionDocument;
use App\Models\Student;
use App\Support\Admissions\AdmissionDocumentRules;
use App\Support\Admissions\AdmissionFormCatalogue;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The staff side of an application (M27-07, M27-08): correct it, confirm
 * what a scan could not read for certain, reject it, or approve it - which
 * makes the student.
 *
 * Approval goes through StudentService::admit(), the same call the New
 * admission form makes, with the same data under the same keys and the same
 * rules - so a student admitted from an application is the same record a
 * clerk would have typed, with nothing missing (the M27 exit gate). All of
 * it - student, parents, family, enrolment, documents, the application's own
 * status - happens in one transaction, or none of it does.
 */
class ApplicationConversionService
{
    public function __construct(
        private readonly StudentService $students,
        private readonly OnlineAdmissionService $online,
        private readonly AdmissionFormCatalogue $form,
        private readonly LookupCatalogue $lookups,
    ) {}

    /**
     * Staff corrections. A flagged field whose value staff change counts as
     * checked - they looked at it against the paper.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainRefusal
     */
    public function saveReview(AdmissionApplication $application, array $data, ?int $userId = null): AdmissionApplication
    {
        $this->guardUndecided($application);

        $before = $application->data ?? [];
        $data = StudentRequest::withEmergencyFromParent(array_merge($before, $this->known($data)));

        $confirmed = $application->confirmed ?? [];

        foreach (array_keys($application->flags ?? []) as $field) {
            if ($this->changed($before[$field] ?? null, $data[$field] ?? null)) {
                $confirmed[] = $field;
            }
        }

        $application->data = $data;
        $application->confirmed = array_values(array_unique($confirmed));
        $this->online->refreshColumns($application);
        $application->save();

        return $application;
    }

    /**
     * "This value is right as read." One flagged field at a time, so nobody
     * approves a scan by pressing one button past twenty doubts.
     *
     * @throws DomainRefusal
     */
    public function confirmField(AdmissionApplication $application, string $field): AdmissionApplication
    {
        $this->guardUndecided($application);

        if (! array_key_exists($field, $application->flags ?? [])) {
            return $application;
        }

        $application->confirmed = array_values(array_unique([...($application->confirmed ?? []), $field]));
        $application->save();

        return $application;
    }

    /**
     * Students already on the register who may be this child: the same
     * first name, last name and date of birth, or the same Aadhaar number.
     * A warning for staff, never a block - twins share a birthday.
     *
     * @return Collection<int, Student>
     */
    public function duplicates(AdmissionApplication $application): Collection
    {
        $data = $application->data ?? [];
        $first = trim((string) ($data['first_name'] ?? ''));
        $last = trim((string) ($data['last_name'] ?? ''));
        $dob = $data['dob'] ?? null;
        $aadhaar = preg_replace('/\D/', '', (string) ($data['aadhaar'] ?? ''));

        if (($first === '' || ! $dob) && strlen((string) $aadhaar) !== 12) {
            return new Collection;
        }

        return Student::query()
            ->where(function ($q) use ($first, $last, $dob, $aadhaar) {
                if ($first !== '' && $dob) {
                    $q->orWhere(fn ($n) => $n->where('first_name', $first)->where('last_name', $last)->whereDate('dob', $dob));
                }

                if (strlen((string) $aadhaar) === 12) {
                    $q->orWhere('aadhaar', $aadhaar);
                }
            })
            ->when($application->student_id, fn ($q, $id) => $q->whereKeyNot($id))
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section'])
            ->limit(5)
            ->get();
    }

    /**
     * The rules approval runs, for a screen to show in advance.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function approvalData(AdmissionApplication $application, array $data = []): array
    {
        $data = StudentRequest::withEmergencyFromParent(array_merge($application->data ?? [], $this->known($data)));
        $data['admission_date'] = ($data['admission_date'] ?? null) ?: now()->toDateString();
        $data['status_code'] = ($data['status_code'] ?? null) ?: $this->lookups->firstMappedTo('student_status', 'ACTIVE');

        return $data;
    }

    /**
     * Admit the child. Everything in one transaction: the student through
     * StudentService::admit() (record, family and parents, enrolment in the
     * chosen class and section for the application's session), the
     * documents copied onto the record (the child's photograph as the
     * student photo, each parent's as the photo the Parents page shows, the
     * rest - the family photograph included - as documents), and the
     * application marked approved and linked to the student. If any of it
     * fails, none of it happened.
     *
     * $onProgress($done, $total, $phase) as it goes, for a progress bar:
     * phase "check" (the answers and documents checked), "admit" (the
     * student record being made), "documents" (documents copied, one by
     * one). Null does nothing.
     *
     * @param  array<string, mixed>  $data  staff's last edits
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     *
     * @throws ValidationException|DomainRefusal
     */
    public function approve(AdmissionApplication $application, array $data, ?int $userId = null, ?callable $onProgress = null): Student
    {
        $this->guardUndecided($application);

        if ($onProgress !== null) {
            $onProgress(0, 0, 'check');
        }

        if (($open = $application->openFlags()) !== []) {
            throw new DomainRefusal(trans_choice(
                '{1}One field read from the scan still needs checking.|[2,*]:count fields read from the scan still need checking.',
                count($open),
                ['count' => count($open)],
            ));
        }

        $data = $this->approvalData($application, $data);

        // The section is checked against the application's own session, where
        // the enrolment below is made (AdmissionFormCatalogue::sectionOptions).
        $ruleData = ['academic_session_id' => $application->academic_session_id] + $data;

        Validator::make($data, $this->form->rules('staff', '', $ruleData), $this->form->messages(), $this->form->attributes())->validate();

        $documents = $application->documents()->get();
        $attached = $documents->map(fn (AdmissionDocument $doc) => (string) $doc->type)->all();

        if (($missing = app(AdmissionDocumentRules::class)->missing($data, $attached, $application->documentRulesAsSent())) !== []) {
            throw DomainRefusal::forField('documents', __('Upload these first: :list.', ['list' => implode(', ', $missing)]));
        }

        if ($onProgress !== null) {
            $onProgress(0, 0, 'admit');
        }

        return DB::transaction(function () use ($application, $data, $documents, $userId, $onProgress) {
            $fresh = AdmissionApplication::query()->lockForUpdate()->findOrFail($application->id);
            $this->guardUndecided($fresh);

            $student = $this->students->admit(
                ['academic_session_id' => $fresh->academic_session_id] + $this->forStudent($data),
                $userId,
            );

            $family = $student->family()->firstOrFail();
            $total = $documents->count();

            if ($onProgress !== null) {
                $onProgress(0, $total, 'documents');
            }

            foreach ($documents->values() as $index => $document) {
                $code = (string) $document->type;

                match ($code) {
                    'FATHER_PHOTO' => $this->students->setParentPhotoFromStored($family, 'FATHER', $document->storedFile()),
                    'MOTHER_PHOTO' => $this->students->setParentPhotoFromStored($family, 'MOTHER', $document->storedFile()),
                    default => $this->students->attachStoredDocument($student, $code, $document->storedFile(), $userId),
                };

                if ($onProgress !== null) {
                    $onProgress($index + 1, $total, 'documents');
                }
            }

            $fresh->forceFill([
                'status' => AdmissionApplication::APPROVED,
                'data' => $data,
                'student_id' => $student->id,
                'reviewed_by' => $userId,
                'reviewed_at' => now(),
            ]);
            $this->online->refreshColumns($fresh);
            $fresh->save();

            // An application made from an enquiry closes it as an admission.
            app(EnquiryService::class)->applicationApproved($fresh, $student, $userId);

            return $student->fresh(['currentEnrollment', 'guardians', 'documents']);
        });
    }

    /** @throws DomainRefusal */
    public function reject(AdmissionApplication $application, string $reason, ?int $userId = null): AdmissionApplication
    {
        $this->guardUndecided($application);

        $reason = trim($reason);

        if (mb_strlen($reason) < 5) {
            throw DomainRefusal::forField('rejectReason', __('Say why the application is rejected - the applicant sees this.'));
        }

        $application->forceFill([
            'status' => AdmissionApplication::REJECTED,
            'rejection_reason' => Str::limit($reason, 490),
            'reviewed_by' => $userId,
            'reviewed_at' => now(),
        ])->save();

        // Only a note on the enquiry: staff decide if the family still joins.
        app(EnquiryService::class)->applicationRejected($application, $reason, $userId);

        return $application;
    }

    /**
     * Remove an application from the register - a test, a duplicate. Soft:
     * the row and its files stay. An approved application stays, because
     * the student it made points back at it.
     *
     * @throws DomainRefusal
     */
    public function delete(AdmissionApplication $application): void
    {
        if ($application->status === AdmissionApplication::APPROVED) {
            throw new DomainRefusal(__('An approved application made a student and stays on the register.'));
        }

        $application->delete();
    }

    /** @throws DomainRefusal */
    private function guardUndecided(AdmissionApplication $application): void
    {
        if ($application->isDecided()) {
            throw new DomainRefusal(__('This application has already been :status.', ['status' => mb_strtolower(AdmissionApplication::statusLabel($application->status))]));
        }

        if ($application->isDraft()) {
            throw new DomainRefusal(__('The applicant has not submitted this application yet.'));
        }
    }

    /**
     * The student record's own keys, as StudentService::admit() takes them.
     * The application's own (contact mobile, declaration...) stay behind.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function forStudent(array $data): array
    {
        $out = array_diff_key($data, array_flip(['contact_mobile', 'absent_parent', 'sibling_admission_no', 'declaration']));

        if (empty($out['sibling_ids'])) {
            unset($out['sibling_ids']);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function known(array $data): array
    {
        $out = [];

        foreach (array_intersect_key($data, array_flip([...array_keys($this->form->fields()), 'sibling_ids'])) as $key => $value) {
            $out[$key] = is_string($value) && trim($value) === '' ? null : (is_string($value) ? trim($value) : $value);
        }

        return $out;
    }

    private function changed(mixed $before, mixed $after): bool
    {
        return (string) (is_bool($before) ? (int) $before : $before) !== (string) (is_bool($after) ? (int) $after : $after);
    }
}
