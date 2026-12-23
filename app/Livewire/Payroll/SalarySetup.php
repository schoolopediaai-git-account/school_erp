<?php

namespace App\Livewire\Payroll;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Payroll\PayrollSetting;
use App\Models\Payroll\SalaryComponent;
use App\Models\Payroll\SalaryTemplate;
use App\Models\Payroll\StaffSalaryStructure;
use App\Models\Staff;
use App\Services\Payroll\PayrollSettingsService;
use App\Services\Payroll\SalarySetupService;
use App\Support\Context\SchoolContext;
use App\Support\Payroll\Rupees;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Payroll -> Salary setup (M16-02, payroll design §4, §16.3).
 *
 * Three tabs. "Staff salaries" opens first: one monthly figure per person,
 * typed straight into the list - most small schools never break a salary
 * up. "Advanced: CTC break-up" keeps the parts a salary is made of
 * (components) and ready-made templates, as two steps. "Payroll settings"
 * has how days are counted and the PF and ESI rates.
 *
 * A row whose salary is broken up (or paid by the hour) has no inline box:
 * its Edit opens the full salary drawer, where the template is optional.
 *
 * Every change goes through SalarySetupService (ADR-002): this class holds
 * what is being typed and shows what the service says. A template change and
 * a raise are previewed staff by staff before anything is written; nothing
 * is ever edited in place - a salary is a new version from a date (ADR-011).
 *
 * Everything here is `payroll.structure`.
 */
class SalarySetup extends Component
{
    use InteractsWithToasts, WithPagination;

    public const TAB_STAFF = 'staff';

    public const TAB_ADVANCED = 'advanced';

    public const TAB_SETTINGS = 'settings';

    public const TABS = [self::TAB_STAFF, self::TAB_ADVANCED, self::TAB_SETTINGS];

    private const PER_PAGE = 25;

    #[Url]
    public string $tab = self::TAB_STAFF;

    /** The step inside "Advanced": 1 components, 2 templates. */
    #[Url]
    public int $step = 1;

    // ------------------------------------------------------ staff list filters

    #[Url]
    public string $search = '';

    /** '' everybody, 'missing' no salary yet. */
    #[Url]
    public string $show = '';

    /**
     * The inline "Monthly salary" boxes of the rows showing, by staff id.
     * Only the page in view is kept, so the payload stays small.
     *
     * @var array<int|string, string>
     */
    public array $monthly = [];

    // ------------------------------------------------------------ the drawers

    /** The component drawer: null closed, 0 a new one, else its id. */
    #[Locked]
    public ?int $componentId = null;

    /** @var array<string, mixed> */
    public array $componentForm = [];

    public string $slabFrom = '';

    /** @var list<array{from: string, to: string, amount: string}> */
    public array $bands = [];

    /** The template drawer: null closed, 0 a new one, else its id. */
    #[Locked]
    public ?int $templateId = null;

    /** @var array{name: string, lines: array<int, array{on: bool, value: string}>} */
    public array $templateForm = ['name' => '', 'lines' => []];

    public string $templateFrom = '';

    /** The template change preview is showing. */
    #[Locked]
    public bool $templatePreviewing = false;

    /** The staff drawer: the staff member's id, or null. */
    #[Locked]
    public ?int $staffId = null;

    /** @var array<string, mixed> */
    public array $salary = [];

    /** The bulk raise drawer is open. */
    #[Locked]
    public bool $raiseOpen = false;

    /** @var array{component_id: string, mode: string, value: string, from: string, template_id: string} */
    public array $raise = ['component_id' => '', 'mode' => 'percent', 'value' => '', 'from' => '', 'template_id' => ''];

    #[Locked]
    public bool $raisePreviewing = false;

    // ------------------------------------------------------------ confirmations

    #[Locked]
    public ?int $confirmingComponentRemoval = null;

    #[Locked]
    public ?int $confirmingTemplateRemoval = null;

    // ------------------------------------------------------------ settings tab

    /** @var array<string, mixed> */
    public array $settings = [];

    public string $settingsFrom = '';

    public function mount(): void
    {
        $this->authorize('payroll.structure');

        // An old bookmark (?tab=setup&step=N) still lands somewhere sensible.
        if ($this->tab === 'setup') {
            $this->tab = $this->step >= 3 ? self::TAB_STAFF : self::TAB_ADVANCED;
        }

        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = self::TAB_STAFF;
        }

        $this->step = max(1, min($this->step, 2));

        if (! in_array($this->show, ['', 'missing'], true)) {
            $this->show = '';
        }

        $this->loadSettings();
    }

    // ================================================================ moving

    public function showTab(string $tab): void
    {
        $this->tab = in_array($tab, self::TABS, true) ? $tab : self::TAB_STAFF;
        $this->resetErrorBag();
    }

    /** 1 components, 2 templates (both under Advanced); 3 the staff list. */
    public function goToStep(int $step): void
    {
        if ($step >= 3) {
            $this->tab = self::TAB_STAFF;

            return;
        }

        $this->step = max(1, $step);
        $this->tab = self::TAB_ADVANCED;
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'show'], true)) {
            $this->resetPage();
            $this->monthly = [];
        }

        // Typing again clears the old error under that box.
        if (str_starts_with($property, 'monthly.')) {
            $this->resetErrorBag($property);
        }

        if (str_starts_with($property, 'templateForm') || $property === 'templateFrom') {
            $this->templatePreviewing = false;
        }

        if (str_starts_with($property, 'raise.')) {
            $this->raisePreviewing = false;
        }
    }

    // ============================================================ start here

    #[Can('payroll.structure')]
    public function seedDefaults(): void
    {
        $added = app(SalarySetupService::class)->seedDefaults();

        $added > 0
            ? $this->toast(trans_choice('{1}Added 1 usual component.|[2,*]Added :count usual components. Rename, switch off or add to them.', $added, ['count' => $added]))
            : $this->toastInfo(__('The usual components are already here.'));
    }

    #[Can('payroll.structure')]
    public function seedFromGross(): void
    {
        try {
            $count = app(SalarySetupService::class)->seedFromGrossSalary();
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->tab = self::TAB_STAFF;
        $this->monthly = [];

        $count > 0
            ? $this->toast(trans_choice('{1}1 staff member now has a salary: the gross on their record, as Basic.|[2,*]:count staff now have a salary: the gross on their record, as Basic. Break it up with a template when ready.', $count, ['count' => $count]))
            : $this->toastInfo(__('Nobody was left to start: every staff member with a gross salary on their record already has a salary here.'));
    }

    // ============================================================ components

    public function newComponent(): void
    {
        $this->resetErrorBag();
        $this->componentId = 0;
        $this->componentForm = [
            'name' => '', 'short_name' => '', 'kind' => SalaryComponent::KIND_EARNING, 'calc' => SalaryComponent::CALC_FIXED,
            'percent' => '', 'max_amount' => '', 'prorate' => true, 'counts_for_pf' => false, 'counts_for_esi' => true,
            'taxable' => true, 'bases' => [], 'ledger_id' => '',
        ];
        $this->bands = [];
    }

    public function editComponent(int $id): void
    {
        $component = SalaryComponent::query()->with('bases')->find($id);

        if ($component === null) {
            return;
        }

        $this->resetErrorBag();
        $this->componentId = $component->id;
        $this->componentForm = [
            'name' => $component->name,
            'short_name' => $component->short_name,
            'kind' => $component->kind,
            'calc' => $component->calc,
            'percent' => $component->percent === null ? '' : self::figure($component->percent),
            'max_amount' => $component->max_amount === null ? '' : self::figure($component->max_amount),
            'prorate' => $component->prorate,
            'counts_for_pf' => $component->counts_for_pf,
            'counts_for_esi' => $component->counts_for_esi,
            'taxable' => $component->taxable,
            // id => ticked, one box per earning it could be a percent of.
            'bases' => $component->bases->mapWithKeys(fn ($b) => [$b->id => true])->all(),
            // Empty = the usual salary ledger (or salary payable).
            'ledger_id' => $component->ledger_id === null ? '' : (string) $component->ledger_id,
        ];

        $this->loadBands($component);
    }

    /** An earning's ledger is never right for a deduction: switching the kind starts the ledger over. */
    public function updatedComponentForm(mixed $value, string $key): void
    {
        if ($key === 'kind') {
            $this->componentForm['ledger_id'] = '';
        }
    }

    public function closeComponent(): void
    {
        $this->componentId = null;
        $this->confirmingComponentRemoval = null;
        $this->resetErrorBag();
    }

    #[Can('payroll.structure')]
    public function saveComponent(): void
    {
        $this->resetErrorBag();
        $existing = $this->componentId ? SalaryComponent::query()->find($this->componentId) : null;

        try {
            $saved = app(SalarySetupService::class)->saveComponent([
                ...$this->componentForm,
                'bases' => array_keys(array_filter((array) ($this->componentForm['bases'] ?? []))),
            ], $existing);
        } catch (DomainRefusal $refusal) {
            $this->refused($refusal, 'componentForm');

            return;
        }

        $this->toast($existing ? __(':name saved.', ['name' => $saved->name]) : __(':name added.', ['name' => $saved->name]));

        // A new slab component stays open, so its bands can be filled in.
        if ($existing === null && $saved->calc === SalaryComponent::CALC_SLAB) {
            $this->editComponent($saved->id);

            return;
        }

        $this->closeComponent();
    }

    #[Can('payroll.structure')]
    public function toggleComponent(int $id): void
    {
        $component = SalaryComponent::query()->find($id);

        if ($component === null) {
            return;
        }

        app(SalarySetupService::class)->setComponentActive($component, ! $component->is_active);

        $component->is_active
            ? $this->toast(__(':name switched on.', ['name' => $component->name]))
            : $this->toastInfo(__(':name switched off. Old payslips still show it; new salaries leave it out.', ['name' => $component->name]));
    }

    #[Can('payroll.structure')]
    public function moveComponent(int $id, int $direction): void
    {
        $component = SalaryComponent::query()->find($id);

        if ($component !== null) {
            app(SalarySetupService::class)->moveComponent($component, $direction);
        }
    }

    public function askRemoveComponent(int $id): void
    {
        $this->confirmingComponentRemoval = SalaryComponent::query()->whereKey($id)->value('id');
    }

    public function cancelRemoveComponent(): void
    {
        $this->confirmingComponentRemoval = null;
    }

    #[Can('payroll.structure')]
    public function removeComponent(): void
    {
        $component = $this->confirmingComponentRemoval === null ? null : SalaryComponent::query()->find($this->confirmingComponentRemoval);
        $this->confirmingComponentRemoval = null;

        if ($component === null) {
            return;
        }

        $how = app(SalarySetupService::class)->removeComponent($component);
        $this->componentId = null;

        $how === 'deleted'
            ? $this->toast(__(':name deleted.', ['name' => $component->name]))
            : $this->toastInfo(__(':name is in use, so it was switched off, not deleted.', ['name' => $component->name]));
    }

    public function addBand(): void
    {
        $last = end($this->bands) ?: null;
        $from = $last !== null && $last['to'] !== '' && is_numeric(str_replace(',', '', $last['to']))
            ? (string) ((int) str_replace(',', '', $last['to']) + 1)
            : '';

        $this->bands[] = ['from' => $from, 'to' => '', 'amount' => ''];
    }

    public function removeBand(int $index): void
    {
        unset($this->bands[$index]);
        $this->bands = array_values($this->bands);
    }

    #[Can('payroll.structure')]
    public function saveSlab(): void
    {
        $component = $this->componentId ? SalaryComponent::query()->find($this->componentId) : null;

        if ($component === null) {
            return;
        }

        $this->resetErrorBag();

        try {
            app(SalarySetupService::class)->saveSlabs($component, $this->bands, $this->slabFrom);
        } catch (DomainRefusal $refusal) {
            match (true) {
                $refusal->field === 'slab_from' || $refusal->field === 'from' => $this->addError('slabFrom', $refusal->getMessage()),
                $refusal->field !== null && str_starts_with($refusal->field, 'bands') => $this->addError($refusal->field, $refusal->getMessage()),
                default => $this->toastError($refusal->getMessage()),
            };

            return;
        }

        $this->toast(__('Slab for :name saved from :date.', ['name' => $component->name, 'date' => Carbon::parse($this->slabFrom)->format('d/m/Y')]));
        $this->loadBands($component);
    }

    // ============================================================= templates

    public function newTemplate(): void
    {
        $this->resetErrorBag();
        $this->templateId = 0;
        $this->templatePreviewing = false;
        $this->templateFrom = app(SalarySetupService::class)->suggestedFrom()->toDateString();

        $lines = [];

        foreach ($this->lineComponents() as $component) {
            $lines[$component->id] = [
                // Basic is on every template; the rest are ticked as needed.
                'on' => $component->system_code === SalaryComponent::BASIC,
                'value' => $component->percent === null ? '' : self::figure($component->percent),
            ];
        }

        $this->templateForm = ['name' => '', 'lines' => $lines];
    }

    public function editTemplate(int $id): void
    {
        $template = SalaryTemplate::query()->with('lines')->find($id);

        if ($template === null) {
            return;
        }

        $this->resetErrorBag();
        $this->templateId = $template->id;
        $this->templatePreviewing = false;
        $this->templateFrom = app(SalarySetupService::class)->suggestedFrom()->toDateString();

        $given = $template->lines->keyBy('component_id');
        $lines = [];

        foreach ($this->lineComponents() as $component) {
            $line = $given->get($component->id);
            $lines[$component->id] = [
                'on' => $line !== null,
                'value' => $line?->value === null ? '' : self::figure($line->value),
            ];
        }

        $this->templateForm = ['name' => $template->name, 'lines' => $lines];
    }

    public function closeTemplate(): void
    {
        $this->templateId = null;
        $this->templatePreviewing = false;
        $this->confirmingTemplateRemoval = null;
        $this->resetErrorBag();
    }

    /** Save the template only: nobody's salary changes. */
    #[Can('payroll.structure')]
    public function saveTemplate(): void
    {
        $this->resetErrorBag();
        $existing = $this->templateId ? SalaryTemplate::query()->find($this->templateId) : null;

        try {
            $saved = app(SalarySetupService::class)->saveTemplate(
                ['name' => $this->templateForm['name'], 'lines' => $this->templateLines()],
                $existing,
            );
        } catch (DomainRefusal $refusal) {
            $this->refused($refusal, 'templateForm');

            return;
        }

        $this->toast($existing ? __('Template “:name” saved. Salaries already set stay as they are.', ['name' => $saved->name]) : __('Template “:name” added.', ['name' => $saved->name]));
        $this->closeTemplate();
    }

    /** Show what the change would do to the staff on this template. */
    #[Can('payroll.structure')]
    public function previewTemplate(): void
    {
        $this->resetErrorBag();
        $template = $this->templateId ? SalaryTemplate::query()->find($this->templateId) : null;

        if ($template === null) {
            return;
        }

        try {
            app(SalarySetupService::class)->previewTemplateChange($template, $this->templateLines(), $this->templateFrom);
        } catch (DomainRefusal $refusal) {
            $refusal->field === 'from' ? $this->addError('templateFrom', $refusal->getMessage()) : $this->refused($refusal, 'templateForm');

            return;
        }

        $this->templatePreviewing = true;
    }

    #[Can('payroll.structure')]
    public function applyTemplate(): void
    {
        $template = $this->templateId ? SalaryTemplate::query()->find($this->templateId) : null;

        if ($template === null || ! $this->templatePreviewing) {
            return;
        }

        try {
            $result = app(SalarySetupService::class)->applyTemplate($template, $this->templateLines(), $this->templateFrom);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(trans_choice(
            '{0}Template saved. No salary needed to change.|{1}Template saved, and 1 salary changed from :date.|[2,*]Template saved, and :count salaries changed from :date.',
            $result['applied'],
            ['count' => $result['applied'], 'date' => Carbon::parse($this->templateFrom)->format('d/m/Y')],
        ));
        $this->closeTemplate();
    }

    #[Can('payroll.structure')]
    public function toggleTemplate(int $id): void
    {
        $template = SalaryTemplate::query()->find($id);

        if ($template !== null) {
            app(SalarySetupService::class)->setTemplateActive($template, ! $template->is_active);
            $this->toastInfo($template->is_active ? __('Template “:name” switched on.', ['name' => $template->name]) : __('Template “:name” switched off. Salaries on it stay as they are.', ['name' => $template->name]));
        }
    }

    public function askRemoveTemplate(int $id): void
    {
        $this->confirmingTemplateRemoval = SalaryTemplate::query()->whereKey($id)->value('id');
    }

    public function cancelRemoveTemplate(): void
    {
        $this->confirmingTemplateRemoval = null;
    }

    #[Can('payroll.structure')]
    public function removeTemplate(): void
    {
        $template = $this->confirmingTemplateRemoval === null ? null : SalaryTemplate::query()->find($this->confirmingTemplateRemoval);
        $this->confirmingTemplateRemoval = null;

        if ($template === null) {
            return;
        }

        $how = app(SalarySetupService::class)->removeTemplate($template);
        $this->templateId = null;

        $how === 'deleted'
            ? $this->toast(__('Template “:name” deleted.', ['name' => $template->name]))
            : $this->toastInfo(__('Template “:name” is on staff salaries, so it was switched off, not deleted.', ['name' => $template->name]));
    }

    // ========================================================= staff salaries

    public function editSalary(int $staffId): void
    {
        $staff = Staff::query()->find($staffId);

        if ($staff === null) {
            return;
        }

        $setup = app(SalarySetupService::class);
        $this->resetErrorBag();
        $this->staffId = $staff->id;

        $from = $setup->suggestedFrom();
        $current = $setup->structureOn($staff, $from) ?? $setup->structureOn($staff, '2999-12-31');

        // A first salary starts when they joined, or the session did.
        if ($current === null) {
            $start = app(SchoolContext::class)->session()?->starts_on;
            $from = $staff->joined_on ?? $from;

            if ($start !== null && $from->lt($start)) {
                $from = $start->copy();
            }
        }

        $values = $current?->lines->keyBy('component_id') ?? collect();
        $lines = [];

        foreach ($this->lineComponents() as $component) {
            $line = $values->get($component->id);
            $lines[$component->id] = [
                'on' => $line !== null,
                'value' => $line === null
                    ? ($component->percent === null ? '' : self::figure($component->percent))
                    : ($line->value === null ? '' : self::figure($line->value)),
            ];
        }

        $this->salary = [
            'from' => $from->toDateString(),
            'template_id' => (string) ($current?->template_id ?? ''),
            'gross' => $current !== null && $this->needsStatedGross($lines) ? self::figure($current->gross) : '',
            'pay_basis' => $current->pay_basis ?? StaffSalaryStructure::PAY_MONTHLY,
            'hourly_rate' => $current?->hourly_rate === null ? '' : self::figure($current->hourly_rate),
            'lines' => $lines,
            'attendance_deduction' => $current?->attendance_deduction ?? true,
            'pf_applicable' => $current?->pf_applicable ?? filled($staff->pf_uan),
            'esi_applicable' => $current?->esi_applicable ?? filled($staff->esi_number),
            'pt_applicable' => $current?->pt_applicable ?? true,
            'note' => '',
        ];

        if ($current === null && $staff->gross_salary !== null && Rupees::cmp($staff->gross_salary, '0') > 0) {
            // Nothing set yet: start from the gross on the staff record.
            $this->salary['gross'] = self::figure($staff->gross_salary);
        }
    }

    public function closeSalary(): void
    {
        $this->staffId = null;
        $this->resetErrorBag();
    }

    /** A template picked in the drawer: its lines, keeping this person's Basic. */
    public function updatedSalaryTemplateId(): void
    {
        $template = $this->salary['template_id'] === '' ? null : SalaryTemplate::query()->with('lines')->find((int) $this->salary['template_id']);

        if ($template === null) {
            return;
        }

        $given = $template->lines->keyBy('component_id');

        foreach ($this->lineComponents() as $component) {
            $personal = $component->system_code === SalaryComponent::BASIC && $component->calc === SalaryComponent::CALC_FIXED;
            $line = $given->get($component->id);

            if ($personal && ($this->salary['lines'][$component->id]['on'] ?? false) && ($this->salary['lines'][$component->id]['value'] ?? '') !== '') {
                continue;
            }

            $this->salary['lines'][$component->id] = [
                'on' => $line !== null,
                'value' => $line?->value === null
                    ? ($component->percent === null ? '' : self::figure($component->percent))
                    : self::figure($line->value),
            ];
        }
    }

    /**
     * Paid by the hour: the hours are paid as Basic, so Basic is ticked for
     * them (its figure is not used - the sheet pays rate x hours).
     */
    public function updatedSalaryPayBasis(): void
    {
        $this->resetErrorBag(['salary.pay_basis', 'salary.hourly_rate']);

        if (($this->salary['pay_basis'] ?? '') !== StaffSalaryStructure::PAY_HOURLY) {
            return;
        }

        $basic = $this->lineComponents()->first(fn (SalaryComponent $c) => $c->system_code === SalaryComponent::BASIC);

        if ($basic !== null && ! ($this->salary['lines'][$basic->id]['on'] ?? false)) {
            $this->salary['lines'][$basic->id] = ['on' => true, 'value' => '0'];
        }
    }

    /** The gross-first path: break the gross typed into the template's parts. */
    public function splitGross(): void
    {
        $this->resetErrorBag('salary.gross');
        $template = $this->salary['template_id'] === '' ? null : SalaryTemplate::query()->with('lines')->find((int) $this->salary['template_id']);

        if ($template === null) {
            $this->addError('salary.template_id', __('Choose a template to split the gross into.'));

            return;
        }

        try {
            $split = app(SalarySetupService::class)->splitGross($template, (string) $this->salary['gross']);
        } catch (DomainRefusal $refusal) {
            $this->addError('salary.gross', $refusal->getMessage());

            return;
        }

        foreach ($split['values'] as $id => $value) {
            if (array_key_exists($id, $this->salary['lines'])) {
                $this->salary['lines'][$id] = ['on' => true, 'value' => $value === null ? '' : self::figure($value)];
            }
        }

        Rupees::isZero($split['unallocated'])
            ? $this->toastInfo(__('Split into the template. Check the figures, then save.'))
            : $this->toastInfo(__(':amount of the gross could not be placed in this template’s parts. Add it to an allowance, or check the template.', ['amount' => self::rupees($split['unallocated'])]));
    }

    #[Can('payroll.structure')]
    public function saveSalary(): void
    {
        $staff = $this->staffId ? Staff::query()->find($this->staffId) : null;

        if ($staff === null) {
            return;
        }

        $this->resetErrorBag();
        $setup = app(SalarySetupService::class);
        $before = $setup->structureOn($staff, $this->salary['from'] ?: now());

        try {
            $saved = $setup->saveStructure($staff, $this->salaryData(), (string) $this->salary['from']);
        } catch (DomainRefusal $refusal) {
            $this->refused($refusal, 'salary');

            return;
        }

        if ($before !== null && $saved->id === $before->id && ! $saved->wasChanged()) {
            $this->toastInfo(__('Nothing changed: this is the salary already in force.'));
        } else {
            $this->toast(__('Salary of :name saved from :date.', ['name' => $staff->fullName(), 'date' => $saved->effective_from->format('d/m/Y')]));
        }

        $this->closeSalary();
    }

    /**
     * The list's inline box: one monthly figure, no break-up. The service
     * picks the date, adds the usual components if there are none, and
     * keeps the staff record's gross in step.
     */
    #[Can('payroll.structure')]
    public function saveMonthly(int $staffId): void
    {
        $key = 'monthly.'.$staffId;
        $this->resetErrorBag($key);

        $staff = Staff::query()->where('status', 'ACTIVE')->find($staffId);

        if ($staff === null) {
            return;
        }

        $value = trim(str_replace(',', '', (string) ($this->monthly[$staffId] ?? '')));
        $setup = app(SalarySetupService::class);

        // A broken-up salary is changed in the drawer, never flattened here.
        $current = $setup->structureOn($staff, now());

        if ($current !== null && $setup->hasBreakup($current)) {
            $this->addError($key, __('This salary is broken into parts. Press Edit to change it.'));

            return;
        }

        if ($value === '') {
            $this->addError($key, __('Type the monthly salary.'));

            return;
        }

        try {
            $saved = $setup->saveMonthlySalary($staff, $value);
        } catch (DomainRefusal $refusal) {
            $this->addError($key, $refusal->getMessage());

            return;
        }

        unset($this->monthly[$staffId]);

        if ($saved === null) {
            $this->toastInfo(__('Nothing changed: this is the salary already in force.'));

            return;
        }

        $this->toast(__('Salary of :name saved from :date.', ['name' => $staff->fullName(), 'date' => $saved->effective_from->format('d/m/Y')]));
    }

    // ================================================================= raise

    public function openRaise(): void
    {
        $basic = SalaryComponent::query()->where('system_code', SalaryComponent::BASIC)->where('is_active', true)->value('id');

        $this->resetErrorBag();
        $this->raise = [
            'component_id' => (string) ($basic ?? ''),
            'mode' => 'percent',
            'value' => '',
            'from' => app(SalarySetupService::class)->suggestedFrom()->toDateString(),
            'template_id' => '',
        ];
        $this->raisePreviewing = false;
        $this->raiseOpen = true;
    }

    public function closeRaise(): void
    {
        $this->raiseOpen = false;
        $this->raisePreviewing = false;
        $this->resetErrorBag();
    }

    #[Can('payroll.structure')]
    public function previewRaise(): void
    {
        $this->resetErrorBag();

        try {
            app(SalarySetupService::class)->previewRaise($this->raiseSpec(), $this->raise['from']);
        } catch (DomainRefusal $refusal) {
            $this->refused($refusal, 'raise');

            return;
        }

        $this->raisePreviewing = true;
    }

    #[Can('payroll.structure')]
    public function applyRaise(): void
    {
        if (! $this->raisePreviewing) {
            return;
        }

        try {
            $result = app(SalarySetupService::class)->applyRaise($this->raiseSpec(), $this->raise['from']);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(trans_choice(
            '{0}No salary needed to change.|{1}1 salary raised from :date.|[2,*]:count salaries raised from :date.',
            $result['applied'],
            ['count' => $result['applied'], 'date' => Carbon::parse($this->raise['from'])->format('d/m/Y')],
        ));
        $this->closeRaise();
    }

    // ============================================================== settings

    #[Can('payroll.structure')]
    public function saveSettings(): void
    {
        $this->resetErrorBag();

        try {
            app(SalarySetupService::class)->saveSettings([
                ...$this->settings,
                'pf_wage_ceiling' => str_replace(',', '', (string) $this->settings['pf_wage_ceiling']),
                'esi_gross_limit' => str_replace(',', '', (string) $this->settings['esi_gross_limit']),
            ], $this->settingsFrom);
        } catch (DomainRefusal $refusal) {
            $refusal->field === 'from'
                ? $this->addError('settingsFrom', $refusal->getMessage())
                : $this->refused($refusal, 'settings');

            return;
        }

        $this->toast(__('Payroll settings saved from :date.', ['date' => Carbon::parse($this->settingsFrom)->format('d/m/Y')]));
        $this->loadSettings($this->settingsFrom);
    }

    /** The settings in force on the date chosen, to change from it. */
    public function updatedSettingsFrom(): void
    {
        if ($this->settingsFrom !== '') {
            $keep = $this->settingsFrom;
            $this->loadSettings($keep);
        }
    }

    // ================================================================ render

    #[Layout('components.layouts.app')]
    public function render(): View
    {
        $setup = app(SalarySetupService::class);
        $components = $setup->components();
        $templates = $setup->templates();
        $hasSalaries = StaffSalaryStructure::query()->exists();

        $data = [
            'components' => $components,
            'templates' => $templates,
            'hasSalaries' => $hasSalaries,
            // Old data: a gross on the staff record and no salary here yet.
            'grossOnRecord' => $this->tab === self::TAB_STAFF
                ? Staff::query()->where('status', 'ACTIVE')->where('gross_salary', '>', 0)->whereDoesntHave('salaryStructures')->count()
                : 0,
            'passed' => array_values(array_filter([
                $components->where('is_active', true)->isNotEmpty() ? 1 : null,
                $templates->isNotEmpty() ? 2 : null,
            ])),
            'calcLabels' => self::calcLabels(),
            'lineComponents' => $this->lineComponents(),
        ];

        if ($this->tab === self::TAB_SETTINGS) {
            $data['settingRows'] = PayrollSetting::query()->orderByDesc('effective_from')->get();
            $data['dayBases'] = self::dayBases();
        }

        if ($this->tab === self::TAB_ADVANCED && $this->step === 2) {
            $data['templateUse'] = $this->templateUse($templates);
        }

        if ($this->tab === self::TAB_STAFF) {
            $data['people'] = $this->staffPage($setup);
        }

        if ($this->componentId !== null) {
            $data['editingComponent'] = $this->componentId ? $components->firstWhere('id', $this->componentId) : null;
            $data['baseOptions'] = $components
                ->filter(fn (SalaryComponent $c) => $c->id !== $this->componentId && $c->isEarning() && ! $c->isStatutory() && ! $c->isManual() && $c->calc !== SalaryComponent::CALC_SLAB)
                ->values();
            $data['slabDates'] = $data['editingComponent'] ? $setup->slabDates($data['editingComponent']) : [];
            $kind = (string) ($this->componentForm['kind'] ?? SalaryComponent::KIND_EARNING);
            $data['ledgerOptions'] = SalarySetupService::takesLedger($kind, $data['editingComponent']?->system_code)
                ? $setup->ledgerOptions($kind, ($this->componentForm['ledger_id'] ?? '') === '' ? null : (int) $this->componentForm['ledger_id'])
                : null;
        }

        if ($this->templateId !== null) {
            $data['editingTemplate'] = $this->templateId ? $templates->firstWhere('id', $this->templateId) : null;
            $data['templateStaff'] = $data['editingTemplate'] ? ($data['templateUse'] ?? $this->templateUse($templates))[$this->templateId] ?? 0 : 0;
            $data['templatePreview'] = null;

            if ($this->templatePreviewing && $data['editingTemplate'] !== null) {
                try {
                    $data['templatePreview'] = $setup->previewTemplateChange($data['editingTemplate'], $this->templateLines(), $this->templateFrom);
                } catch (DomainRefusal) {
                    $this->templatePreviewing = false;
                }
            }
        }

        if ($this->staffId !== null) {
            $staff = Staff::query()->find($this->staffId);
            $data['editingStaff'] = $staff;
            $data['salaryPreview'] = $staff ? $setup->previewStructure($staff, $this->salaryData(), $this->salary['from'] ?: now()) : null;
            $data['salaryHistory'] = $staff
                ? StaffSalaryStructure::query()->with('template')->where('staff_id', $staff->id)->orderByDesc('effective_from')->limit(12)->get()
                : collect();
            $data['salaryTemplate'] = $this->salary['template_id'] === '' ? null : $templates->firstWhere('id', (int) $this->salary['template_id']);
            $data['needsGross'] = $this->needsStatedGross($this->salary['lines']);
        }

        if ($this->raiseOpen) {
            $data['raiseComponents'] = $components->filter(fn (SalaryComponent $c) => $c->is_active && $c->isEarning() && $c->calc === SalaryComponent::CALC_FIXED)->values();
            $data['raisePreview'] = null;

            if ($this->raisePreviewing) {
                try {
                    $data['raisePreview'] = $setup->previewRaise($this->raiseSpec(), $this->raise['from']);
                } catch (DomainRefusal) {
                    $this->raisePreviewing = false;
                }
            }
        }

        $data['guide'] = $this->guideSteps();

        return view('livewire.payroll.salary-setup', $data);
    }

    /** The walk-through for the tab and step showing - each its own guide id. */
    public function guideId(): string
    {
        return match ($this->tab) {
            self::TAB_SETTINGS => 'payroll-setup-settings',
            self::TAB_ADVANCED => $this->step === 2 ? 'payroll-setup-2' : 'payroll-setup-1',
            default => 'payroll-setup-staff',
        };
    }

    /**
     * The "Show me how" balloons for the tab and step somebody is on. Each
     * names a real thing on the page (`data-guide`); one not on screen - the
     * gross-salary banner once everybody has a salary, a row's box on an
     * empty list - is skipped by x-guide. The whole page is
     * `payroll.structure`, so there is no step here its viewer cannot do.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        $tabs = ['target' => '[data-guide="setup-tabs"]', 'title' => __('Three tabs'), 'body' => __('Staff salaries is where you type each person’s pay. Advanced is only for breaking a salary into parts like Basic and HRA. Payroll settings has how days are counted and the PF and ESI rates. Press a tab to open it.')];

        if ($this->tab === self::TAB_SETTINGS) {
            return [
                $tabs,
                ['target' => '[data-guide="settings-from"]', 'title' => __('Applies from'), 'body' => __('Choose the date these settings start from. Months before it keep the old settings.')],
                ['target' => '[data-guide="settings-days"]', 'title' => __('Days in a month'), 'body' => __('Choose how the days of a month are counted. One day’s salary is the month’s salary divided by these days.')],
                ['target' => '[data-guide="settings-cut"]', 'title' => __('Cutting salary'), 'body' => __('Tick it to cut salary for absent, half-day and leave-without-pay days. Only days the principal approves are cut. In Lates for half a day, type how many lates make half a day.')],
                ['target' => '[data-guide="settings-rates"]', 'title' => __('PF and ESI'), 'body' => __('Type the staff share and the school share of PF and ESI in percent, and their limits. Ask your accountant or CA to check them before the first salary sheet.')],
                ['target' => '[data-guide="save-settings"]', 'title' => __('Save'), 'body' => __('Press Save settings. They are used from the date you chose, and listed under Saved settings.')],
            ];
        }

        if ($this->tab === self::TAB_STAFF) {
            return [
                $tabs,
                ['target' => '[data-guide="start-from-gross"]', 'title' => __('Start from the staff records'), 'body' => __('Press Start from staff gross salary to give each person the salary already on their staff record. You can change it after.')],
                ['target' => '[data-guide="salary-filters"]', 'title' => __('Find a person'), 'body' => __('Type a name, employee code or mobile in Search. Choose No salary yet in Show to see who still needs a salary.')],
                ['target' => '[data-guide="monthly-salary"]', 'title' => __('Type the salary'), 'body' => __('Type the person’s salary for one month in the box, then press Enter or Save on that row. A message tells you the date it starts from. Old months keep the old salary.')],
                ['target' => '[data-guide="edit-salary"]', 'title' => __('More choices'), 'body' => __('Press Edit to pick the start date yourself, pay by the hour, or break the salary into parts. A row marked Break-up is changed only with Edit.')],
                ['target' => '[data-guide="open-raise"]', 'title' => __('Raise everyone at once'), 'body' => __('Press Raise salaries to raise a part like Basic for everyone, or only one template, by a percent or by rupees. Press Show who changes, then Apply.')],
            ];
        }

        return match ($this->step) {
            2 => [
                ['target' => '[data-guide="setup-steps"]', 'title' => __('Step 2 · Templates'), 'body' => __('A template is a ready-made salary, like TGT Teacher or Peon. A person put on a template gets its parts, and keeps their own Basic.')],
                ['target' => '[data-guide="templates"]', 'title' => __('Your templates'), 'body' => __('Each row shows a template’s parts and how many staff are on it.')],
                ['target' => '[data-guide="new-template"]', 'title' => __('Add a template'), 'body' => __('Press Add a template. Type its name, tick the parts it has, type their usual figures, then press Add template.')],
                ['target' => '[data-guide="edit-template"]', 'title' => __('Change a template'), 'body' => __('Press Edit to change it. Press Show who changes to see which staff get a new salary and by how much, choose the date, then press Apply.')],
                ['target' => '[data-guide="setup-tabs"]', 'title' => __('Put a person on a template'), 'body' => __('Open Staff salaries and press Edit on a person. Choose the template there, then press Save salary.')],
            ],
            default => [
                $tabs,
                ['target' => '[data-guide="setup-steps"]', 'title' => __('Step 1 · Components'), 'body' => __('Advanced has two steps: Components and Templates. You need them only if you break salaries into parts. Press a step to open it.')],
                ['target' => '[data-guide="components"]', 'title' => __('What a salary is made of'), 'body' => __('Each row is one part of the salary: an earning like Basic or HRA, or a deduction like PF. The payslip shows them in this order.')],
                ['target' => '[data-guide="seed-defaults"]', 'title' => __('Start with the usual ones'), 'body' => __('Press Add the usual components to get Basic, DA, HRA, PF, ESI, PT and TDS. You can change them after.')],
                ['target' => '[data-guide="edit-component"]', 'title' => __('Change a component'), 'body' => __('Press Edit to rename it, change how it is worked out, or switch it off. Press ↑ or ↓ to move it up or down on the payslip.')],
                ['target' => '[data-guide="new-component"]', 'title' => __('Add your own'), 'body' => __('Press Add a component for anything else, like a bus fee cut or a hostel warden allowance.')],
                ['target' => '[data-guide="next-step"]', 'title' => __('Next: templates'), 'body' => __('Press Continue to make ready-made salary templates.')],
            ],
        };
    }

    // ============================================================== helpers

    /** @return array<string, string> how an amount is worked out, as the school reads it */
    public static function calcLabels(): array
    {
        return [
            SalaryComponent::CALC_FIXED => __('Fixed rupees'),
            SalaryComponent::CALC_PERCENT_OF => __('Percent of other components'),
            SalaryComponent::CALC_PERCENT_OF_GROSS => __('Percent of gross'),
            SalaryComponent::CALC_SLAB => __('Slab (by gross)'),
            SalaryComponent::CALC_MANUAL => __('Typed each month'),
        ];
    }

    /** @return array<string, string> */
    public static function dayBases(): array
    {
        return [
            PayrollSetting::DAY_BASIS_CALENDAR => __('Calendar days (October = 31)'),
            PayrollSetting::DAY_BASIS_FIXED_30 => __('Always 30 days'),
            PayrollSetting::DAY_BASIS_WORKING => __('Working days only (no Sundays or staff holidays)'),
        ];
    }

    /** "18000.000" -> "18000", "12.500" -> "12.5". */
    public static function figure(mixed $value): string
    {
        $value = Rupees::of($value);

        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    /** ₹ with lakh grouping, whole rupees. */
    public static function rupees(mixed $amount): string
    {
        return '₹'.self::group($amount);
    }

    /** An hourly rate: ₹ with lakh grouping, paise only when there are some (₹250, ₹187.50). */
    public static function rate(mixed $amount): string
    {
        $money = Rupees::money($amount);
        [$whole, $paise] = explode('.', ltrim($money, '-')) + [1 => '00'];

        return '₹'.self::group($whole).($paise === '00' ? '' : '.'.$paise);
    }

    /** 1234567.00 -> 12,34,567 (Indian grouping, whole rupees). */
    public static function group(mixed $amount): string
    {
        $value = Rupees::round($amount);
        $negative = str_starts_with($value, '-');
        $digits = explode('.', ltrim($value, '-'))[0];

        if (strlen($digits) > 3) {
            $last = substr($digits, -3);
            $rest = substr($digits, 0, -3);
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) ?? $rest;
            $digits = $rest.','.$last;
        }

        return ($negative ? '-' : '').$digits;
    }

    /** "+₹960" / "-₹200" / "₹0". */
    public static function signed(mixed $amount): string
    {
        $cmp = Rupees::cmp($amount, '0');

        return ($cmp > 0 ? '+' : ($cmp < 0 ? '−' : '')).'₹'.self::group(ltrim(Rupees::money($amount), '-'));
    }

    /**
     * The components a template or a salary line can name: active, and not
     * the statutory ones (PF, ESI, PT come from the staff member's flags).
     *
     * @return Collection<int, SalaryComponent>
     */
    private function lineComponents(): Collection
    {
        return SalaryComponent::query()
            ->with('bases')
            ->where('is_active', true)
            ->ordered()
            ->get()
            ->reject(fn (SalaryComponent $c) => $c->isStatutory())
            ->values();
    }

    /** @return array<int, ?string> */
    private function templateLines(): array
    {
        return collect($this->templateForm['lines'] ?? [])
            ->filter(fn ($l) => (bool) ($l['on'] ?? false))
            ->map(fn ($l) => ($l['value'] ?? '') === '' ? null : (string) $l['value'])
            ->all();
    }

    /** @return array<string, mixed> what the drawer says, for the service */
    private function salaryData(): array
    {
        return [
            'template_id' => $this->salary['template_id'] ?? '',
            'gross' => $this->salary['gross'] ?? '',
            'pay_basis' => $this->salary['pay_basis'] ?? StaffSalaryStructure::PAY_MONTHLY,
            'hourly_rate' => $this->salary['hourly_rate'] ?? '',
            'lines' => collect($this->salary['lines'] ?? [])
                ->filter(fn ($l) => (bool) ($l['on'] ?? false))
                ->map(fn ($l) => ($l['value'] ?? '') === '' ? null : (string) $l['value'])
                ->all(),
            'attendance_deduction' => (bool) ($this->salary['attendance_deduction'] ?? true),
            'pf_applicable' => (bool) ($this->salary['pf_applicable'] ?? false),
            'esi_applicable' => (bool) ($this->salary['esi_applicable'] ?? false),
            'pt_applicable' => (bool) ($this->salary['pt_applicable'] ?? false),
            'note' => $this->salary['note'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function raiseSpec(): array
    {
        return [
            'component_id' => $this->raise['component_id'],
            'mode' => $this->raise['mode'],
            'value' => $this->raise['value'],
            'template_id' => $this->raise['template_id'] === '' ? null : (int) $this->raise['template_id'],
        ];
    }

    /** @param  array<int, array{on?: bool, value?: string}>  $lines */
    private function needsStatedGross(array $lines): bool
    {
        $on = collect($lines)->filter(fn ($l) => (bool) ($l['on'] ?? false))->keys()->all();

        return SalaryComponent::query()
            ->whereIn('id', $on)
            ->where('kind', SalaryComponent::KIND_EARNING)
            ->where('calc', SalaryComponent::CALC_PERCENT_OF_GROSS)
            ->exists();
    }

    /**
     * How many working staff each template's salary is on today.
     *
     * @param  Collection<int, SalaryTemplate>  $templates
     * @return array<int, int>
     */
    private function templateUse(Collection $templates): array
    {
        $staff = Staff::query()->where('status', 'ACTIVE')->pluck('id');
        $on = app(SalarySetupService::class)->structuresOn($staff, now());

        return $on->groupBy('template_id')->map->count()->filter(fn ($n, $k) => $k !== '')->all();
    }

    /**
     * The Staff salaries tab: working staff, filtered, a page at a time,
     * each with the salary in force today and its month worked out. Rows
     * with no break-up get an inline box, filled with today's figure.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function staffPage(SalarySetupService $setup): LengthAwarePaginator
    {
        $staff = Staff::query()
            ->where('status', 'ACTIVE')
            ->search($this->search)
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'employee_code', 'designation_id', 'department_id', 'gross_salary', 'joined_on']);

        $structures = $setup->structuresOn($staff->pluck('id'), now());
        $upcoming = StaffSalaryStructure::query()
            ->whereIn('staff_id', $staff->pluck('id'))
            ->whereDate('effective_from', '>', now()->toDateString())
            ->selectRaw('staff_id, MIN(effective_from) AS next_from')
            ->groupBy('staff_id')
            ->pluck('next_from', 'staff_id');

        $filtered = $staff->filter(fn (Staff $s) => $this->show !== 'missing'
            || ($structures->get($s->id) === null && ! $upcoming->has($s->id)))->values();

        $page = max(1, $this->getPage());
        $rows = $filtered->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)->map(function (Staff $s) use ($structures, $upcoming, $setup) {
            $structure = $structures->get($s->id);
            $nextFrom = $upcoming->has($s->id) ? Carbon::parse($upcoming->get($s->id)) : null;
            $figures = null;
            $error = null;

            if ($structure !== null) {
                try {
                    $figures = $setup->figures($structure, now());
                } catch (DomainRefusal $refusal) {
                    $error = $refusal->getMessage();
                }
            }

            $hourly = $structure !== null && $structure->isHourly();
            $breakup = $structure !== null && $setup->hasBreakup($structure);

            return [
                'staff' => $s,
                'structure' => $structure,
                'figures' => $figures,
                'error' => $error,
                'hourly' => $hourly,
                'breakup' => $breakup,
                // One figure a month, typed on the row: no salary yet, or no break-up.
                // A salary that only starts later is changed in the drawer.
                'inline' => ! $breakup && ! ($structure === null && $nextFrom !== null),
                'next_from' => $nextFrom,
                'starts' => $structure === null && $nextFrom === null ? $setup->defaultSalaryFrom($s) : null,
            ];
        })->values();

        $this->keepMonthlyBoxes($rows);

        return new LengthAwarePaginator($rows, $filtered->count(), self::PER_PAGE, $page, ['path' => request()->url(), 'pageName' => 'page']);
    }

    /**
     * Keep only the boxes of the rows in view: what was typed stays, a new
     * row starts from the salary in force today.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    private function keepMonthlyBoxes(Collection $rows): void
    {
        $boxes = [];

        foreach ($rows as $row) {
            if (! $row['inline']) {
                continue;
            }

            /** @var Staff $person */
            $person = $row['staff'];
            $boxes[$person->id] = array_key_exists($person->id, $this->monthly)
                ? (string) $this->monthly[$person->id]
                : ($row['structure'] !== null ? self::figure($row['structure']->gross) : '');
        }

        $this->monthly = $boxes;
    }

    private function loadBands(SalaryComponent $component): void
    {
        $setup = app(SalarySetupService::class);
        $this->slabFrom = $setup->suggestedFrom()->toDateString();

        $this->bands = $setup->slabsOn($component, '2999-12-31')
            ->map(fn ($s) => [
                'from' => self::figure($s->from_amount),
                'to' => $s->to_amount === null ? '' : self::figure($s->to_amount),
                'amount' => self::figure($s->amount),
            ])
            ->values()
            ->all();

        if ($this->bands === []) {
            $this->bands = [['from' => '0', 'to' => '', 'amount' => '0']];
        }
    }

    private function loadSettings(?string $on = null): void
    {
        $date = $on !== null && $on !== '' ? Carbon::parse($on) : app(SalarySetupService::class)->suggestedFrom();
        $current = app(PayrollSettingsService::class)->on($date);

        $this->settingsFrom = $date->toDateString();
        $this->settings = [
            'day_basis' => $current->day_basis,
            'attendance_deduction' => (bool) $current->attendance_deduction,
            'lates_per_half_day' => $current->lates_per_half_day === null ? '' : (string) $current->lates_per_half_day,
            'pf_employee_rate' => self::figure($current->pf_employee_rate),
            'pf_employer_rate' => self::figure($current->pf_employer_rate),
            'pf_wage_ceiling' => $current->pf_wage_ceiling === null ? '' : self::figure($current->pf_wage_ceiling),
            'esi_employee_rate' => self::figure($current->esi_employee_rate),
            'esi_employer_rate' => self::figure($current->esi_employer_rate),
            'esi_gross_limit' => self::figure($current->esi_gross_limit),
        ];
    }

    /** A refusal on one field marks that field; anything else is a toast. */
    private function refused(DomainRefusal $refusal, string $form): void
    {
        if ($refusal->field === null) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $key = match (true) {
            $refusal->field === 'from' && $form === 'salary' => 'salary.from',
            $refusal->field === 'from' && $form === 'raise' => 'raise.from',
            str_starts_with($refusal->field, 'lines.') && $form === 'salary' => 'salary.lines.'.substr($refusal->field, 6).'.value',
            str_starts_with($refusal->field, 'lines.') && $form === 'templateForm' => 'templateForm.lines.'.substr($refusal->field, 6).'.value',
            default => "{$form}.{$refusal->field}",
        };

        $this->addError($key, $refusal->getMessage());
        $this->toastError($refusal->getMessage());
    }
}
