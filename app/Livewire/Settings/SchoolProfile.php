<?php

namespace App\Livewire\Settings;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\School;
use App\Services\AcademicStructureService;
use App\Services\RteService;
use App\Services\TimetableSetupService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Queue\BackgroundWork;
use App\Support\Queue\SelfTick;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * School basic details and logo.
 *
 * These fields are not decoration: the name, address, affiliation number and
 * logo print on every marksheet, transfer certificate, receipt and ID card. A
 * typo here is a typo on a legal document.
 */
class SchoolProfile extends Component
{
    use InteractsWithToasts, WithFileUploads;

    public School $school;

    /** @var array<string, mixed> */
    public array $form = [];

    /** Deliberately not named upload(): WithFileUploads owns that name on $wire. */
    public $logo = null;

    /** The print header (letterhead image) being chosen. */
    public $printHeader = null;

    public bool $confirmingHeaderRemoval = false;

    public bool $confirmingLogoRemoval = false;

    /** The confirm box before Stop on the Background work card. */
    public bool $confirmingQueueStop = false;

    /** So the message can say whether the logo went up too. */
    public bool $logoJustReplaced = false;

    /**
     * The government's RTE rate per child for the session open in the
     * header, in rupees a year; blank is no limit (design §5.10). Saved
     * through RteService with the rest of the page - moved here from Fee
     * setup (owner, 2026-10-06).
     */
    public string $rteRate = '';

    /**
     * Save the teacher limits over every teacher's own as well, not only for
     * the teachers who have none. Off again after each save.
     */
    public bool $limitsForEveryTeacher = false;

    /**
     * The ERP's own cron, on or off (owner, 2026-11-25): while queued work
     * waits - a big fee payments import - the site keeps it moving itself,
     * every browser closed (App\Support\Queue\SelfTick). Off by default
     * (owner, 2026-12-04): an import still keeps itself going until it ends.
     */
    public bool $selfTick = false;

    public function mount(SchoolContext $context): void
    {
        abort_unless(auth()->check(), 403);

        $this->school = $context->school() ?? School::query()->firstOrFail();

        $this->form = $this->school->only([
            'name', 'code', 'admission_prefix', 'affiliation_no', 'udise_code', 'email', 'phone',
            'website', 'principal_name', 'address', 'city', 'district', 'pin',
            'established_year',
        ]) + [
            // The school's values from Settings -> Lists; a school saved before
            // the board list existed still has its built-in board.
            'board' => $this->school->board
                ?? app(LookupCatalogue::class)->firstMappedTo('board', (string) $this->school->board_code),
            'state_code' => $this->school->state_code,
            'rte_quota_percent' => $this->school->rteQuotaText(),
            // The boards the school offers (school_boards), main board included.
            'boards' => $this->school->offeredBoardCodes(),
            // The school's point on the map, for staff attendance by location.
            'latitude' => self::coordinate($this->school->latitude ?? null),
            'longitude' => self::coordinate($this->school->longitude ?? null),
        ] + $this->teacherLimits();

        $this->loadRteRate();
        $this->selfTick = (bool) ($this->school->self_tick ?? false);
    }

    /** A saved coordinate as the box shows it: up to 7 decimals, no trailing zeros. */
    private static function coordinate(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return rtrim(rtrim(number_format((float) $value, 7, '.', ''), '0'), '.');
    }

    /** The school's teacher limits, as the form's fields. */
    private function teacherLimits(): array
    {
        $limits = $this->school->teacherLimitDefaults();

        return [
            'teacher_max_per_day' => (string) $limits['max_per_day'],
            'teacher_max_per_week' => (string) $limits['max_per_week'],
            'teacher_max_in_a_row' => (string) $limits['max_in_a_row'],
        ];
    }

    private function loadRteRate(): void
    {
        $rate = app(RteService::class)->rate();
        $this->rteRate = $rate === null ? '' : Money::group($rate, paise: fmod(round($rate * 100), 100.0) !== 0.0);
    }

    /**
     * Has the rate box moved off the saved rate? Untouched, Save details
     * leaves the rate - and its activity log - alone. Anything that is not
     * a number counts as changed, so RteService refuses it.
     */
    private function rteRateChanged(): bool
    {
        $saved = app(RteService::class)->rate();
        $typed = trim($this->rteRate);

        if ($typed === '') {
            return $saved !== null;
        }

        $parsed = Money::parse($typed);

        return $parsed === null || $saved === null || ! Money::same($parsed, $saved);
    }

    /**
     * The main board is always offered: picking a new one ticks it. The old
     * one stays ticked - its students are still on it - until it is unticked.
     */
    public function updatedFormBoard(mixed $value): void
    {
        if (is_string($value) && $value !== '' && ! in_array($value, $this->form['boards'] ?? [], true)) {
            $this->form['boards'][] = $value;
        }
    }

    /**
     * Every active board on the list, plus any the school offers that the
     * list has since switched off - a box that vanished would quietly untick it.
     *
     * @return array<string, string>
     */
    private function boardChoices(): array
    {
        $catalogue = app(LookupCatalogue::class);
        $choices = $catalogue->options('board');

        foreach ($this->form['boards'] ?? [] as $code) {
            if (is_string($code) && ! isset($choices[$code]) && ($label = $catalogue->labelFor('board', $code))) {
                $choices[$code] = __(':value (inactive)', ['value' => $label]);
            }
        }

        return $choices;
    }

    #[Can('settings.school:edit')]
    public function save(AcademicStructureService $structure): void
    {
        $this->validate([
            'form.name' => ['required', 'string', 'max:255'],
            'form.code' => ['nullable', 'string', 'max:30'],
            'form.admission_prefix' => ['nullable', 'string', 'max:10', 'regex:/^\s*[A-Za-z0-9]+\s*$/'],
            'form.board' => ['required', Rule::in(app(LookupCatalogue::class)->codes('board'))],
            'form.boards' => ['array'],
            'form.boards.*' => ['string', Rule::in(app(LookupCatalogue::class)->codes('board'))],
            'form.affiliation_no' => ['nullable', 'string', 'max:50'],
            'form.udise_code' => ['nullable', 'digits:11'],
            'form.rte_quota_percent' => ['required', 'numeric', 'min:1', 'max:100', 'regex:/^\s*\d{1,3}(\.\d)?\s*$/'],
            'form.email' => ['nullable', 'email', 'max:255'],
            'form.phone' => ['nullable', 'string', 'max:20'],
            'form.website' => ['nullable', 'url', 'max:255'],
            'form.principal_name' => ['nullable', 'string', 'max:120'],
            'form.address' => ['nullable', 'string', 'max:500'],
            'form.city' => ['nullable', 'string', 'max:80'],
            'form.district' => ['nullable', 'string', 'max:80'],
            'form.state_code' => ['nullable', Rule::in(app(LookupCatalogue::class)->codes('state'))],
            'form.pin' => ['nullable', 'digits:6'],
            'form.established_year' => ['nullable', 'integer', 'min:1800', 'max:'.now()->year],
            // Up to 7 decimals (about 1 cm); both or neither.
            'form.latitude' => ['nullable', 'required_with:form.longitude', 'numeric', 'between:-90,90', 'regex:/^\s*-?\d{1,2}(\.\d{1,7})?\s*$/'],
            'form.longitude' => ['nullable', 'required_with:form.latitude', 'numeric', 'between:-180,180', 'regex:/^\s*-?\d{1,3}(\.\d{1,7})?\s*$/'],
            'form.teacher_max_per_day' => ['required', 'integer', 'min:1', 'max:12'],
            'form.teacher_max_per_week' => ['required', 'integer', 'min:1', 'max:60', 'gte:form.teacher_max_per_day'],
            'form.teacher_max_in_a_row' => ['required', 'integer', 'min:1', 'max:12', 'lte:form.teacher_max_per_day'],
            'logo' => ['nullable', 'image', 'max:4096'],
            'printHeader' => ['nullable', 'image', 'max:6144'],
        ], [
            'form.udise_code.digits' => __('A UDISE code is 11 digits.'),
            'form.rte_quota_percent.min' => __('The RTE quota is between 1 and 100%.'),
            'form.rte_quota_percent.max' => __('The RTE quota is between 1 and 100%.'),
            'form.rte_quota_percent.regex' => __('Give the RTE quota as a number with at most one decimal place, for example 25 or 12.5.'),
            'form.admission_prefix.regex' => __('Use letters and digits only — the hyphen is added for you.'),
            'form.admission_prefix.max' => __('Keep the prefix to 10 characters.'),
            'form.established_year.max' => __('A school cannot have been established in the future.'),
            'form.teacher_max_per_week.gte' => __('Periods a week cannot be fewer than periods a day.'),
            'form.teacher_max_in_a_row.lte' => __('Periods in a row cannot be more than periods a day.'),
            'form.latitude.required_with' => __('Give both latitude and longitude, or leave both blank.'),
            'form.longitude.required_with' => __('Give both latitude and longitude, or leave both blank.'),
            'form.latitude.between' => __('Latitude is a number between -90 and 90, for example 26.9124336.'),
            'form.longitude.between' => __('Longitude is a number between -180 and 180, for example 75.7872709.'),
            'form.latitude.regex' => __('Latitude is a number with at most 7 decimal places, for example 26.9124336.'),
            'form.longitude.regex' => __('Longitude is a number with at most 7 decimal places, for example 75.7872709.'),
            'logo.max' => __('The logo must be under 4 MB.'),
            'printHeader.max' => __('The print header must be under 6 MB.'),
            'printHeader.image' => __('The print header is an image — PNG or JPG.'),
        ], [
            'form.name' => __('school name'),
            'form.board' => __('board'),
            'form.boards' => __('boards'),
            'form.boards.*' => __('board'),
            'form.state_code' => __('state'),
            'form.udise_code' => __('UDISE code'),
            'form.rte_quota_percent' => __('RTE quota'),
            'form.pin' => __('PIN code'),
            'form.latitude' => __('latitude'),
            'form.longitude' => __('longitude'),
            'form.teacher_max_per_day' => __('periods a day'),
            'form.teacher_max_per_week' => __('periods a week'),
            'form.teacher_max_in_a_row' => __('periods in a row'),
        ]);

        $this->form['admission_prefix'] = School::normaliseAdmissionPrefix($this->form['admission_prefix'] ?? null);
        $this->logoJustReplaced = $this->logo !== null;

        // The main board is always one of the boards on offer.
        $this->form['boards'] = array_values(array_unique([...array_filter((array) ($this->form['boards'] ?? [])), $this->form['board']]));

        $this->resetErrorBag('rteRate');
        $rate = null;

        try {
            // One transaction: a refused rate saves none of the details, and
            // refused details save no rate. The rate goes through RteService
            // exactly as it did on Fee setup.
            DB::transaction(function () use ($structure, &$rate) {
                if ($this->rteRateChanged()) {
                    $rate = app(RteService::class)->setRate($this->rteRate);
                }

                $structure->saveSchool($this->school, $this->form, $this->logo);

                app(TimetableSetupService::class)->setDefaultLimits($this->school, [
                    'max_per_day' => $this->form['teacher_max_per_day'],
                    'max_per_week' => $this->form['teacher_max_per_week'],
                    'max_in_a_row' => $this->form['teacher_max_in_a_row'],
                ], $this->limitsForEveryTeacher);

                if ((bool) ($this->school->self_tick ?? false) !== $this->selfTick) {
                    $this->school->update(['self_tick' => $this->selfTick]);
                }
            });
        } catch (DomainRefusal $refusal) {
            // Nothing was saved; the record in memory must not say otherwise.
            $this->school->refresh();
            $this->logoJustReplaced = false;
            $refusal->field === 'rteRate'
                ? $this->addError('rteRate', $refusal->getMessage())
                : $this->addError('form.'.($refusal->field ?? 'boards'), $refusal->getMessage());
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->loadRteRate();
        $this->limitsForEveryTeacher = false;
        $this->form['latitude'] = self::coordinate($this->school->latitude ?? null);
        $this->form['longitude'] = self::coordinate($this->school->longitude ?? null);

        if ($this->printHeader) {
            $structure->replacePrintHeader($this->school, $this->printHeader);
            $this->printHeader = null;
        }

        $this->logo = null;
        $this->school->refresh();

        if ($this->logoJustReplaced) {
            // The sidebar and the sign-in screen live in the layout, and
            // Livewire never re-renders that on a component update - the logo
            // would sit unchanged there until the next page load. Navigating
            // is the honest way to make "it appears everywhere" true.
            session()->flash('status', __('School details and logo saved. The new logo is in use everywhere.'));

            $this->redirectRoute('settings.school', navigate: true);

            return;
        }

        $this->toast(match (true) {
            $rate === null => __('School details saved.'),
            $rate->amount === null => __('School details saved. No government rate set: the whole covered fee is claimed.'),
            default => __('School details saved. Government rate: :amount a year per child.', ['amount' => Money::rupees((float) $rate->amount, paise: fmod(round((float) $rate->amount * 100), 100.0) !== 0.0)]),
        });
    }

    #[Can('settings.school:delete')]
    public function removePrintHeader(AcademicStructureService $structure): void
    {
        $structure->removePrintHeader($this->school);

        $this->confirmingHeaderRemoval = false;
        $this->school->refresh();

        $this->toast(__('Print header removed. Documents now print a header made from the school’s details.'));
    }

    #[Can('settings.school:delete')]
    public function removeLogo(AcademicStructureService $structure): void
    {
        $structure->removeLogo($this->school);

        $this->confirmingLogoRemoval = false;
        $this->school->refresh();

        session()->flash('status', __('Logo removed. The school initial is shown in its place.'));

        $this->redirectRoute('settings.school', navigate: true);
    }

    /**
     * Background work -> Restart (owner, 2026-11-26): failed jobs and today's
     * failed or stopped daily tasks back on the queue, and the work started.
     */
    #[Can('settings.school:edit')]
    public function restartBackgroundWork(BackgroundWork $work): void
    {
        $done = $work->restart();

        $this->toast($done['retried'] + $done['freed'] + $done['tasks'] === 0
            ? __('Background work started. There was nothing failed or stuck to restart.')
            : __('Background work restarted: :retried failed job(s) and :tasks daily task(s) queued again, :freed stuck job(s) freed.', $done));
    }

    /**
     * Background work -> Stop: the queue emptied, imports going on stopped
     * (they can be carried on from their page), today's unfinished daily
     * tasks stopped.
     */
    #[Can('settings.school:edit')]
    public function stopBackgroundWork(BackgroundWork $work): void
    {
        $done = $work->stop(auth()->user()?->name);
        $this->confirmingQueueStop = false;

        $this->toast(__('Background work stopped: :jobs job(s) taken off the queue, :imports import(s) and :tasks daily task(s) stopped.', $done));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        return view('livewire.settings.school-profile', [
            // Both are lists the school manages (Settings -> Lists).
            'boards' => app(LookupCatalogue::class)->options('board'),
            'boardChoices' => $this->boardChoices(),
            'states' => app(LookupCatalogue::class)->options('state'),
            // The rate is per session: the box says which one it is for.
            'rteSession' => app(SchoolContext::class)->session()?->name,
            // The background work's status card (owner, 2026-11-25: "job ka keya status hai wo vi pata chale").
            'queue' => app(SelfTick::class)->status(),
        ]);
    }
}
