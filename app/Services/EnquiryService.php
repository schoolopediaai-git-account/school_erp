<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AdmissionApplication;
use App\Models\AdmissionEnquiry;
use App\Models\AdmissionEnquiryFollowUp;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Notifications\EnquiryFollowUpsDue;
use App\Support\Admissions\AdmissionDocumentRules;
use App\Support\Admissions\AdmissionFormCatalogue;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Notifications\AssignedKinds;
use App\Support\Push\Notify;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admission enquiries and their follow ups (front-desk-module.md §4;
 * M23-17, M23-18, M23-22, M23-23). The one place their rules live - the
 * Enquiries page, the report, the morning reminder and the application
 * screens all come here.
 *
 * The status rules (§4.3):
 *
 *   - a new enquiry is NEW;
 *   - the first follow up on a NEW enquiry makes it FOLLOW_UP, unless the
 *     follow up chooses another status;
 *   - staff may move it to FOLLOW_UP, REGISTRATION or REJECTED - REJECTED
 *     needs a reason from the school's list, and a note when that reason
 *     works as OTHER;
 *   - ADMISSION is never chosen: it comes only when the enquiry's application
 *     is approved and a student is made. After that the enquiry is closed;
 *   - every status change is a follow up row (status_from -> status_to), so
 *     the history shows who changed what and when. Follow ups are never
 *     changed or removed.
 */
class EnquiryService
{
    public function __construct(
        private readonly LookupCatalogue $lookups,
        private readonly SchoolContext $context,
        private readonly DocumentNumberService $numbers,
        private readonly AdmissionFormCatalogue $form,
        private readonly AdmissionSettingsService $settings,
    ) {}

    // ================================================================ enquiry

    /**
     * The enquiry form's rules - the drawer shows these errors under each box.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $schoolId = $this->context->schoolId();

        return [
            'child_name' => ['required', 'string', 'max:120'],
            'guardian_name' => ['required', 'string', 'max:120'],
            'mobile' => ['required', 'digits:10', 'regex:/^[6-9]/'],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string', 'max:300'],
            'school_class_id' => ['required', 'integer', Rule::exists('school_classes', 'id')->where('school_id', $schoolId)],
            'children_count' => ['nullable', 'integer', 'min:1', 'max:10'],
            'note' => ['nullable', 'string', 'max:1000'],
            'enquired_on' => ['required', 'date', 'before_or_equal:today'],
            'next_follow_up_on' => ['nullable', 'date', 'after_or_equal:enquired_on'],
            'assigned_staff_id' => ['nullable', 'integer', Rule::exists('staff', 'id')->where('school_id', $schoolId)],
            'source_code' => ['required', 'string', Rule::in($this->lookups->codes('enquiry_source'))],
            'reference_code' => ['nullable', 'string', Rule::in($this->lookups->codes('enquiry_reference'))],
            'academic_session_id' => ['required', 'integer', Rule::exists('academic_sessions', 'id')->where('school_id', $schoolId)],
        ];
    }

    /** @return array<string, string> the words a validation message uses for each field */
    public function attributes(): array
    {
        return [
            'child_name' => __('child’s name'),
            'guardian_name' => __('parent’s name'),
            'mobile' => __('mobile number'),
            'school_class_id' => __('class'),
            'children_count' => __('number of children'),
            'enquired_on' => __('enquiry date'),
            'next_follow_up_on' => __('next follow up date'),
            'assigned_staff_id' => __('staff'),
            'source_code' => __('how they heard of us'),
            'reference_code' => __('who sent them'),
            'academic_session_id' => __('session'),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'mobile.digits' => __('Type the 10 digit mobile number.'),
            'mobile.regex' => __('A mobile number starts with 6, 7, 8 or 9.'),
            'enquired_on.before_or_equal' => __('The enquiry date cannot be in the future.'),
            'next_follow_up_on.after_or_equal' => __('The next follow up cannot be before the enquiry date.'),
        ];
    }

    /**
     * The values a new enquiry starts with: today, one child, the session
     * admissions are open for.
     *
     * @return array<string, mixed>
     */
    public function blank(): array
    {
        return [
            'child_name' => '',
            'guardian_name' => '',
            'mobile' => '',
            'email' => '',
            'address' => '',
            'school_class_id' => '',
            'children_count' => '1',
            'note' => '',
            'enquired_on' => today()->toDateString(),
            'next_follow_up_on' => '',
            'assigned_staff_id' => '',
            'source_code' => '',
            'reference_code' => '',
            'academic_session_id' => (string) ($this->settings->session()?->id ?? $this->context->sessionId() ?? ''),
        ];
    }

    /**
     * Add an enquiry, or change one. A new one is NEW; changing an enquiry
     * never changes its status (that is a follow up).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function save(?AdmissionEnquiry $enquiry, array $data, ?int $userId = null): AdmissionEnquiry
    {
        $data['mobile'] = substr((string) preg_replace('/\D/', '', (string) ($data['mobile'] ?? '')), -10);
        $data = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $data);

        $values = Validator::make($data, $this->rules(), $this->messages(), $this->attributes())->validate();
        $values['children_count'] = (int) ($values['children_count'] ?? 1);

        $previous = $enquiry?->assigned_staff_id !== null ? (int) $enquiry->assigned_staff_id : null;

        $saved = DB::transaction(function () use ($enquiry, $values, $userId) {
            if ($enquiry === null) {
                $enquiry = new AdmissionEnquiry(['status' => AdmissionEnquiry::NEW, 'created_by' => $userId]);
            } else {
                $enquiry = AdmissionEnquiry::query()->lockForUpdate()->findOrFail($enquiry->id);
            }

            // A closed enquiry has no follow up to make.
            if (! $enquiry->exists || $enquiry->isOpen()) {
                $enquiry->next_follow_up_on = $values['next_follow_up_on'] ?? null;
            }

            unset($values['next_follow_up_on']);
            $enquiry->fill($values)->save();

            return $enquiry;
        });

        $assignee = $saved->assigned_staff_id !== null ? (int) $saved->assigned_staff_id : null;

        if ($assignee !== null && $assignee !== $previous) {
            $this->notifyAssignee($saved, $userId);
        }

        return $saved;
    }

    /**
     * Tell the person who is to follow the family up: the bell, and a push
     * to their phone. Not when they gave it to themselves, and never for a
     * staff member without a login.
     */
    private function notifyAssignee(AdmissionEnquiry $enquiry, ?int $userId): void
    {
        $login = Staff::query()->with('user')->find($enquiry->assigned_staff_id)?->user;

        if (! $login instanceof User || ($userId !== null && (int) $login->id === $userId)) {
            return;
        }

        $class = $enquiry->schoolClass()->value('name');

        try {
            Notify::make(AssignedKinds::ENQUIRY)->forStaff()
                ->title(__('New enquiry to follow up'))
                ->body($class
                    ? __(':child (:class) - call :parent on :mobile.', ['child' => $enquiry->child_name, 'class' => $class, 'parent' => $enquiry->guardian_name, 'mobile' => $enquiry->mobile])
                    : __(':child - call :parent on :mobile.', ['child' => $enquiry->child_name, 'parent' => $enquiry->guardian_name, 'mobile' => $enquiry->mobile]))
                ->url(route('admissions.enquiries', ['assigned' => $enquiry->assigned_staff_id], false))
                // A tap opens the app's Assigned screen on its Enquiries tab.
                ->route(AssignedKinds::ROUTE)
                ->id($enquiry->id)
                ->data(['enquiry_id' => $enquiry->id, 'tab' => AssignedKinds::tab(AssignedKinds::ENQUIRY)])
                ->icon('students')
                ->send($login);
        } catch (\Throwable $e) {
            // The enquiry is saved; a failed message must not undo that.
            report($e);
        }
    }

    /**
     * Remove an enquiry (a test, a duplicate). Soft: the row and its follow
     * ups stay. An enquiry that became an admission stays.
     *
     * @throws DomainRefusal
     */
    public function remove(AdmissionEnquiry $enquiry): void
    {
        if ($enquiry->status === AdmissionEnquiry::ADMISSION) {
            throw new DomainRefusal(__('This child was admitted from this enquiry, so it stays on the list.'));
        }

        $enquiry->delete();
    }

    /**
     * The same mobile number seen before (M23-18): the newest other enquiry
     * with it, in any session, or null. A note for staff, never a block -
     * one family may ask about two children.
     */
    public function previousWithMobile(?string $mobile, ?int $exceptId = null): ?AdmissionEnquiry
    {
        $digits = substr((string) preg_replace('/\D/', '', (string) $mobile), -10);

        if (strlen($digits) !== 10) {
            return null;
        }

        return AdmissionEnquiry::query()
            ->where('mobile', $digits)
            ->when($exceptId, fn ($q, $id) => $q->whereKeyNot($id))
            ->with('schoolClass')
            ->orderByDesc('enquired_on')
            ->orderByDesc('id')
            ->first();
    }

    // ============================================================= follow up

    /**
     * Write down one talk with the family, and move the status if asked.
     *
     * @param  array<string, mixed>  $data  followed_on, mode_code, note, status, next_follow_up_on, reject_reason_code, reject_note
     *
     * @throws ValidationException|DomainRefusal
     */
    public function followUp(AdmissionEnquiry $enquiry, array $data, ?int $userId = null): AdmissionEnquiryFollowUp
    {
        $data = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $data);
        $rejecting = ($data['status'] ?? null) === AdmissionEnquiry::REJECTED;

        $values = Validator::make($data, [
            'followed_on' => ['required', 'date', 'before_or_equal:today'],
            'mode_code' => ['nullable', 'string', Rule::in($this->lookups->codes('followup_mode'))],
            'note' => ['required', 'string', 'max:1000'],
            'status' => ['nullable', 'string', Rule::in(AdmissionEnquiry::CHOOSABLE)],
            'next_follow_up_on' => ['nullable', 'date', 'after_or_equal:followed_on'],
            'reject_reason_code' => [Rule::requiredIf($rejecting), 'nullable', 'string', Rule::in($this->lookups->codes('enquiry_reject_reason'))],
            'reject_note' => ['nullable', 'string', 'max:500'],
        ], [
            'followed_on.before_or_equal' => __('The date cannot be in the future.'),
            'next_follow_up_on.after_or_equal' => __('The next follow up cannot be before this one.'),
            'reject_reason_code.required' => __('Choose why the family is not joining.'),
            'note.required' => __('Write what was said.'),
        ], [
            'followed_on' => __('date'),
            'mode_code' => __('how'),
            'note' => __('what was said'),
            'next_follow_up_on' => __('next follow up date'),
            'reject_reason_code' => __('reason'),
            'reject_note' => __('reason note'),
        ])->validate();

        if ($rejecting && $this->lookups->mapsTo('enquiry_reject_reason', $values['reject_reason_code'] ?? null) === 'OTHER' && blank($values['reject_note'] ?? null)) {
            throw ValidationException::withMessages(['reject_note' => __('Write the reason in a few words.')]);
        }

        return DB::transaction(function () use ($enquiry, $values, $userId, $rejecting) {
            $fresh = AdmissionEnquiry::query()->lockForUpdate()->findOrFail($enquiry->id);

            if ($fresh->status === AdmissionEnquiry::ADMISSION) {
                throw new DomainRefusal(__('This child is already admitted. There is nothing more to follow up.'));
            }

            $from = $fresh->status;
            $to = $values['status'] ?? null;

            // The first talk with a new family moves it on by itself.
            if ($to === null && $from === AdmissionEnquiry::NEW) {
                $to = AdmissionEnquiry::FOLLOW_UP;
            }

            $status = $to ?? $from;
            $next = $values['next_follow_up_on'] ?? null;
            $note = (string) $values['note'];

            if ($rejecting) {
                // The reason goes into the history too, in words.
                $reason = $this->lookups->labelFor('enquiry_reject_reason', $values['reject_reason_code']);
                $note .= ' — '.__('Reason: :reason', ['reason' => trim($reason.(filled($values['reject_note'] ?? null) ? ': '.$values['reject_note'] : ''))]);
            }

            $row = $this->writeFollowUp($fresh, [
                'followed_on' => $values['followed_on'],
                'mode_code' => $values['mode_code'] ?? null,
                'note' => Str::limit($note, 1000, ''),
                'status_from' => $from,
                'status_to' => $to,
                'next_follow_up_on' => $status === AdmissionEnquiry::REJECTED ? null : $next,
            ], $userId);

            $fresh->status = $status;
            $fresh->next_follow_up_on = $status === AdmissionEnquiry::REJECTED ? null : $next;

            if ($status === AdmissionEnquiry::REJECTED) {
                if ($rejecting) {
                    $fresh->reject_reason_code = $values['reject_reason_code'];
                    $fresh->reject_note = $values['reject_note'] ?? null;
                }
            } else {
                $fresh->reject_reason_id = null;
                $fresh->reject_note = null;
            }

            $fresh->save();

            return $row;
        });
    }

    // =========================================================== application

    /**
     * "Make an application" (M23-22): a new application from the enquiry,
     * with the child's name, the parent, the mobile and the class already
     * filled in, for the office to complete and approve on Applications. The
     * enquiry moves to REGISTRATION and points at it.
     *
     * The application starts as NEEDS_REVIEW, not DRAFT: a DRAFT is the
     * family's own online form, which staff cannot open or approve. Source
     * ENQUIRY says where it came from.
     *
     * @throws DomainRefusal
     */
    public function makeApplication(AdmissionEnquiry $enquiry, ?int $userId = null): AdmissionApplication
    {
        return DB::transaction(function () use ($enquiry, $userId) {
            $fresh = AdmissionEnquiry::query()->lockForUpdate()->findOrFail($enquiry->id);

            if ($fresh->status === AdmissionEnquiry::ADMISSION) {
                throw new DomainRefusal(__('This child is already admitted.'));
            }

            if ($fresh->admission_application_id !== null && AdmissionApplication::query()->whereKey($fresh->admission_application_id)->exists()) {
                throw new DomainRefusal(__('An application has already been made from this enquiry.'));
            }

            $session = $fresh->academicSession()->first();

            if ($session === null) {
                throw new DomainRefusal(__('Choose the session on the enquiry first.'));
            }

            $serial = $this->numbers->next(OnlineAdmissionService::SERIES, $session->id);
            [$first, $last] = $this->splitName($fresh->child_name);

            $data = [
                ...$this->form->blank(),
                'school_class_id' => $fresh->school_class_id,
                'first_name' => $first,
                'last_name' => $last,
                'contact_mobile' => $fresh->mobile,
                'father_name' => $fresh->guardian_name,
                'father_mobile' => $fresh->mobile,
                'father_email' => $fresh->email,
                'permanent_address' => $fresh->address,
            ];

            $application = new AdmissionApplication([
                'academic_session_id' => $session->id,
                'serial' => $serial,
                'application_no' => OnlineAdmissionService::formatNumber($session, $serial),
                'source' => AdmissionApplication::ENQUIRY,
                'status' => AdmissionApplication::NEEDS_REVIEW,
                'data' => array_filter($data, fn ($v) => $v !== null),
                'document_rules' => app(AdmissionDocumentRules::class)->snapshot(),
                'step' => 1,
                'created_by' => $userId,
                'submitted_at' => now(),
            ]);
            app(OnlineAdmissionService::class)->refreshColumns($application);
            $application->save();

            $from = $fresh->status;

            $this->writeFollowUp($fresh, [
                'followed_on' => today()->toDateString(),
                'note' => __('Application :no made from this enquiry.', ['no' => $application->application_no]),
                'status_from' => $from,
                'status_to' => AdmissionEnquiry::REGISTRATION,
                'next_follow_up_on' => $fresh->next_follow_up_on?->toDateString(),
            ], $userId);

            $fresh->forceFill([
                'status' => AdmissionEnquiry::REGISTRATION,
                'admission_application_id' => $application->id,
                'reject_reason_id' => null,
                'reject_note' => null,
            ])->save();

            return $application;
        });
    }

    /**
     * The enquiry's application was approved and made a student (M23-23):
     * the enquiry becomes ADMISSION and points at the student. Called inside
     * the approval's own transaction, so both happen or neither does.
     */
    public function applicationApproved(AdmissionApplication $application, Student $student, ?int $userId = null): void
    {
        $enquiry = AdmissionEnquiry::query()->where('admission_application_id', $application->id)->lockForUpdate()->first();

        if ($enquiry === null || $enquiry->status === AdmissionEnquiry::ADMISSION) {
            return;
        }

        $this->writeFollowUp($enquiry, [
            'followed_on' => today()->toDateString(),
            'note' => __('Admitted as :admission from application :no.', ['admission' => $student->admission_no, 'no' => $application->application_no]),
            'status_from' => $enquiry->status,
            'status_to' => AdmissionEnquiry::ADMISSION,
            'next_follow_up_on' => null,
        ], $userId);

        $enquiry->forceFill([
            'status' => AdmissionEnquiry::ADMISSION,
            'student_id' => $student->id,
            'next_follow_up_on' => null,
            'reject_reason_id' => null,
            'reject_note' => null,
        ])->save();
    }

    /**
     * The enquiry's application was rejected: a note in its history. The
     * status stays - staff decide whether the family is still joining.
     */
    public function applicationRejected(AdmissionApplication $application, string $reason, ?int $userId = null): void
    {
        $enquiry = AdmissionEnquiry::query()->where('admission_application_id', $application->id)->first();

        if ($enquiry === null) {
            return;
        }

        $this->writeFollowUp($enquiry, [
            'followed_on' => today()->toDateString(),
            'note' => Str::limit(__('Application :no was rejected: :reason', ['no' => $application->application_no, 'reason' => $reason]), 1000, ''),
            'status_from' => $enquiry->status,
            'status_to' => null,
            'next_follow_up_on' => null,
        ], $userId);
    }

    // ================================================================ lists

    /**
     * The Enquiries list as the filters leave it (status apart - the tabs
     * count every status of this same list).
     *
     * @param  array<string, mixed>  $filters  search, class, source, assigned, from, to, due (today|late), session
     * @return Builder<AdmissionEnquiry>
     */
    public function filtered(array $filters): Builder
    {
        $today = today()->toDateString();
        $source = $this->lookups->find('enquiry_source', $filters['source'] ?? null);

        return AdmissionEnquiry::query()
            ->search($filters['search'] ?? null)
            ->when($filters['class'] ?? null, fn ($q, $class) => $q->where('school_class_id', (int) $class))
            ->when(filled($filters['source'] ?? null), fn ($q) => $q->where('source_id', $source ?? 0))
            ->when($filters['assigned'] ?? null, fn ($q, $staff) => $q->where('assigned_staff_id', (int) $staff))
            ->when($filters['session'] ?? null, fn ($q, $session) => $q->where('academic_session_id', (int) $session))
            ->when($this->date($filters['from'] ?? null), fn ($q, $from) => $q->whereDate('enquired_on', '>=', $from))
            ->when($this->date($filters['to'] ?? null), fn ($q, $to) => $q->whereDate('enquired_on', '<=', $to))
            ->when(($filters['due'] ?? null) === 'today', fn ($q) => $q->whereIn('status', AdmissionEnquiry::OPEN)->whereDate('next_follow_up_on', $today))
            ->when(($filters['due'] ?? null) === 'late', fn ($q) => $q->whereIn('status', AdmissionEnquiry::OPEN)->whereDate('next_follow_up_on', '<', $today));
    }

    /**
     * How many in each status, for the tabs.
     *
     * @param  Builder<AdmissionEnquiry>  $query
     * @return array<string, int>
     */
    public function counts(Builder $query): array
    {
        return (clone $query)
            ->reorder()
            ->selectRaw('status, COUNT(*) AS n')
            ->groupBy('status')
            ->pluck('n', 'status')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /**
     * Follow ups due today and the ones left from before - the strip on the
     * Enquiries page and the Dashboard tile read the same numbers.
     *
     * @return array{today: int, late: int}
     */
    public function due(?int $staffId = null, ?Carbon $on = null, ?int $sessionId = null): array
    {
        $day = ($on ?? today())->toDateString();

        $row = AdmissionEnquiry::query()
            ->whereIn('status', AdmissionEnquiry::OPEN)
            ->when($sessionId, fn ($q, $id) => $q->where('academic_session_id', $id))
            ->whereNotNull('next_follow_up_on')
            ->whereDate('next_follow_up_on', '<=', $day)
            ->when($staffId, fn ($q, $id) => $q->where('assigned_staff_id', $id))
            ->selectRaw('SUM(next_follow_up_on = ?) AS today_n, SUM(next_follow_up_on < ?) AS late_n', [$day, $day])
            ->toBase()
            ->first();

        return ['today' => (int) ($row->today_n ?? 0), 'late' => (int) ($row->late_n ?? 0)];
    }

    // ============================================================= reminder

    /**
     * The morning reminder (M23-26): each member of staff with open enquiries
     * due today or left from before gets one bell notification - never two
     * on the same day, however often this runs. Staff without a login, or
     * with a blocked one, are skipped. Returns how many were sent.
     */
    public function remindAssigned(?Carbon $on = null): int
    {
        $day = ($on ?? today())->toDateString();
        $sent = 0;

        $staffIds = AdmissionEnquiry::query()
            ->dueBy($day)
            ->whereNotNull('assigned_staff_id')
            ->distinct()
            ->pluck('assigned_staff_id')
            ->map(fn ($id) => (int) $id);

        foreach ($staffIds as $staffId) {
            $staff = Staff::query()->active()->whereNotNull('user_id')->find($staffId);
            $user = $staff ? User::query()->whereNull('blocked_at')->find($staff->user_id) : null;

            if ($user === null) {
                continue;
            }

            $due = $this->due($staffId, Carbon::parse($day));

            if ($due['today'] + $due['late'] === 0) {
                continue;
            }

            $sent += DB::transaction(function () use ($user, $staffId, $due, $day) {
                // The login's row is the lock: two runs at once send once.
                User::query()->whereKey($user->id)->lockForUpdate()->first();

                $already = DatabaseNotification::query()
                    ->where('type', EnquiryFollowUpsDue::class)
                    ->where('notifiable_type', $user->getMorphClass())
                    ->where('notifiable_id', $user->id)
                    ->where('created_at', '>=', Carbon::parse($day)->subDay())
                    ->get(['data'])
                    ->contains(fn (DatabaseNotification $n) => ($n->data['on'] ?? null) === $day && (int) ($n->data['staff_id'] ?? 0) === $staffId);

                if ($already) {
                    return 0;
                }

                $user->notify(new EnquiryFollowUpsDue($due['today'], $due['late'], $staffId, $day));

                return 1;
            });
        }

        return $sent;
    }

    // ================================================================ report

    /**
     * Where admissions come from (M23-27): for each source, how many enquired,
     * how many registered (an application made, or at Registration or
     * Admission now), how many were admitted; and why families said no.
     *
     * @param  array<string, mixed>  $filters  session, class, from, to
     * @return array{sources: list<array{code: string|null, label: string, enquiries: int, registered: int, admitted: int, rejected: int}>, totals: array{enquiries: int, registered: int, admitted: int, rejected: int}, reasons: list<array{label: string, count: int}>}
     */
    public function report(array $filters): array
    {
        $base = $this->filtered([
            'session' => $filters['session'] ?? null,
            'class' => $filters['class'] ?? null,
            'from' => $filters['from'] ?? null,
            'to' => $filters['to'] ?? null,
        ]);

        $registered = "(status IN ('REGISTRATION','ADMISSION') OR admission_application_id IS NOT NULL)";

        $rows = (clone $base)
            ->toBase()
            ->selectRaw("source_id, COUNT(*) AS enquiries, SUM({$registered}) AS registered, SUM(status = 'ADMISSION') AS admitted, SUM(status = 'REJECTED') AS rejected")
            ->groupBy('source_id')
            ->get()
            ->keyBy('source_id');

        $sources = [];

        // Every source on the school's list, in its order - a source nobody
        // came from is worth seeing too - then any retired one still in use.
        $ids = array_values(array_unique([...array_map(fn ($code) => $this->lookups->id('enquiry_source', $code), array_keys($this->lookups->options('enquiry_source'))), ...$rows->keys()->map(fn ($id) => (int) $id)->all()]));

        foreach ($ids as $id) {
            $row = $rows->get($id);
            $sources[] = [
                'code' => $this->lookups->code($id),
                'label' => (string) ($this->lookups->label($id) ?? __('Unknown')),
                'enquiries' => (int) ($row->enquiries ?? 0),
                'registered' => (int) ($row->registered ?? 0),
                'admitted' => (int) ($row->admitted ?? 0),
                'rejected' => (int) ($row->rejected ?? 0),
            ];
        }

        $totals = [
            'enquiries' => array_sum(array_column($sources, 'enquiries')),
            'registered' => array_sum(array_column($sources, 'registered')),
            'admitted' => array_sum(array_column($sources, 'admitted')),
            'rejected' => array_sum(array_column($sources, 'rejected')),
        ];

        $reasons = (clone $base)
            ->toBase()
            ->where('status', AdmissionEnquiry::REJECTED)
            ->selectRaw('reject_reason_id, COUNT(*) AS n')
            ->groupBy('reject_reason_id')
            ->orderByDesc('n')
            ->get()
            ->map(fn ($r) => [
                'label' => (string) ($this->lookups->label($r->reject_reason_id !== null ? (int) $r->reject_reason_id : null) ?? __('No reason given')),
                'count' => (int) $r->n,
            ])
            ->values()
            ->all();

        return ['sources' => $sources, 'totals' => $totals, 'reasons' => $reasons];
    }

    /** A share as a whole percent, or null when there is nothing to share. */
    public static function percent(int $part, int $whole): ?int
    {
        return $whole > 0 ? (int) round($part * 100 / $whole) : null;
    }

    // ============================================================= internals

    /** @param  array<string, mixed>  $values */
    private function writeFollowUp(AdmissionEnquiry $enquiry, array $values, ?int $userId): AdmissionEnquiryFollowUp
    {
        return AdmissionEnquiryFollowUp::create([
            'school_id' => $enquiry->school_id,
            'admission_enquiry_id' => $enquiry->id,
            'user_id' => $userId,
            ...$values,
        ]);
    }

    /** @return array{0: string, 1: string|null} first name, the rest as last name */
    private function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = (string) array_shift($parts);

        return [Str::limit($first, 60, ''), $parts === [] ? null : Str::limit(implode(' ', $parts), 60, '')];
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value)?->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
