<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\AcademicSession;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Services\FeePlanDatesService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * "+ Instalment" on the class fee chart, or the "+" on a head's name (owner,
 * 2026-10-13: "installment add karne ka option is layout main hi shortcut").
 *
 * Pick a fee head; its plan's instalments in this session are rows - name,
 * due date, grace days. "Add instalment" adds a row a period after the last,
 * × takes one out, Save writes them all at once (FeePlanDatesService::
 * saveInstalments) and the chart grows or loses a column.
 *
 * A plan belongs to every head on it, so the drawer names the other heads a
 * change will move too. Once anybody is billed on the plan, a name or a date
 * still changes freely; an instalment added or taken out works every bill on
 * the plan out again over the new count (owner, 2026-10-15), so Save first
 * asks in the app's own confirm - how many students, which heads, the yearly
 * total unchanged. Money collected on the plan locks it altogether. Both are
 * said before anybody tries, and refused by the service if tried anyway.
 *
 * Adding an instalment is Add, taking one out is Delete, moving a date is
 * Edit (Settings → Permissions).
 */
class InstalmentDrawer extends Component
{
    use InteractsWithToasts;

    #[Locked]
    public bool $open = false;

    /** The head whose plan is on screen - picked in the drawer. */
    public ?int $headId = null;

    /** @var list<array{name: string, due_date: string, grace_days: int|string}> */
    public array $rows = [];

    /** How many instalments the plan had when read: what Add and Delete are measured against. */
    #[Locked]
    public int $savedCount = 0;

    /**
     * The confirm on screen before a billed plan's bills are worked out
     * again: how many students, which heads, the count before and after.
     *
     * @var array{students: int, heads: list<string>, from: int, to: int}|null
     */
    #[Locked]
    public ?array $confirming = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('fees.setup'), 403);
    }

    #[On('open-instalments')]
    public function openFor(?int $head = null): void
    {
        $this->resetErrorBag();
        $this->headId = $head ?? $this->firstHeadId();
        $this->load();
        $this->open = true;
    }

    public function close(): void
    {
        $this->open = false;
        $this->rows = [];
        $this->confirming = null;
        $this->resetErrorBag();
    }

    public function updatedHeadId(): void
    {
        $this->resetErrorBag();
        $this->confirming = null;
        $this->load();
    }

    /** One more instalment, a period after the last - refused once money is collected on the plan. */
    public function addRow(): void
    {
        $plan = $this->plan();

        if ($plan === null || $this->refusedWhenCollected($plan)) {
            return;
        }

        if (count($this->rows) >= 24) {
            $this->toastError(__('A plan has at most 24 instalments.'));

            return;
        }

        $step = max(1, (int) ($plan->monthStep() ?? 1));
        $last = end($this->rows);
        $due = $last
            ? Carbon::parse($last['due_date'])->addMonthsNoOverflow($step)
            : $this->firstDue();

        $this->rows[] = [
            'name' => $this->nameFor($plan, $due, count($this->rows) + 1),
            'due_date' => $due->toDateString(),
            'grace_days' => $last['grace_days'] ?? FeePlanDatesService::GRACE_DAYS,
        ];
    }

    /** Take one instalment out - the month a school charges nothing. Refused once money is collected on the plan. */
    public function removeRow(int $index): void
    {
        $plan = $this->plan();

        if ($plan === null || ! isset($this->rows[$index]) || $this->refusedWhenCollected($plan)) {
            return;
        }

        if (count($this->rows) <= 1) {
            $this->toastError(__('A plan needs at least one instalment.'));

            return;
        }

        unset($this->rows[$index]);
        $this->rows = array_values($this->rows);
    }

    /**
     * Save dates. On a plan students are billed on, an instalment added or
     * taken out first asks (confirmSave): their bills are worked out again.
     * Anything the service would refuse - a bad row, a student it cannot
     * re-bill - is said now, before the confirm.
     */
    public function save(): void
    {
        $plan = $this->plan();
        $session = $this->session();

        if ($plan === null || $session === null || $this->denies($this->abilityForSave())) {
            return;
        }

        $this->resetErrorBag();
        $this->confirming = null;

        $count = count($this->rows);
        $fees = app(FeeStructureService::class);
        $dates = app(FeePlanDatesService::class);

        if ($count !== $this->savedCount && $fees->planIsBilled($plan) && ! $fees->planHasPayments($plan)) {
            $billed = $dates->billedOn($plan, $session);

            if ($billed['students'] > 0) {
                try {
                    $dates->checkRows($this->rows);
                    $dates->refuseNewCount($plan, $session, $count);
                } catch (DomainRefusal $refusal) {
                    $this->showRefusal($refusal);

                    return;
                }

                $this->confirming = [...$billed, 'from' => $this->savedCount, 'to' => $count];

                return;
            }
        }

        $this->persist($plan, $session);
    }

    /** "Save and bill again" on the confirm. */
    public function confirmSave(): void
    {
        $asked = $this->confirming;
        $this->confirming = null;

        $plan = $this->plan();
        $session = $this->session();

        if ($asked === null || $plan === null || $session === null || $this->denies($this->abilityForSave())) {
            return;
        }

        // The rows changed behind the confirm: ask again with the right figures.
        if ($asked['to'] !== count($this->rows)) {
            $this->save();

            return;
        }

        $this->persist($plan, $session, $asked['students']);
    }

    public function cancelConfirm(): void
    {
        $this->confirming = null;
    }

    /** @param  int  $rebilled  students whose bills the confirm said would be worked out again */
    private function persist(FeePlan $plan, AcademicSession $session, int $rebilled = 0): void
    {
        $count = count($this->rows);

        try {
            app(FeePlanDatesService::class)->saveInstalments($plan, $session, $this->rows);
        } catch (DomainRefusal $refusal) {
            $this->showRefusal($refusal);

            return;
        }

        $this->close();
        $this->dispatch('fee-setup-changed');
        $saved = trans_choice(
            '{1}“:plan” saved, with one instalment. The chart shows it now.|[2,*]“:plan” saved, with :count instalments. The chart shows them now.',
            $count,
            ['plan' => $plan->name, 'count' => $count],
        );

        $this->toast($rebilled > 0
            ? $saved.' '.trans_choice('{1}One student\'s bill was worked out again.|[2,*]:count students\' bills were worked out again.', $rebilled, ['count' => $rebilled])
            : $saved);
    }

    /** What Save needs: Add for a row added, Delete for one taken out, Edit for the rest. */
    private function abilityForSave(): string
    {
        $count = count($this->rows);

        return match (true) {
            $count > $this->savedCount => 'fees.setup:add',
            $count < $this->savedCount => 'fees.setup:delete',
            default => 'fees.setup:edit',
        };
    }

    private function showRefusal(DomainRefusal $refusal): void
    {
        str_starts_with((string) $refusal->field, 'rows.')
            ? $this->addError((string) $refusal->field, $refusal->getMessage())
            : $this->toastError($refusal->getMessage());
    }

    public function render()
    {
        $plan = $this->open ? $this->plan() : null;
        $fees = app(FeeStructureService::class);
        $session = $this->session();
        $billed = $plan !== null && $fees->planIsBilled($plan);
        $readOnly = $session === null || $session->isClosed();
        $canEdit = Gate::allows('fees.setup:edit');
        $canAdd = Gate::allows('fees.setup:add');
        $canDelete = Gate::allows('fees.setup:delete');

        return view('livewire.fees.instalment-drawer', [
            'heads' => $this->open ? $this->headOptions() : [],
            'head' => $this->open && $this->headId ? FeeHead::query()->find($this->headId) : null,
            'plan' => $plan,
            'billed' => $billed,
            'lockedBy' => $plan === null ? collect() : $fees->receiptsOnPlan($plan),
            'shared' => $plan === null ? [] : app(FeePlanDatesService::class)->sharedWith($plan, $this->headId),
            'readOnly' => $readOnly,
            'canEdit' => $canEdit,
            'canAdd' => $canAdd,
            'canDelete' => $canDelete,
            'guide' => $this->open ? $this->guideSteps(! $readOnly && ($canEdit || $canAdd || $canDelete), ! $readOnly && $canAdd, $billed) : [],
        ]);
    }

    /**
     * The drawer's walk-through, started by its own "Show me how". Adding a
     * row and saving are steps only for whoever can do them; a plan locked
     * by a receipt hides them, and the guide then skips them. On a plan
     * students are billed on, it says that adding or taking one out works
     * their bills out again, and that Save asks first.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(bool $canChange, bool $canGrow, bool $billed = false): array
    {
        $steps = [
            [
                'target' => '[data-guide="instalment-head"]',
                'title' => __('Pick a fee head'),
                'body' => __('Pick the fee whose instalments you want to see or change.'),
            ],
            [
                'target' => '[data-guide="instalment-rows"]',
                'title' => __('Each instalment'),
                'body' => $canChange
                    ? __('Each row is one instalment: its name, its due date and the grace days before the late fee starts. Change what you need.')
                    : __('Each row is one instalment: its name, its due date and the grace days before the late fee starts.'),
            ],
        ];

        if ($canGrow) {
            $steps[] = [
                'target' => '[data-guide="instalment-add"]',
                'title' => __('Add an instalment'),
                'body' => $billed
                    ? __('Press this to add one more instalment. Press × on a row to take one out. Students already billed get their bills worked out again; the yearly total stays the same.')
                    : __('Press this to add one more instalment. Press × on a row to take one out.'),
            ];
        }

        if ($canChange) {
            $steps[] = [
                'target' => '[data-guide="instalment-save"]',
                'title' => __('Save the dates'),
                'body' => $billed
                    ? __('Press Save dates. Every fee head on the same plan gets the new dates. If you added or took out an instalment, you are asked first, because bills will change.')
                    : __('Press Save dates. Every fee head on the same plan gets the new dates.'),
            ];
        }

        $steps[] = [
            'target' => '[data-guide="instalment-cancel"]',
            'title' => __('Close the drawer'),
            'body' => __('This closes the drawer. Anything not saved is lost.'),
        ];

        return $steps;
    }

    // -------------------------------------------------------------- internal

    private function load(): void
    {
        $plan = $this->plan();
        $session = $this->session();

        $this->rows = $plan === null || $session === null ? [] : array_map(
            fn (array $r) => ['name' => $r['name'], 'due_date' => $r['due_date'], 'grace_days' => $r['grace_days']],
            app(FeePlanDatesService::class)->rows($plan, $session),
        );
        $this->savedCount = count($this->rows);
    }

    private function plan(): ?FeePlan
    {
        $head = $this->headId === null ? null : FeeHead::query()->where('is_active', true)->find($this->headId);

        return $head?->fee_plan_id === null ? null : FeePlan::query()->where('is_active', true)->find($head->fee_plan_id);
    }

    private function refusedWhenCollected(FeePlan $plan): bool
    {
        if (! app(FeeStructureService::class)->planHasPayments($plan)) {
            return false;
        }

        $this->toastError(__('Fees have been collected on this plan, so it is locked. To change it, cancel those receipts first.'));

        return true;
    }

    /**
     * Every head with a plan, chart heads first in the chart's order.
     *
     * @return array<int, string>
     */
    private function headOptions(): array
    {
        return FeeHead::query()
            ->chargeable()
            ->where('is_active', true)
            ->whereNotNull('fee_plan_id')
            ->with('plan')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (FeeHead $h) => [(int) $h->id => $h->name.($h->plan ? ' · '.$h->plan->name : '')])
            ->all();
    }

    /** The first head charged in several instalments - what "+ Instalment" is usually for. */
    private function firstHeadId(): ?int
    {
        $heads = FeeHead::query()
            ->chargeable()
            ->where('is_active', true)
            ->whereNotNull('fee_plan_id')
            ->with('plan')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $head = $heads->first(fn (FeeHead $h) => ! $h->charge_once && (int) ($h->plan?->instalment_count ?? 0) > 1) ?? $heads->first();

        return $head === null ? null : (int) $head->id;
    }

    /** The 10th of the session's first month, for a plan with no date yet. */
    private function firstDue(): Carbon
    {
        $opens = Carbon::parse($this->session()?->starts_on ?? now())->startOfDay();

        return $opens->day <= 10 ? $opens->copy()->day(10) : $opens->copy();
    }

    private function nameFor(FeePlan $plan, Carbon $due, int $seq): string
    {
        // The same names a ready-made plan gets, so a row added matches its siblings.
        return FeePlanDatesService::periodName($plan->cycle, $due) ?? __('Instalment :n', ['n' => $seq]);
    }

    private function session(): ?AcademicSession
    {
        return app(SchoolContext::class)->session();
    }
}
