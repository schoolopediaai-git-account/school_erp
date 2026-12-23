{{--
 | "Transport fees" on the Collect fees side panel (owner 2026-11-16),
 | through the AssignsTransportFees trait: the drawer that adds this
 | student's transport fee - so much a month, for 12 months unless fewer -
 | as one line with the total, and the confirm that takes it off.
 | Needs $transport (AssignsTransportFees::transportView) and $student.
--}}
@php use App\Support\Fees\Money; @endphp

@if ($transport['can'])
    @if ($transportOpen)
        <x-drawer wire:key="transport-drawer" close="closeTransport" :label="__('Transport fees')">
            <x-slot:header>
                <div>
                    <p class="t-overline text-ink-muted">{{ $student->fullName() }}</p>
                    <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Transport fees') }}</h2>
                    <p class="pt-2 text-sm text-ink-soft">{{ __('Type this student\'s transport fee for one month. The months are added up and shown in the fees as one line with the total, which can be paid all at once or in parts.') }}</p>
                </div>
            </x-slot:header>

            <div class="flex flex-col gap-6">
                <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                    <x-form.field
                        name="transportMonthly"
                        type="number"
                        step="0.01"
                        min="0"
                        :label="__('Amount a month (₹)')"
                        :helper="__('This student\'s own transport fee for one month.')"
                        wire:model.live.debounce.400ms="transportMonthly"
                        required
                        dusk="transport-monthly"
                    />
                    <x-form.field
                        name="transportMonths"
                        type="number"
                        step="1"
                        min="1"
                        max="12"
                        :label="__('Months')"
                        :helper="__('12 for the whole year. Fewer if the student starts later.')"
                        wire:model.live.debounce.400ms="transportMonths"
                        required
                        dusk="transport-months"
                    />
                    <div class="md:col-span-2">
                        <x-form.field
                            name="transportNote"
                            :label="__('Note')"
                            :helper="__('Optional. Like the route or the stop. It shows under the fee.')"
                            wire:model="transportNote"
                            dusk="transport-note"
                        />
                    </div>
                </div>

                <div class="flex items-baseline justify-between border-l-[3px] border-l-copper bg-surface-tint px-5 py-4" dusk="transport-total">
                    <p class="text-body text-ink-soft">{{ __('Total added to the fees') }}</p>
                    <p class="text-lead font-medium text-ink">{{ $transport['total'] !== null ? Money::rupees($transport['total']) : '—' }}</p>
                </div>
            </div>

            <x-slot:footer>
                <x-button wire:click="saveTransport" wire:loading.attr="disabled" wire:target="saveTransport" dusk="save-transport">
                    <span wire:loading.remove wire:target="saveTransport">{{ __('Add to fees') }}</span>
                    <span wire:loading wire:target="saveTransport">{{ __('Adding…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="closeTransport">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    @if ($transport['removing'])
        @php $gone = $transport['removing']; @endphp
        <x-confirm
            :title="__('Remove transport fee?')"
            :body="__('Transport fees of :amount come off this student\'s fees.', ['amount' => Money::rupees($gone['amount'])])"
            :confirm="__('Remove')"
            action="confirmRemoveTransport"
            cancel="cancelRemoveTransport"
        >
            <div class="mt-4">
                <x-form.field name="transportRemoveReason" :label="__('Reason')" wire:model="transportRemoveReason" required dusk="transport-remove-reason" />
            </div>
        </x-confirm>
    @endif
@endif
