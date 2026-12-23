{{--
 | Fee setup → Settings: how a mid-year admission is billed, the order fees
 | are taken in, the late fee (LateFeeRule, moved here from its own tab on
 | 2026-11-24) and where the RTE settings are.
 | "Apply to existing mid-year admissions" shows its preview in this same
 | drawer, and Back returns to the settings.
--}}
@php
    use App\Support\Fees\FeeRules;
    use App\Support\Fees\Money;
@endphp
<div class="contents">
    @if ($open)
        <x-drawer wire:key="fee-settings-drawer" close="close" :label="__('Fee settings')">
            <x-slot:header>
                @if ($midYearPreview !== null)
                    <p class="t-overline text-ink-muted">{{ __('Apply to existing mid-year admissions') }}</p>
                    <h2 class="pt-1 text-xl leading-7 font-medium break-words text-ink" data-guide="apply-summary" dusk="mid-year-setting">{{ __('Billed :how', ['how' => mb_strtolower($midYearOptions[$midYearPreview['setting']] ?? '')]) }}</h2>
                    <p class="t-num pt-2 text-sm text-ink-soft">
                        {{ trans_choice('{0}No mid-year admissions have fees this session.|{1}1 mid-year admission has fees this session.|[2,*]:count mid-year admissions have fees this session.', $midYearPreview['covered'], ['count' => $midYearPreview['covered']]) }}
                        {{ __('Nothing has changed yet.') }}
                    </p>
                @else
                    <p class="t-overline text-ink-muted">{{ __('Fee setup') }}</p>
                    <h2 class="pt-1 text-xl leading-7 font-medium break-words text-ink" dusk="settings-title">{{ __('Settings') }}</h2>
                    <p class="pt-2 text-sm text-ink-soft">{{ __('How a child admitted after the session began is billed, the order fees are taken in, and the late fee.') }}</p>
                @endif
                @if ($guide !== [])
                    <div class="mt-3">
                        <x-button @click="$dispatch('guide-start', { id: '{{ $guideId }}' })" variant="ghost" size="sm" dusk="show-me-how-settings">{{ __('Show me how') }}</x-button>
                    </div>
                @endif
            </x-slot:header>

            {{-- Only its own button starts it, never the page's (FeeSettingsDrawer::guideSteps). --}}
            <x-guide :id="$guideId" :steps="$guide" :only="true" />

            @if ($midYearPreview !== null)
                {{-- ======================================== the Apply preview --}}
                @php
                    $myRows = $midYearPreview['rows'];
                    $myTotals = $midYearPreview['totals'];
                    $myChanges = $myTotals['added_lines'] + $myTotals['removed_lines'] + $myTotals['redated_lines'];
                @endphp
                @if ($myRows === [])
                    <div class="px-2 py-12 text-center" dusk="mid-year-nothing">
                        <p class="text-lead text-ink">{{ __('Nothing to change') }}</p>
                        <p class="mt-1 text-body text-ink-muted">{{ __('Every mid-year admission’s bill already follows the saved setting.') }}</p>
                    </div>
                @else
                    {{-- Totals as a short ledger, not tiles: on a phone three
                         tiles would push the students below the fold. --}}
                    <dl class="grid max-w-xl grid-cols-1 gap-3 border-y border-line py-4" aria-live="polite" data-guide="apply-totals" dusk="mid-year-totals">
                        <div class="flex flex-wrap items-baseline justify-between gap-3">
                            <dt class="t-overline text-ink-muted">{{ __('To add') }}</dt>
                            <dd class="t-num text-body font-medium text-ink">{{ Money::rupees($myTotals['added']) }} <span class="text-sm font-normal text-ink-muted">· {{ trans_choice('{0}no lines|{1}1 line|[2,*]:count lines', $myTotals['added_lines'], ['count' => $myTotals['added_lines']]) }}</span></dd>
                        </div>
                        <div class="flex flex-wrap items-baseline justify-between gap-3">
                            <dt class="t-overline text-ink-muted">{{ __('To take off') }}</dt>
                            <dd class="t-num text-body font-medium text-ink">{{ Money::rupees($myTotals['removed']) }} <span class="text-sm font-normal text-ink-muted">· {{ trans_choice('{0}no lines|{1}1 line|[2,*]:count lines', $myTotals['removed_lines'], ['count' => $myTotals['removed_lines']]) }}</span></dd>
                        </div>
                        <div class="flex flex-wrap items-baseline justify-between gap-3">
                            <dt class="t-overline text-ink-muted">{{ __('Due dates moved') }}</dt>
                            <dd class="t-num text-body text-ink">{{ $myTotals['redated_lines'] }}</dd>
                        </div>
                        <div class="flex flex-wrap items-baseline justify-between gap-3">
                            <dt class="t-overline text-ink-muted">{{ __('Paid lines kept as they are') }}</dt>
                            <dd class="t-num text-body text-ink">{{ $myTotals['kept_paid'] }}</dd>
                        </div>
                    </dl>

                    <div class="overflow-x-auto md:-mx-6" data-guide="apply-table">
                        <table class="w-full min-w-[56rem] border-collapse text-body" data-stack data-pin="1" dusk="mid-year-table">
                            <thead>
                                <tr class="border-b border-line bg-surface-sunk text-left">
                                    <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Student') }}</th>
                                    <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Class') }}</th>
                                    <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Admitted') }}</th>
                                    <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('To add') }}</th>
                                    <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('To take off') }}</th>
                                    <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Due dates moved') }}</th>
                                    <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Paid, kept as is') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($myRows as $row)
                                    <tr class="u-row border-b border-line-soft last:border-0" wire:key="my-{{ $row['student_id'] }}" dusk="mid-year-row-{{ $row['student_id'] }}">
                                        <td class="px-4 py-3" data-cell="identity">
                                            <span class="block font-medium text-ink"><x-student-link :student="$row['student_id']" :name="$row['name']" /> <x-rte-badge :rte="(bool) ($row['rte'] ?? false)" class="ml-1" /></span>
                                            <span class="t-num block text-sm text-ink-muted">{{ $row['admission_no'] }}</span>
                                        </td>
                                        <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Class') }}">{{ $row['class'] }}</td>
                                        <td class="t-num px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Admitted') }}">{{ $row['admitted_on'] }}</td>
                                        @if ($row['error'] !== null)
                                            <td colspan="4" class="px-2.5 py-3 text-sm text-error" data-label="{{ __('Cannot apply') }}">{{ __('Will be skipped:') }} {{ $row['error'] }}</td>
                                        @else
                                            <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('To add') }}">
                                                <div>
                                                    {{ $row['added_lines'] > 0 ? Money::group($row['added']) : '—' }}
                                                    @if ($row['added_lines'] > 0)
                                                        <span class="block text-sm text-ink-muted">{{ trans_choice('{1}1 line|[2,*]:count lines', $row['added_lines'], ['count' => $row['added_lines']]) }}</span>
                                                    @endif
                                                </div>
                                            </td>
                                            <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('To take off') }}">
                                                <div>
                                                    {{ $row['removed_lines'] > 0 ? Money::group($row['removed']) : '—' }}
                                                    @if ($row['removed_lines'] > 0)
                                                        <span class="block text-sm text-ink-muted">
                                                            {{ trans_choice('{1}1 line|[2,*]:count lines', $row['removed_lines'], ['count' => $row['removed_lines']]) }}@if ($row['rte_lines'] > 0) · {{ trans_choice('{1}1 on RTE|[2,*]:count on RTE', $row['rte_lines'], ['count' => $row['rte_lines']]) }}@endif
                                                        </span>
                                                    @endif
                                                </div>
                                            </td>
                                            <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Due dates moved') }}">{{ $row['redated_lines'] ?: '—' }}</td>
                                            <td class="px-4 py-3 text-sm text-ink-soft" data-label="{{ __('Paid, kept as is') }}">{{ $row['kept_paid'] === [] ? '—' : implode(', ', $row['kept_paid']) }}</td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot class="hidden md:table-footer-group">
                                <tr class="border-t border-line bg-surface-sunk">
                                    <td colspan="3" class="t-overline px-4 py-3 text-ink-muted">{{ __('Total') }}</td>
                                    <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink" dusk="mid-year-total-added">{{ Money::group($myTotals['added']) }}</td>
                                    <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink" dusk="mid-year-total-removed">{{ Money::group($myTotals['removed']) }}</td>
                                    <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink">{{ $myTotals['redated_lines'] }}</td>
                                    <td class="t-num px-4 py-3 text-sm text-ink-soft">{{ trans_choice('{0}—|{1}1 line|[2,*]:count lines', $myTotals['kept_paid'], ['count' => $myTotals['kept_paid']]) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>

                    <ul class="flex list-disc flex-col gap-1 pl-5 text-sm text-ink-muted">
                        <li>{{ __('Instalments now owed are billed. Past ones fall due on the admission date, so there is no late fee from before the child joined.') }}</li>
                        <li>{{ __('Unpaid fees no longer owed are cancelled. A fee the government paid (RTE) is taken off the claim too.') }}</li>
                        <li>{{ __('A line that has taken money is never changed. Refund it first if it should go.') }}</li>
                    </ul>
                @endif
            @else
                {{-- ===================================== mid-year admissions --}}
                <x-fieldset
                    :title="__('Mid-year admissions')"
                    :note="__('A child admitted after the session began. One setting for every student. New bills follow it as soon as it is saved.')"
                    :columns="1"
                    data-guide="mid-year"
                >
                    <fieldset @disabled(! $canEdit) class="contents">
                        <div data-guide="settings-choice">
                            <x-form.radio-group
                                name="midYearFrom"
                                :label="__('Bill a mid-year admission')"
                                :options="$midYearOptions"
                                wire:model.live="midYearFrom"
                            />
                        </div>
                        <p class="text-sm text-ink-muted" dusk="mid-year-example">
                            @if ($midYearFrom === FeeRules::MID_YEAR_FROM_SESSION_START)
                                {{ __('A child admitted on 3 October pays every instalment from April. Past ones fall due on the admission date, so no late fee from before joining. A once-a-year fee is charged once.') }}
                            @else
                                {{ __('A child admitted on 3 October pays from the October instalment. Past ones are not charged; a once-a-year fee moves to the joining instalment.') }}
                            @endif
                        </p>
                        @if ($midYearFrom !== $midYearSaved)
                            <p class="t-overline text-warning" role="status" dusk="mid-year-unsaved">{{ __('Not saved yet') }}</p>
                        @endif
                        @if ($canEdit)
                            <div class="flex flex-wrap gap-3">
                                <x-button wire:click="saveBillingRule" variant="secondary" size="sm" wire:loading.attr="disabled" wire:target="saveBillingRule" data-guide="settings-save" dusk="save-mid-year">{{ __('Save setting') }}</x-button>
                                @unless ($sessionClosed)
                                    <x-button wire:click="previewMidYear" variant="ghost" size="sm" wire:loading.attr="disabled" wire:target="previewMidYear" data-guide="settings-apply" dusk="preview-mid-year">
                                        <span wire:loading.remove wire:target="previewMidYear">{{ __('Apply to existing mid-year admissions') }}</span>
                                        <span wire:loading wire:target="previewMidYear">{{ __('Working it out…') }}</span>
                                    </x-button>
                                @endunless
                            </div>
                            <p class="text-sm text-ink-muted">{{ __('Apply shows each student’s change first and writes nothing until you confirm. A line that has taken money is never changed.') }}</p>
                        @endif
                    </fieldset>
                </x-fieldset>

                {{-- ================================ collect fees in order --}}
                <x-fieldset
                    :title="__('Collect fees in order')"
                    :note="__('Previous year fees first, then each instalment in order. Library fines and store sales can be paid any time.')"
                    :columns="1"
                    data-guide="collect-order"
                >
                    <fieldset @disabled(! $canEdit) class="contents">
                        <x-form.checkbox
                            name="collectInOrder"
                            :label="__('Collect fees in order')"
                            :helper="__('Untick to let the cashier take any fee first.')"
                            wire:model.live="collectInOrder"
                            dusk="collect-in-order"
                        />
                        @if ($collectInOrder !== $collectInOrderSaved)
                            <p class="t-overline text-warning" role="status" dusk="collect-order-unsaved">{{ __('Not saved yet') }}</p>
                        @endif
                        @if ($canEdit)
                            <div class="flex flex-wrap gap-3">
                                <x-button wire:click="saveCollectOrder" variant="secondary" size="sm" wire:loading.attr="disabled" wire:target="saveCollectOrder" dusk="save-collect-order">{{ __('Save setting') }}</x-button>
                            </div>
                        @endif
                    </fieldset>
                </x-fieldset>

                {{-- ================================ when a student is a defaulter
                     Every defaulter list follows it (FeeDefaulterRuleService). --}}
                <x-fieldset
                    :title="__('When a student shows as a defaulter')"
                    :note="__('How long after the due date an unpaid fee puts the student on the defaulter lists: Fee dues → Defaulters, Reports → Fee defaulters and the defaulter notices. The late fee has its own rule below.')"
                    :columns="1"
                    data-guide="defaulter-rule"
                >
                    <fieldset @disabled(! $canEdit) class="contents">
                        <x-form.radio-group
                            name="defaulterRule"
                            :label="__('Show as a defaulter')"
                            :options="$defaulterOptions"
                            wire:model.live="defaulterRule"
                        />
                        <div class="max-w-xs">
                            @if ($defaulterRule === \App\Services\FeeDefaulterRuleService::MONTH_DAY)
                                <x-form.field
                                    name="defaulterMonthDay" type="number" min="1" max="28" inputmode="numeric"
                                    :label="__('After this day of the month')"
                                    :helper="__('1 to 28. 20 means fees due in a month show from the 21st.')"
                                    wire:model.live.debounce.400ms="defaulterMonthDay"
                                    dusk="defaulter-month-day"
                                />
                            @else
                                <x-form.field
                                    name="defaulterDays" type="number" min="0" max="365" inputmode="numeric"
                                    :label="__('Days after the due date')"
                                    :helper="__('0 means from the day after the due date.')"
                                    wire:model.live.debounce.400ms="defaulterDays"
                                    dusk="defaulter-days"
                                />
                            @endif
                        </div>
                        @if ($defaulterExample !== '')
                            <p class="text-sm text-ink-muted" dusk="defaulter-example">{{ $defaulterExample }}</p>
                        @endif
                        @if ($defaulterSaved && ($defaulterRule !== $defaulterSaved['rule']
                            || ($defaulterRule === \App\Services\FeeDefaulterRuleService::DAYS && $defaulterDays !== (string) $defaulterSaved['days'])
                            || ($defaulterRule === \App\Services\FeeDefaulterRuleService::MONTH_DAY && $defaulterMonthDay !== (string) $defaulterSaved['month_day'])))
                            <p class="t-overline text-warning" role="status" dusk="defaulter-unsaved">{{ __('Not saved yet') }}</p>
                        @endif
                        @if ($canEdit)
                            <div class="flex flex-wrap gap-3">
                                <x-button wire:click="saveDefaulterRule" variant="secondary" size="sm" wire:loading.attr="disabled" wire:target="saveDefaulterRule" dusk="save-defaulter-rule">{{ __('Save setting') }}</x-button>
                            </div>
                        @endif
                    </fieldset>
                </x-fieldset>

                {{-- ============================ concession limit at the counter
                     Seen by everyone who opens Settings; changed only by the
                     admin and the principal (fees.concession.approve). --}}
                <x-fieldset
                    :title="__('Concession limit at the counter')"
                    :note="__('The most concession one student can get at the counter in a session. Above this, only the principal can give it. Concessions from the school’s list are not counted.')"
                    :columns="1"
                    data-guide="concession-limit"
                >
                    <fieldset @disabled(! $canSetLimit) class="contents">
                        <div class="max-w-xs">
                            <x-form.money
                                name="concessionLimit"
                                :label="__('Up to, for one student')"
                                :suffix="__('/ session')"
                                :helper="__('Type 0 if every typed concession needs the principal.')"
                                wire:model.live.debounce.400ms="concessionLimit"
                                dusk="concession-limit"
                            />
                        </div>
                        @if ($canSetLimit)
                            @if ($concessionLimit !== $concessionLimitSaved)
                                <p class="t-overline text-warning" role="status" dusk="concession-limit-unsaved">{{ __('Not saved yet') }}</p>
                            @endif
                            <div class="flex flex-wrap gap-3">
                                <x-button wire:click="saveConcessionLimit" variant="secondary" size="sm" wire:loading.attr="disabled" wire:target="saveConcessionLimit" dusk="save-concession-limit">{{ __('Save limit') }}</x-button>
                            </div>
                        @else
                            <p class="text-sm text-ink-muted" dusk="concession-limit-locked">{{ __('Only the admin or the principal can change this.') }}</p>
                        @endif
                    </fieldset>
                </x-fieldset>

                {{-- ============================================== late fee
                     The school's one late fee rule - its own component, as it
                     was on the old Late fee tab. --}}
                <section class="flex flex-col gap-6 border-t border-line pt-8" aria-labelledby="late-fee-heading" dusk="late-fee-section">
                    <h3 id="late-fee-heading" class="text-lg leading-7 font-medium text-ink">{{ __('Late fee setting') }}</h3>
                    <livewire:fees.late-fee-rule key="settings-late-fee-rule" />
                </section>

                <p class="text-sm text-ink-muted" data-guide="settings-rte" dusk="rte-moved-note">
                    {{ __('RTE settings are on School details.') }}
                    @can('settings.school')
                        <a href="{{ route('settings.school') }}" wire:navigate class="t-label text-copper-text underline underline-offset-4 hover:text-copper">{{ __('Open School details') }}</a>
                    @endcan
                </p>
            @endif

            <x-slot:footer>
                @if ($midYearPreview !== null)
                    @if ($myChanges > 0)
                        <x-button
                            wire:click="applyMidYear"
                            data-confirm-title="{{ trans_choice('{1}Apply to 1 student?|[2,*]Apply to :count students?', $myTotals['students'], ['count' => $myTotals['students']]) }}"
                            wire:confirm="{{ __('This will add :added and take off :removed on the bills of :students students. Continue?', ['added' => Money::rupees($myTotals['added']), 'removed' => Money::rupees($myTotals['removed']), 'students' => $myTotals['students']]) }}"
                            wire:loading.attr="disabled"
                            wire:target="applyMidYear"
                            data-guide="apply-confirm"
                            dusk="apply-mid-year"
                        >
                            <span wire:loading.remove wire:target="applyMidYear">{{ trans_choice('{1}Apply to 1 student|[2,*]Apply to :count students', $myTotals['students'], ['count' => $myTotals['students']]) }}</span>
                            <span wire:loading wire:target="applyMidYear">{{ __('Applying…') }}</span>
                        </x-button>
                    @endif
                    <x-button variant="ghost" wire:click="closeMidYearPreview" data-guide="apply-back" dusk="close-mid-year">{{ __('Back to settings') }}</x-button>
                @else
                    <x-button variant="ghost" x-on:click="shut()" dusk="settings-close">{{ __('Close') }}</x-button>
                @endif
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
