<?php

namespace App\Livewire\FrontDesk;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Appointment;
use App\Models\User;
use App\Services\AppointmentService;
use App\Services\VisitorService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Parent appointments (appointments-plan.md §5): a parent asks from the app
 * to meet the office, the accounts or the principal; the desk confirms a
 * time, declines, and afterwards marks the meeting done or "did not come".
 * A parent who phones is written in here straight away (Add, source Desk).
 *
 * Thin by ADR-002: who sees which appointment and every rule - including
 * "somebody else already decided this one" - is AppointmentService's. The
 * page polls every 30 seconds, so a confirm made from the phone shows here.
 */
class AppointmentList extends Component
{
    use InteractsWithToasts, WithPagination;

    /** The drawer's action panels. */
    public const ACT_CONFIRM = 'confirm';

    public const ACT_DECLINE = 'decline';

    public const ACT_DONE = 'done';

    /** The date filter's choices. */
    public const WHEN_ANY = 'any';

    public const WHEN_TODAY = 'today';

    public const WHEN_UPCOMING = 'upcoming';

    public const WHEN_CUSTOM = 'custom';

    private const WHENS = [self::WHEN_ANY, self::WHEN_TODAY, self::WHEN_UPCOMING, self::WHEN_CUSTOM];

    /** An Appointment status, or 'all'. */
    #[Url(except: Appointment::WAITING)]
    public string $status = Appointment::WAITING;

    #[Url(except: self::WHEN_ANY)]
    public string $when = self::WHEN_ANY;

    #[Url(except: '')]
    public string $from = '';

    #[Url(except: '')]
    public string $to = '';

    /** An appointment_with code. */
    #[Url(as: 'with', except: '')]
    public string $meetWith = '';

    #[Url(except: '')]
    public string $search = '';

    /** The appointment open in the drawer; in the URL so the bell's link opens it. */
    #[Url(as: 'appointment')]
    public ?int $viewingId = null;

    /** The appointment the "Remove this appointment?" box asks about. */
    public ?int $removingId = null;

    /** The "Who checks appointments" drawer is open. */
    public bool $choosingHandler = false;

    /** The login picked in that drawer; '' for everybody with the page. */
    public string $handlerId = '';

    /** Which panel of the drawer is open: '', confirm, decline or done. */
    public string $act = '';

    /** @var array{confirmed_on: string, confirmed_time: string, meet_staff_id: string, note_to_parent: string} */
    public array $confirmForm = ['confirmed_on' => '', 'confirmed_time' => '', 'meet_staff_id' => '', 'note_to_parent' => ''];

    /** @var array{reason: string, note: string} */
    public array $declineForm = ['reason' => '', 'note' => ''];

    public bool $addToVisitorBook = true;

    /** The status the drawer showed: a write against another means somebody acted meanwhile. */
    public string $seenStatus = '';

    /** The desk form (a parent who phoned or walked in). */
    public bool $adding = false;

    /** @var array<string, string> */
    public array $form = [];

    public string $pickClass = '';

    public string $pickSection = '';

    public function mount(): void
    {
        abort_unless(Gate::allows('frontdesk.appointments'), 403);

        if ($this->status !== 'all' && ! in_array($this->status, self::statuses(), true)) {
            $this->status = Appointment::WAITING;
        }

        if (! in_array($this->when, self::WHENS, true)) {
            $this->when = self::WHEN_ANY;
        }

        // Opened from the bell or a push: show the appointment, whatever
        // status it has now, and keep the list on that status.
        if ($this->viewingId) {
            $appointment = $this->find($this->viewingId);

            if ($appointment) {
                $this->status = $appointment->status;
                $this->prefill($appointment);
            } else {
                $this->viewingId = null;
            }
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['status', 'when', 'from', 'to', 'meetWith', 'search'], true)) {
            $this->resetPage();
        }

        if ($property === 'when' && $this->when !== self::WHEN_CUSTOM) {
            $this->from = '';
            $this->to = '';
        }
    }

    public function clearFilters(): void
    {
        $this->reset('when', 'from', 'to', 'meetWith', 'search');
        $this->status = Appointment::WAITING;
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return $this->status !== Appointment::WAITING || $this->when !== self::WHEN_ANY
            || $this->meetWith !== '' || $this->search !== '';
    }

    /** The strip's "Show today's": confirmed, today. */
    public function showToday(): void
    {
        $this->status = Appointment::CONFIRMED;
        $this->when = self::WHEN_TODAY;
        $this->from = '';
        $this->to = '';
        $this->resetPage();
    }

    public function showWaiting(): void
    {
        $this->status = Appointment::WAITING;
        $this->when = self::WHEN_ANY;
        $this->from = '';
        $this->to = '';
        $this->resetPage();
    }

    // -------------------------------------------------------------- drawer

    public function view(int $id): void
    {
        $appointment = $this->find($id);

        if (! $appointment) {
            $this->toastError(__('This appointment is no longer on the list.'));

            return;
        }

        $this->adding = false;
        $this->viewingId = $id;
        $this->prefill($appointment);
    }

    public function closePanel(): void
    {
        $this->viewingId = null;
        $this->removingId = null;
        $this->adding = false;
        $this->act = '';
        $this->form = [];
        $this->resetValidation();
    }

    public function openAct(string $act): void
    {
        if (! in_array($act, [self::ACT_CONFIRM, self::ACT_DECLINE, self::ACT_DONE], true)) {
            return;
        }

        if ($this->denies('frontdesk.appointments:edit')) {
            return;
        }

        $appointment = $this->viewingId ? $this->find($this->viewingId) : null;

        if (! $appointment) {
            $this->closePanel();

            return;
        }

        $this->prefill($appointment);
        $this->act = $act;
    }

    public function cancelAct(): void
    {
        $this->act = '';
        $this->resetValidation();
    }

    // -------------------------------------------------------------- remove

    /** The red Remove button: ask first, in the app's own box. */
    public function confirmRemove(): void
    {
        if ($this->viewingId && Gate::allows(AppointmentService::DELETE)) {
            // The box replaces the drawer, as on Complaints.
            $this->removingId = $this->viewingId;
            $this->viewingId = null;
            $this->act = '';
        }
    }

    // ------------------------------------------- who checks appointments

    #[Can('settings.permissions')]
    public function startChoosingHandler(AppointmentService $appointments): void
    {
        $this->handlerId = (string) ($appointments->handler()?->id ?? '');
        $this->choosingHandler = true;
        $this->resetValidation();
    }

    public function cancelChoosingHandler(): void
    {
        $this->choosingHandler = false;
        $this->resetValidation();
    }

    #[Can('settings.permissions')]
    public function saveHandler(AppointmentService $appointments): void
    {
        try {
            $appointments->setHandler($this->user(), $this->handlerId === '' ? null : (int) $this->handlerId);
        } catch (ValidationException $e) {
            $this->addError('handlerId', (string) collect($e->errors())->flatten()->first());

            return;
        }

        $this->choosingHandler = false;
        $this->toast($this->handlerId === ''
            ? __('Everybody with the Appointments page is told again.')
            : __('Saved. Only this person is told now, and the dashboard card is theirs.'));
    }

    public function cancelRemove(): void
    {
        $this->removingId = null;
    }

    #[Can('frontdesk.appointments:delete')]
    public function remove(AppointmentService $appointments): void
    {
        $appointment = $this->removingId ? $this->find($this->removingId) : null;
        $this->removingId = null;

        if (! $appointment) {
            return;
        }

        $appointments->remove($this->user(), $appointment);
        $this->closePanel();
        $this->toast(__('Appointment for :name removed.', ['name' => $appointment->student?->fullName() ?? __('a student')]));
    }

    #[Can('frontdesk.appointments:edit')]
    public function confirm(AppointmentService $appointments): void
    {
        $appointment = $this->viewingId ? $this->find($this->viewingId) : null;

        if (! $appointment) {
            $this->closePanel();

            return;
        }

        $rescheduling = $appointment->status === Appointment::CONFIRMED;
        $this->resetValidation();

        $saved = $this->attempt(fn () => $appointments->confirm($this->user(), $appointment, [
            'confirmed_on' => $this->confirmForm['confirmed_on'],
            'confirmed_time' => $this->confirmForm['confirmed_time'],
            'meet_staff_id' => $this->confirmForm['meet_staff_id'] !== '' ? (int) $this->confirmForm['meet_staff_id'] : null,
            'note_to_parent' => trim($this->confirmForm['note_to_parent']) !== '' ? trim($this->confirmForm['note_to_parent']) : null,
            'seen_status' => $this->seenStatus,
        ]), 'confirmForm');

        if (! $saved instanceof Appointment) {
            return;
        }

        // The drawer now shows it as saved - the next action starts from here.
        $this->prefill($saved);
        $this->toast($rescheduling
            ? __('Time changed. The parent is told on the app.')
            : __('Appointment confirmed. The parent is told on the app.'));
    }

    #[Can('frontdesk.appointments:edit')]
    public function decline(AppointmentService $appointments, LookupCatalogue $lookups): void
    {
        $appointment = $this->viewingId ? $this->find($this->viewingId) : null;

        if (! $appointment) {
            $this->closePanel();

            return;
        }

        $this->resetValidation();
        $reasonId = $lookups->find('appointment_decline_reason', $this->declineForm['reason']);

        if ($reasonId === null) {
            $this->addError('declineForm.reason', __('Choose why it is declined.'));

            return;
        }

        $note = trim($this->declineForm['note']);

        $saved = $this->attempt(
            fn () => $appointments->decline($this->user(), $appointment, $reasonId, $note !== '' ? $note : null, $this->seenStatus),
            'declineForm',
            ['reason_id' => 'reason', 'decline_reason_id' => 'reason', 'decline_note' => 'note'],
        );

        if (! $saved instanceof Appointment) {
            return;
        }

        // The drawer now shows it as saved - the next action starts from here.
        $this->prefill($saved);
        $this->toast(__('Appointment declined. The parent is told on the app.'));
    }

    #[Can('frontdesk.appointments:edit')]
    public function markDone(AppointmentService $appointments): void
    {
        $this->finish($appointments, false);
    }

    #[Can('frontdesk.appointments:edit')]
    public function markNoShow(AppointmentService $appointments): void
    {
        $this->finish($appointments, true);
    }

    private function finish(AppointmentService $appointments, bool $noShow): void
    {
        $appointment = $this->viewingId ? $this->find($this->viewingId) : null;

        if (! $appointment) {
            $this->closePanel();

            return;
        }

        $this->resetValidation();
        $toBook = ! $noShow && $this->addToVisitorBook && Gate::allows('frontdesk.visitors:add');

        $saved = $this->attempt(fn () => $appointments->markDone($this->user(), $appointment, $noShow, $toBook, $this->seenStatus), 'doneForm');

        if (! $saved instanceof Appointment) {
            return;
        }

        // The drawer now shows it as saved - the next action starts from here.
        $this->prefill($saved);
        $this->toast(match (true) {
            $noShow => __('Marked as did not come.'),
            $toBook => __('Marked as met, and written in the visitor book.'),
            default => __('Marked as met.'),
        });
    }

    // ----------------------------------------------------------- desk entry

    #[Can('frontdesk.appointments:add')]
    public function startAdding(): void
    {
        $this->viewingId = null;
        $this->act = '';
        $this->adding = true;
        $this->pickClass = '';
        $this->pickSection = '';
        $this->resetValidation();

        $this->form = [
            'student_id' => '',
            'meet_with' => '',
            'slot' => '',
            'confirmed_on' => Carbon::today()->toDateString(),
            'confirmed_time' => '',
            'meet_staff_id' => '',
            'reason' => '',
        ];
    }

    /** A new class always empties the section and the student - never a guess. */
    public function updatedPickClass(): void
    {
        $this->pickSection = '';
        $this->form['student_id'] = '';
    }

    public function updatedPickSection(): void
    {
        $this->form['student_id'] = '';
    }

    /** A slot picked on the desk form puts its start in the time box. */
    public function updatedFormSlot(): void
    {
        if (($this->form['confirmed_time'] ?? '') === '') {
            $code = $this->form['slot'] ?? '';
            $this->form['confirmed_time'] = self::slotStart($code, app(LookupCatalogue::class)->labelFor('appointment_slot', $code)) ?? '';
        }
    }

    #[Can('frontdesk.appointments:add')]
    public function saveDesk(AppointmentService $appointments, LookupCatalogue $lookups): void
    {
        if (! $this->adding) {
            return;
        }

        $this->resetValidation();
        $form = $this->form;

        $missing = array_filter([
            'student_id' => $form['student_id'] === '' ? __('Choose the student.') : null,
            'meet_with' => $form['meet_with'] === '' ? __('Choose whom the parent will meet.') : null,
            'confirmed_on' => $form['confirmed_on'] === '' ? __('Choose the date.') : null,
            'confirmed_time' => $form['confirmed_time'] === '' ? __('Write the time.') : null,
            'reason' => trim($form['reason']) === '' ? __('Write why the parent wants to meet.') : null,
        ]);

        foreach ($missing as $field => $message) {
            $this->addError('form.'.$field, $message);
        }

        if ($missing !== []) {
            return;
        }

        $saved = $this->attempt(fn () => $appointments->createAtDesk($this->user(), [
            'student_id' => (int) $form['student_id'],
            'meet_with_id' => $lookups->find('appointment_with', $form['meet_with']),
            'slot_id' => $lookups->find('appointment_slot', $form['slot']),
            'confirmed_on' => $form['confirmed_on'],
            'confirmed_time' => $form['confirmed_time'],
            'reason' => trim($form['reason']),
            'meet_staff_id' => $form['meet_staff_id'] !== '' ? (int) $form['meet_staff_id'] : null,
        ]), 'form', ['meet_with_id' => 'meet_with', 'slot_id' => 'slot']);

        if (! $saved instanceof Appointment) {
            return;
        }

        $this->toast(__('Appointment written in and confirmed.'));
        // Straight to it, on the list it now belongs to.
        $this->status = Appointment::CONFIRMED;
        $this->resetPage();
        $this->view((int) $saved->id);
    }

    // ------------------------------------------------------------- helpers

    /**
     * Runs one write. A field's error goes under its box; anything else -
     * "Already confirmed by Rina Pal." when the phone got there first - is a
     * toast, and the drawer shows the appointment as it now is.
     *
     * @param  callable(): mixed  $write
     * @param  array<string, string>  $rename  the service's field names → this form's
     */
    private function attempt(callable $write, string $bag, array $rename = []): mixed
    {
        try {
            return $write() ?? true;
        } catch (ValidationException $e) {
            $fields = property_exists($this, $bag) && is_array($this->{$bag}) ? array_keys($this->{$bag}) : [];
            $shown = false;

            foreach ($e->errors() as $key => $messages) {
                $field = $rename[$key] ?? $key;

                if (in_array($field, $fields, true)) {
                    $this->addError($bag.'.'.$field, (string) ($messages[0] ?? ''));
                    $shown = true;
                } else {
                    $this->toastError((string) ($messages[0] ?? __('This could not be saved.')));
                }
            }

            if (! $shown) {
                // The appointment moved on elsewhere: show where it is now.
                $this->act = '';
                $fresh = $this->viewingId ? $this->find($this->viewingId) : null;

                if ($fresh) {
                    $this->prefill($fresh);
                }
            }

            return false;
        }
    }

    private function find(int $id): ?Appointment
    {
        return app(AppointmentService::class)->findForStaff($this->user(), $id);
    }

    /** The confirm form starts from what the parent asked, or the time already given. */
    private function prefill(Appointment $appointment): void
    {
        $this->act = '';
        $this->seenStatus = $appointment->status;
        $this->resetValidation();

        $time = $appointment->confirmed_time
            ? substr((string) $appointment->confirmed_time, 0, 5)
            : (self::slotStart($appointment->slot?->code, $appointment->slot?->name) ?? '');

        $this->confirmForm = [
            'confirmed_on' => ($appointment->confirmed_on ?? $appointment->asked_on)?->toDateString() ?? '',
            'confirmed_time' => $time,
            'meet_staff_id' => $appointment->meet_staff_id ? (string) $appointment->meet_staff_id : '',
            'note_to_parent' => (string) ($appointment->note_to_parent ?? ''),
        ];
        $this->declineForm = ['reason' => '', 'note' => ''];
        $this->addToVisitorBook = true;
    }

    /**
     * Where a slot starts, as a time for the box - only a starting point,
     * the desk can change it. The built-in codes carry the 24-hour start
     * (S14_15 is 14:00); a school's own slot is read from its name, where
     * "9–10" is 09:00 and "2–3" 14:00 (a school day never starts before 7,
     * so 1 to 6 are afternoon).
     */
    public static function slotStart(?string $code, ?string $slot = null): ?string
    {
        if ($code !== null && preg_match('/^S(\d{2})_\d{2}$/', $code, $m) && (int) $m[1] <= 23) {
            return $m[1].':00';
        }

        if ($slot === null || ! preg_match('/^\s*(\d{1,2})(?:[:.](\d{2}))?\s*(am|pm)?/i', $slot, $m)) {
            return null;
        }

        $hour = (int) $m[1];
        $minute = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0;
        $meridiem = strtolower($m[3] ?? '');

        if ($meridiem === 'pm' && $hour < 12) {
            $hour += 12;
        } elseif ($meridiem === '' && $hour >= 1 && $hour <= 6) {
            $hour += 12;
        }

        return $hour <= 23 && $minute <= 59 ? sprintf('%02d:%02d', $hour, $minute) : null;
    }

    /** @return list<string> */
    public static function statuses(): array
    {
        return [Appointment::WAITING, Appointment::CONFIRMED, Appointment::DONE, Appointment::NO_SHOW, Appointment::DECLINED, Appointment::CANCELLED];
    }

    /** @return array{0: ?string, 1: ?string} the from and to the date filter stands for */
    private function range(): array
    {
        $today = Carbon::today()->toDateString();

        return match ($this->when) {
            self::WHEN_TODAY => [$today, $today],
            self::WHEN_UPCOMING => [$today, null],
            self::WHEN_CUSTOM => [$this->from !== '' ? $this->from : null, $this->to !== '' ? $this->to : null],
            default => [null, null],
        };
    }

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    #[Layout('components.layouts.app')]
    public function render(AppointmentService $appointments, LookupCatalogue $lookups)
    {
        $user = $this->user();
        [$from, $to] = $this->range();

        $rows = $appointments->staffQuery($user, [
            'status' => $this->status === 'all' ? null : $this->status,
            'from' => $from,
            'to' => $to,
            'meet_with_id' => $lookups->find('appointment_with', $this->meetWith),
            'search' => trim($this->search),
        ])->paginate(20);

        $viewing = $this->viewingId ? $this->find($this->viewingId) : null;
        $canEdit = Gate::allows('frontdesk.appointments:edit');
        $needsStaff = $this->adding || ($viewing && $this->act === self::ACT_CONFIRM);
        $classes = app(ClassSectionOptions::class);
        $visitors = app(VisitorService::class);

        return view('livewire.front-desk.appointments', [
            'rows' => $rows,
            'counts' => $appointments->counts($user),
            'statusOptions' => ['all' => __('All')] + collect(self::statuses())
                ->mapWithKeys(fn (string $s) => [$s => Appointment::statusLabel($s)])->all(),
            'whenOptions' => [
                self::WHEN_ANY => __('Any day'),
                self::WHEN_TODAY => __('Today'),
                self::WHEN_UPCOMING => __('Today and later'),
                self::WHEN_CUSTOM => __('Pick dates'),
            ],
            'meetWithOptions' => $lookups->options('appointment_with'),
            'slotOptions' => $this->adding ? $lookups->options('appointment_slot') : [],
            'declineReasons' => $viewing && $this->act === self::ACT_DECLINE ? $lookups->options('appointment_decline_reason') : [],
            'staff' => $needsStaff ? $visitors->staffOptions($viewing?->meet_staff_id ? (int) $viewing->meet_staff_id : null) : [],
            'classes' => $this->adding ? $classes->classes() : [],
            'pickSections' => $this->adding && $this->pickClass !== '' ? $classes->sections((int) $this->pickClass) : [],
            'pickStudents' => $this->adding && $this->pickClass !== ''
                ? $visitors->studentOptions((int) $this->pickClass, $this->pickSection !== '' ? (int) $this->pickSection : null)
                : [],
            'viewing' => $viewing,
            'canAdd' => Gate::allows('frontdesk.appointments:add'),
            'canEdit' => $canEdit,
            'canRemove' => Gate::allows(AppointmentService::DELETE),
            'canChooseHandler' => Gate::allows('settings.permissions'),
            'handler' => $appointments->handler(),
            'handlerOptions' => $this->choosingHandler ? $appointments->handlerOptions() : [],
            'removing' => $this->removingId ? $this->find($this->removingId) : null,
            'canBook' => Gate::allows('frontdesk.visitors:add'),
            'today' => Carbon::today(),
            'guide' => $this->guideSteps(),
        ])->title(__('Appointments'));
    }

    /** @return list<array{target?: string, title: string, body: string}> */
    private function guideSteps(): array
    {
        return array_values(array_filter([
            ['target' => '[data-guide="appointment-strip"]', 'title' => __('Waiting and today'), 'body' => __('How many parents are waiting for an answer, and how many are coming today.')],
            ['target' => '[data-guide="appointment-filters"]', 'title' => __('Find an appointment'), 'body' => __('Choose a status, a day and whom they meet, or search by the student or parent name or mobile.')],
            ['target' => '[data-guide="appointment-row"]', 'title' => __('Open an appointment'), 'body' => __('Press a row to confirm a time, decline, or mark the meeting done.')],
            Gate::allows('frontdesk.appointments:add') ? ['target' => '[data-guide="appointment-new"]', 'title' => __('A parent who phoned'), 'body' => __('Press Add appointment to write it in yourself. It is confirmed straight away.')] : null,
        ]));
    }
}
