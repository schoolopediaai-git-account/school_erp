<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\FeeBillingRule;
use App\Services\FeeCollectionOrderService;
use App\Services\FeeCounterConcessionService;
use App\Services\FeeDefaulterRuleService;
use App\Services\MidYearBillingService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Fee setup → Settings: how a mid-year admission is billed, the same for
 * every class (owner, 2026-10-06), and a pointer to the RTE settings. It used
 * to sit in step 2 of the old wizard and moved here unchanged when the class
 * fee chart became the first screen (2026-10-13). The late fee was here too
 * until it got its own tab (owner, 2026-10-14), and is back since 2026-11-24
 * (owner: "late fee tab ke details ko setting button main move kardo") - the
 * same LateFeeRule component, mounted in the drawer.
 *
 * "Apply to existing mid-year admissions" shows each student's change in the
 * same drawer, and writes nothing until it is confirmed.
 *
 * "Collect fees in order" (owner, 2026-10-24) is here too: previous year
 * first, then instalment by instalment (FeeCollectionOrderService).
 *
 * "Concession limit at the counter" (owner, 2026-11-26): how much concession
 * one student may be given at the counter this session before the
 * principal's permission is needed. Everyone who opens Settings sees it;
 * only the admin and the principal (fees.concession.approve) change it.
 */
class FeeSettingsDrawer extends Component
{
    use InteractsWithToasts;

    #[Locked]
    public bool $open = false;

    /** Where a mid-year admission's bill starts - JOINING or SESSION_START (FeeBillingRule). */
    public string $midYearFrom = '';

    /** Fees are taken in order: previous year first, then instalment by instalment. */
    public bool $collectInOrder = true;

    /** Rupees one student may be given at the counter this session without the principal. */
    public string $concessionLimit = '';

    /** When a fee counts as defaulted: DAYS or MONTH_DAY (FeeDefaulterRuleService). */
    public string $defaulterRule = FeeDefaulterRuleService::DAYS;

    /** Days after the due date, for DAYS. Typed, so a string. */
    public string $defaulterDays = '0';

    /** Day of the due month, for MONTH_DAY. */
    public string $defaulterMonthDay = '20';

    /** The "Apply to existing mid-year admissions" preview is showing. */
    #[Locked]
    public bool $midYearPreviewOpen = false;

    public function mount(): void
    {
        abort_unless(Gate::allows('fees.setup'), 403);
    }

    #[On('open-fee-settings')]
    public function openSettings(): void
    {
        $this->resetErrorBag();
        $this->midYearFrom = (string) FeeBillingRule::current()->mid_year_from;
        $this->collectInOrder = app(FeeCollectionOrderService::class)->enabled();
        $this->concessionLimit = self::plain(FeeRules::counterConcessionLimit());
        $this->fillDefaulterRule();
        $this->midYearPreviewOpen = false;
        $this->open = true;
    }

    public function close(): void
    {
        $this->open = false;
        $this->midYearPreviewOpen = false;
    }

    // ------------------------------------------------- mid-year admissions

    /**
     * Save where a mid-year admission's bill starts. New bills follow it;
     * bills already raised change only through "Apply to existing mid-year
     * admissions".
     */
    #[Can('fees.setup:edit')]
    public function saveBillingRule(): void
    {
        $this->resetErrorBag('midYearFrom');

        try {
            app(MidYearBillingService::class)->save($this->midYearFrom);
        } catch (DomainRefusal $refusal) {
            $this->addError('midYearFrom', $refusal->getMessage());

            return;
        }

        $this->toast(__('Saved. New bills follow it. To change bills already raised, press Apply to existing mid-year admissions.'));
    }

    /** Save "Collect fees in order". It holds from the next payment taken. */
    #[Can('fees.setup:edit')]
    public function saveCollectOrder(): void
    {
        app(FeeCollectionOrderService::class)->save($this->collectInOrder);

        $this->toast($this->collectInOrder
            ? __('Saved. Fees are now taken in order: previous year first, then instalment by instalment.')
            : __('Saved. Fees can now be taken in any order.'));
    }

    private function fillDefaulterRule(): void
    {
        $rule = app(FeeDefaulterRuleService::class)->current();
        $this->defaulterRule = $rule['rule'];
        $this->defaulterDays = (string) $rule['days'];
        $this->defaulterMonthDay = (string) $rule['month_day'];
    }

    /**
     * Save when a student shows on the defaulter lists (owner, 2026-12-04).
     * Every defaulter list follows it at once.
     */
    #[Can('fees.setup:edit')]
    public function saveDefaulterRule(): void
    {
        $this->resetErrorBag(['defaulterRule', 'defaulterDays', 'defaulterMonthDay']);
        $this->validate([
            'defaulterRule' => ['required', 'in:'.implode(',', FeeDefaulterRuleService::RULES)],
            'defaulterDays' => ['exclude_unless:defaulterRule,'.FeeDefaulterRuleService::DAYS, 'required', 'integer', 'min:0', 'max:'.FeeDefaulterRuleService::MAX_DAYS],
            'defaulterMonthDay' => ['exclude_unless:defaulterRule,'.FeeDefaulterRuleService::MONTH_DAY, 'required', 'integer', 'min:1', 'max:'.FeeDefaulterRuleService::MAX_MONTH_DAY],
        ], [], [
            'defaulterDays' => __('days'),
            'defaulterMonthDay' => __('day of the month'),
        ]);

        $rules = app(FeeDefaulterRuleService::class);
        $saved = $rules->current();

        try {
            $rules->save(
                $this->defaulterRule,
                $this->defaulterRule === FeeDefaulterRuleService::DAYS ? (int) $this->defaulterDays : $saved['days'],
                $this->defaulterRule === FeeDefaulterRuleService::MONTH_DAY ? (int) $this->defaulterMonthDay : $saved['month_day'],
            );
        } catch (DomainRefusal $refusal) {
            $this->addError($refusal->field ?? 'defaulterRule', $refusal->getMessage());

            return;
        }

        $this->fillDefaulterRule();
        $this->toast(__('Saved. A student now shows as a defaulter: :when.', ['when' => mb_strtolower($rules->describe())]));
    }

    /** Save the counter concession limit. Admin and principal only. */
    public function saveConcessionLimit(): void
    {
        abort_unless(Gate::allows('fees.concession.approve'), 403);

        $this->resetErrorBag('concessionLimit');
        $this->validate(
            ['concessionLimit' => ['required', 'numeric', 'min:0', 'max:9999999']],
            [],
            ['concessionLimit' => __('concession limit')],
        );

        try {
            app(FeeCounterConcessionService::class)->saveLimit((float) $this->concessionLimit);
        } catch (DomainRefusal $refusal) {
            $this->addError('concessionLimit', $refusal->getMessage());

            return;
        }

        $saved = FeeRules::counterConcessionLimit();
        $this->concessionLimit = self::plain($saved);

        $this->toast(__('Saved. At the counter, one student can now be given up to :limit concession this session. Above that needs the principal.', [
            'limit' => Money::rupees($saved),
        ]));
    }

    /** What the choice on screen (saved or not) means, on one example. */
    private function defaulterExample(): string
    {
        if ($this->defaulterRule === FeeDefaulterRuleService::MONTH_DAY) {
            $day = (int) $this->defaulterMonthDay;
            if ($day < 1 || $day > FeeDefaulterRuleService::MAX_MONTH_DAY) {
                return '';
            }

            return __('Fees due on 10 May show on the defaulter list from :from. Fees due on 25 May show from :late.', [
                'from' => max(11, $day + 1).' May',
                'late' => max(26, $day + 1).' May',
            ]);
        }

        $days = $this->defaulterDays;
        if (! ctype_digit($days) || (int) $days > FeeDefaulterRuleService::MAX_DAYS) {
            return '';
        }

        return __('Fees due on 10 May show on the defaulter list from :from.', [
            'from' => CarbonImmutable::create(2026, 5, 10)->addDays((int) $days + 1)->format('j M'),
        ]);
    }

    /** "5000", "2500.5" - the figure as typed in the box. */
    private static function plain(float $rupees): string
    {
        return rtrim(rtrim(number_format($rupees, 2, '.', ''), '0'), '.');
    }

    /** Show what Apply would change. Writes nothing. */
    #[Can('fees.setup:edit')]
    public function previewMidYear(): void
    {
        $session = app(SchoolContext::class)->session();

        if ($session === null || $session->isClosed()) {
            $this->toastError(__('This session is closed, so bills already raised in it cannot change.'));

            return;
        }

        if ($this->midYearFrom !== (string) FeeBillingRule::current()->mid_year_from) {
            $this->toastError(__('Save the mid-year setting first. Apply uses the saved setting.'));

            return;
        }

        $this->midYearPreviewOpen = true;
    }

    public function closeMidYearPreview(): void
    {
        $this->midYearPreviewOpen = false;
    }

    /** Re-bill every mid-year admission by the saved setting, and say what changed. */
    #[Can('fees.setup:edit')]
    public function applyMidYear(): void
    {
        try {
            $done = app(MidYearBillingService::class)->apply();
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->midYearPreviewOpen = false;

        if ($done['students'] === 0 && $done['refused'] === []) {
            $this->toastInfo(__('Nothing to change: every mid-year admission’s bill already follows the setting.'));

            return;
        }

        $this->toast(__(':students students billed again: :added added on :addedLines lines, :removed taken off :removedLines lines, :redated due dates moved.', [
            'students' => $done['students'],
            'added' => FeeSetup::rupees($done['added']),
            'addedLines' => $done['added_lines'],
            'removed' => FeeSetup::rupees($done['removed']),
            'removedLines' => $done['removed_lines'],
            'redated' => $done['redated_lines'],
        ]).($done['kept_paid'] > 0 ? ' '.__(':count paid lines kept as they are - a refund is its own step.', ['count' => $done['kept_paid']]) : ''));

        if ($done['refused'] !== []) {
            $this->toastError(__('Not billed again: :list', ['list' => implode('; ', $done['refused'])]));
        }
    }

    public function render()
    {
        $session = app(SchoolContext::class)->session();
        $sessionClosed = $session === null || $session->isClosed();
        $canEdit = Gate::allows('fees.setup:edit');
        // Worked out while it is showing, never kept in the component's
        // state: a long list would ride on every request.
        $preview = $this->open && $this->midYearPreviewOpen ? $this->midYearPreview() : null;

        return view('livewire.fees.fee-settings-drawer', [
            'sessionClosed' => $sessionClosed,
            'canEdit' => $canEdit,
            'midYearOptions' => MidYearBillingService::options(),
            'midYearSaved' => $this->open ? (string) FeeBillingRule::current()->mid_year_from : '',
            'collectInOrderSaved' => $this->open ? app(FeeCollectionOrderService::class)->enabled() : true,
            'canSetLimit' => Gate::allows('fees.concession.approve'),
            'concessionLimitSaved' => $this->open ? self::plain(FeeRules::counterConcessionLimit()) : '',
            'defaulterOptions' => [
                FeeDefaulterRuleService::DAYS => __('Some days after the due date'),
                FeeDefaulterRuleService::MONTH_DAY => __('After a day of the month'),
            ],
            'defaulterSaved' => $this->open ? app(FeeDefaulterRuleService::class)->current() : null,
            'defaulterExample' => $this->open ? $this->defaulterExample() : '',
            'midYearPreview' => $preview,
            'guideId' => $preview !== null ? 'fee-settings-apply' : 'fee-settings',
            'guide' => ! $this->open ? [] : ($preview !== null ? $this->applyGuideSteps() : $this->guideSteps($canEdit, $canEdit && ! $sessionClosed, $session !== null)),
        ]);
    }

    /**
     * The drawer's walk-through, started by its own "Show me how". Saving
     * and applying are steps only for whoever can press them.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(bool $canSave, bool $canApply, bool $hasSession): array
    {
        $steps = [
            [
                'target' => '[data-guide="mid-year"]',
                'title' => __('Mid-year admissions'),
                'body' => __('This decides how a child admitted after the session began is billed. One setting covers every class.'),
            ],
            [
                'target' => '[data-guide="settings-choice"]',
                'title' => __('Pick one way'),
                'body' => __('Pick how such a child pays. The example under the choices shows what it means.'),
            ],
        ];

        if ($canSave) {
            $steps[] = [
                'target' => '[data-guide="settings-save"]',
                'title' => __('Save the setting'),
                'body' => __('Press Save setting. New bills follow it at once. Bills already made do not change.'),
            ];
        }

        if ($canApply) {
            $steps[] = [
                'target' => '[data-guide="settings-apply"]',
                'title' => __('Old bills too'),
                'body' => __('Apply to existing mid-year admissions shows each child\'s change first. Nothing changes until you say yes.'),
            ];
        }

        $steps[] = [
            'target' => '[data-guide="collect-order"]',
            'title' => __('Collect fees in order'),
            'body' => $canSave
                ? __('When this is ticked, fees are taken previous year first, then instalment by instalment. Untick it and press Save setting to let the cashier take any fee first.')
                : __('When this is ticked, fees are taken previous year first, then instalment by instalment.'),
        ];

        $steps[] = [
            'target' => '[data-guide="defaulter-rule"]',
            'title' => __('When a student shows as a defaulter'),
            'body' => __('Pick some days after the due date, or after a day of the month such as the 20th. Every defaulter list follows it once saved.'),
        ];

        $steps[] = [
            'target' => '[data-guide="concession-limit"]',
            'title' => __('Concession limit at the counter'),
            'body' => Gate::allows('fees.concession.approve')
                ? __('How much concession the accountant can give one student this session at the counter. Above it, only the principal can give it. Type the amount and press Save limit.')
                : __('How much concession you can give one student this session at the counter. Above it, ask the principal. Only the admin or the principal can change it.'),
        ];

        // The late fee - LateFeeRule's markup, its data-guide marks.
        array_push($steps, ...$this->lateFeeGuideSteps($canSave, $hasSession));

        $steps[] = [
            'target' => '[data-guide="settings-rte"]',
            'title' => __('RTE settings'),
            'body' => __('RTE settings are on the School details page.'),
        ];

        return $steps;
    }

    /**
     * The late fee part of the walk-through. Save is a step only for
     * whoever can press it.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function lateFeeGuideSteps(bool $canSave, bool $hasSession): array
    {
        $steps = [
            [
                'target' => '[data-guide="late-intro"]',
                'title' => __('What a late fee is'),
                'body' => __('A late fee is added when an instalment is not paid by its due date. One rule covers every class.'),
            ],
            [
                'target' => '[data-guide="late-how"]',
                'title' => __('How it is worked out'),
                'body' => __('Pick No late fee, Fixed once, Per day, % per month (of the unpaid fee) or Grows each month. The boxes next to it change with your choice.'),
            ],
            [
                'target' => '[data-guide="late-example"]',
                'title' => __('Check the example'),
                'body' => __('This line shows what your rule adds to a sample instalment paid late. Check it before you save.'),
            ],
        ];

        if ($canSave) {
            $steps[] = [
                'target' => '[data-guide="late-save"]',
                'title' => __('Save the rule'),
                'body' => __('Press Save late fee. The new rule is used from now on. A late fee already on a receipt does not change.'),
            ];
        }

        if ($hasSession) {
            $steps[] = [
                'target' => '[data-guide="late-dates"]',
                'title' => __('When the late fee starts'),
                'body' => __('Every due date this session, with the first day a late fee is added. Due dates are changed on the class fee chart.'),
            ];
        }

        return $steps;
    }

    /**
     * The walk-through for "Apply to existing mid-year admissions". The
     * preview opens only for whoever can edit, so Apply is always a step;
     * when nothing would change it is not on screen and is skipped.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function applyGuideSteps(): array
    {
        return [
            [
                'target' => '[data-guide="apply-summary"]',
                'title' => __('What this does'),
                'body' => __('These mid-year admissions get their bills changed to follow the saved setting. Nothing has changed yet.'),
            ],
            [
                'target' => '[data-guide="apply-totals"]',
                'title' => __('The totals'),
                'body' => __('How much is added, how much is taken off, and how many due dates move. Paid lines are kept as they are.'),
            ],
            [
                'target' => '[data-guide="apply-table"]',
                'title' => __('Each child'),
                'body' => __('One row for each child with the change to their bill. A row that cannot be changed says why, and is skipped.'),
            ],
            [
                'target' => '[data-guide="apply-confirm"]',
                'title' => __('Apply'),
                'body' => __('Press Apply and say yes. The bills change only after that.'),
            ],
            [
                'target' => '[data-guide="apply-back"]',
                'title' => __('Back to settings'),
                'body' => __('Go back without changing anything.'),
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    private function midYearPreview(): ?array
    {
        try {
            return app(MidYearBillingService::class)->preview();
        } catch (DomainRefusal $refusal) {
            $this->midYearPreviewOpen = false;
            $this->toastError($refusal->getMessage());

            return null;
        }
    }
}
