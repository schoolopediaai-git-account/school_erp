{{--
 | The strip under the class fee chart: heads for picked students only (bus,
 | hostel) - their amount and "Pick students (12)" - and heads not on the
 | chart yet because their plan has no due dates in this session.
--}}
@php
    use App\Livewire\Fees\FeeSetup;
@endphp
<div @class(['flex flex-col gap-6', 'hidden' => $chosen->isEmpty() && $undated->isEmpty() && $pickingHead === null]) data-print-hide>
    @if ($chosen->isNotEmpty())
        <section class="flex flex-col gap-3 border border-line bg-surface px-4 py-4 sm:px-5" aria-labelledby="picked-heads-title" dusk="picked-heads">
            <div class="flex flex-col gap-1">
                <h2 id="picked-heads-title" class="t-overline text-copper-text">{{ __('For picked students') }}</h2>
                <p class="text-sm text-ink-muted">{{ __('Not on the chart: these are given only to the students you pick, whatever their class.') }}</p>
            </div>
            <ul class="flex flex-col divide-y divide-line-soft">
                @foreach ($chosen as $head)
                    @php
                        $figure = FeeSetup::figure($head->amount === null ? null : (float) $head->amount);
                        $planned = $head->plan !== null && in_array((int) $head->fee_plan_id, $dated, true);
                    @endphp
                    <li class="flex flex-col gap-3 py-3 md:flex-row md:items-center md:justify-between md:gap-6" wire:key="picked-{{ $head->id }}" dusk="picked-head-{{ $head->id }}">
                        <div class="min-w-0">
                            @if ($canChangeHeads && ! $readOnly)
                                <button type="button" wire:click="$dispatch('open-fee-head', { id: {{ $head->id }} })" class="font-medium text-ink underline decoration-dotted underline-offset-4 hover:text-copper-text hover:decoration-solid" title="{{ __('Change :head', ['head' => $head->name]) }}">{{ $head->name }}</button>
                            @else
                                <span class="font-medium text-ink">{{ $head->name }}</span>
                            @endif
                            <span class="block text-sm text-ink-muted">
                                {{ $head->plan?->name ?? __('No instalment plan yet') }}
                                @if ($head->plan && ! $planned)
                                    · {{ __('no due dates this session') }}
                                @endif
                            </span>
                        </div>
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                            @if ($canEdit && ! $readOnly)
                                {{-- Saved on Enter or on leaving the box, with "Saving…" then "✓ Saved". --}}
                                <div class="w-full sm:w-48" x-data="{ state: '' }">
                                    <div wire:key="picked-amount-{{ $head->id }}-{{ $figure }}">
                                        <x-form.money
                                            name="headAmount.{{ $head->id }}"
                                            :label="__('Amount for :head', ['head' => $head->name])"
                                            hide-label
                                            :suffix="$head->charge_once ? __('once') : __('/ year')"
                                            :placeholder="__('Set an amount')"
                                            value="{{ $figure }}"
                                            x-on:keydown.enter.prevent="$el.blur()"
                                            x-on:change="const box = $root; state = 'saving'; $wire.setHeadAmount({{ $head->id }}, $event.target.value).then(() => { state = box.querySelector('[id$=-error]') ? '' : 'saved'; setTimeout(() => state = '', 2000) })"
                                            dusk="picked-amount-{{ $head->id }}"
                                        />
                                    </div>
                                    <p class="mt-1 h-4 font-mono text-sm tracking-[0.06em]" aria-live="polite">
                                        <span x-show="state === 'saving'" x-cloak class="text-ink-muted">{{ __('Saving…') }}</span>
                                        <span x-show="state === 'saved'" x-cloak class="text-success">✓ {{ __('Saved') }}</span>
                                    </p>
                                </div>
                            @else
                                <span class="t-num text-ink">{{ $head->amount === null ? __('Not set') : FeeSetup::rupees((float) $head->amount).' '.($head->charge_once ? __('once') : __('a year')) }}</span>
                            @endif
                            <x-button
                                variant="ghost"
                                size="sm"
                                class="whitespace-nowrap"
                                wire:click="openPickStudents({{ $head->id }})"
                                wire:loading.attr="disabled"
                                wire:target="openPickStudents({{ $head->id }})"
                                dusk="pick-students-{{ $head->id }}"
                            >{{ __('Pick students (:count)', ['count' => $counts[$head->id] ?? 0]) }}</x-button>
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($undated->isNotEmpty())
        <section class="flex flex-col gap-2 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3" aria-labelledby="undated-heads-title" dusk="undated-heads">
            <h2 id="undated-heads-title" class="t-overline text-warning">{{ __('Not on the chart yet') }}</h2>
            <ul class="flex flex-col gap-1 text-body text-ink">
                @foreach ($undated as $head)
                    <li class="flex flex-wrap items-baseline gap-x-3 gap-y-1" wire:key="undated-{{ $head->id }}">
                        <span class="font-medium">{{ $head->name }}</span>
                        <span class="text-sm text-ink-soft">{{ $head->plan ? __(':plan has no due dates this session.', ['plan' => $head->plan->name]) : __('No instalment plan yet.') }}</span>
                        @if (! $readOnly)
                            @if ($head->plan && $canDates)
                                <button type="button" wire:click="$dispatch('open-instalments', { head: {{ $head->id }} })" class="t-label text-sm text-copper-text underline underline-offset-4 hover:text-copper" dusk="undated-dates-{{ $head->id }}">{{ __('Give it dates') }}</button>
                            @elseif ($canChangeHeads)
                                <button type="button" wire:click="$dispatch('open-fee-head', { id: {{ $head->id }} })" class="t-label text-sm text-copper-text underline underline-offset-4 hover:text-copper">{{ __('Pick a plan') }}</button>
                            @endif
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($pickingHead !== null)
        <livewire:fees.pick-head-students :head-id="$pickingHead" :key="'pick-head-'.$pickingHead" />
    @endif
</div>
