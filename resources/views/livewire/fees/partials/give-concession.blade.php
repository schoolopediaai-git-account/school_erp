{{--
 | "Give one from the list" at the counter (owner 2026-10-14), through the
 | GivesConcessions trait: one of the school's concessions, the same grant as
 | the Concessions page, with its approval. A rupee figure typed on the spot
 | is not here - it is inline in "Take the payment", beside Waive off.
 |
 | Nothing is given until the cashier says yes to a confirm that names the
 | amount. Needs $concession (GivesConcessions::concessionView) and $student.
--}}
@php use App\Support\Fees\Money; @endphp

@if (isset($concession) && $concessionOpen && $concession['can'])
    <x-drawer wire:key="concession-drawer" close="closeConcession" :label="__('Give a concession from the list')">
        <x-slot:header>
            <div>
                <p class="t-overline text-ink-muted">{{ $student->fullName() }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Give a concession from the list') }}</h2>
                <p class="pt-2 text-sm text-ink-soft">{{ __('One of the school’s concessions, given as on the Concessions page, with its approval.') }}</p>
            </div>
        </x-slot:header>

        @if ($concession['options'] === [])
            <div class="flex flex-col gap-2 py-4" dusk="no-list-options">
                <p class="text-lead text-ink">{{ __('Nothing left on the list to give') }}</p>
                <p class="text-body text-ink-muted">{{ __('Every concession on the school’s list is already given to this student this session, or the list is empty. Add one on Concessions, or type a concession under Take the payment.') }}</p>
            </div>
        @else
            <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                <x-form.select
                    name="concessionId"
                    :label="__('Concession')"
                    :options="$concession['options']"
                    :keyed="true"
                    :placeholder="__('Pick from the school’s list')"
                    wire:model.live="concessionId"
                    required
                />
                <x-form.field
                    name="concessionNote"
                    :label="__('Note')"
                    :helper="__('Optional. Why this student has it - kept with the grant.')"
                    wire:model="concessionNote"
                />
            </div>

            @php $lp = $concession['listPreview']; @endphp
            @if ($lp)
                <div class="mt-6 flex flex-col gap-2 border-l-[3px] border-l-copper bg-surface-tint px-5 py-4" wire:loading.class="opacity-60" wire:target="concessionId" dusk="list-preview">
                    @if ($lp['needs_approval'])
                        <p class="text-body text-ink">
                            <span class="t-overline mr-1 bg-warning-fill px-2 py-0.5 text-warning">{{ __('Needs approval') }}</span>
                            {{ __('Waiting for approval — nothing comes off until it is approved.') }}
                        </p>
                        <p class="text-sm text-ink-soft">{{ __('Once approved it would save :amount on the unpaid instalments.', ['amount' => Money::rupees($lp['saves'])]) }}</p>
                    @else
                        <p class="text-lead text-ink">{{ __('Saves :amount on the unpaid instalments', ['amount' => Money::rupees($lp['saves'])]) }}</p>
                    @endif
                    @if ($lp['credit'] > 0)
                        <p class="text-sm text-ink-soft">{{ __(':amount more comes off instalments already paid, and is held as credit.', ['amount' => Money::rupees($lp['credit'])]) }}</p>
                    @endif
                    <p class="text-sm text-ink-muted">{{ __('It keeps coming off the later instalments, as on the Concessions page, until it is revoked.') }}</p>
                </div>
            @endif
        @endif

        <x-slot:footer>
            @if ($concession['options'] !== [])
                <x-button wire:click="askConcession" wire:loading.attr="disabled" wire:target="askConcession" dusk="give-concession">
                    {{ __('Give concession') }}
                </x-button>
            @endif
            <x-button variant="ghost" wire:click="closeConcession">{{ __('Cancel') }}</x-button>
        </x-slot:footer>
    </x-drawer>

    @if ($concessionConfirm && $concession['confirm'])
        <x-confirm
            :title="__('Give this concession?')"
            :body="$concession['confirm']"
            :confirm="__('Give concession')"
            action="confirmConcession"
            cancel="cancelConcession"
            variant="primary"
        />
    @endif
@endif
