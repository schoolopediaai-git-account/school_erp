{{-- One person at a time: given, taken, left, kind by kind. Nobody reads a
     grid of 60 staff by 6 kinds of leave, and it would not fit a phone.
     One white card: the person picker, then their kinds running to the
     card's edges. --}}
<x-card tone="raised" accent="copper" aria-label="{{ __('Remaining leaves to take') }}">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between sm:gap-5" data-guide="leave-balance-person">
        <x-form.select
            name="balanceStaffId"
            wire:model.live="balanceStaffId"
            :label="__('Person')"
            :options="$people->mapWithKeys(fn ($p) => [$p->id => $p->fullName().' · '.$p->employee_code])->all()"
            :placeholder="__('Choose a person')"
            keyed
            class="sm:max-w-md"
        />

        @can('leave.manage:edit')
            <x-button variant="ghost" wire:click="allotYear" data-guide="leave-allot-year" wire:confirm="{{ __('Give everybody this year’s leave? People who already have it are left alone.') }}">
                {{ __('Give everybody the year') }}
            </x-button>
        @endcan
    </div>

    @if (! $balanceStaff)
        <p class="mt-6 border border-dashed border-line px-4 py-10 text-center text-body text-ink-muted">
            {{ __('Choose a person to see what they have left.') }}
        </p>
    @elseif ($balances->isEmpty())
        <p class="mt-6 border border-dashed border-line px-4 py-10 text-center text-body text-ink-muted">
            {{ Gate::allows('leave.manage:add')
                ? __('No kinds of leave are set up yet. Add them under Kinds of leave.')
                : __('No kinds of leave are set up yet.') }}
        </p>
    @else
        <ol class="-mx-6 mt-6 -mb-6 flex flex-col border-t border-line-soft" data-guide="leave-balance-list">
            @foreach ($balances as $row)
                @php
                    $type = $row['type'];
                    $left = $row['left'];
                    $share = $row['total'] > 0 ? min(100, round($row['used'] / $row['total'] * 100)) : 0;
                    $number = fn ($value) => rtrim(rtrim(number_format((float) $value, 1), '0'), '.');
                @endphp

                <li wire:key="balance-{{ $type->id }}" class="u-row flex flex-col gap-3 border-b border-line-soft px-6 py-4 last:border-b-0">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div class="min-w-0">
                            <p class="text-body font-medium text-ink">
                                {{ $type->name }}
                                <span class="t-num text-ink-muted">({{ $type->code }})</span>
                            </p>
                            <p class="text-sm text-ink-muted">
                                @if ($type->isUnlimited())
                                    {{ __('No yearly limit — as much as is approved') }}
                                @else
                                    {{ __(':given given', ['given' => $number($row['total'])]) }}
                                    @if ($row['carried_in'] > 0)
                                        · {{ __(':days carried in', ['days' => $number($row['carried_in'])]) }}
                                    @endif
                                @endif
                                @unless ($type->is_paid) · {{ __('without pay') }} @endunless
                            </p>
                        </div>

                        <div class="flex items-end gap-5 sm:shrink-0">
                            <p class="flex flex-col">
                                <span class="t-overline text-ink-muted">{{ __('Taken') }}</span>
                                <span class="t-num text-heading-lg leading-7 text-ink">{{ $number($row['used']) }}</span>
                            </p>
                            <p class="flex flex-col">
                                <span class="t-overline text-ink-muted">{{ __('Left') }}</span>
                                <span @class([
                                    't-num text-heading-lg leading-7',
                                    'text-ink-muted' => $left === null,
                                    'text-error' => $left !== null && $left <= 0,
                                    'text-ink' => $left !== null && $left > 0,
                                ])>{{ $left === null ? '—' : $number($left) }}</span>
                            </p>

                            {{-- The office correcting one person's allotment: a
                                 new joiner gets part of the year. --}}
                            @if (! $type->isUnlimited() && Gate::allows('leave.manage:edit'))
                                <label class="flex flex-col gap-1" data-guide="leave-give">
                                    <span class="t-overline text-ink-muted">{{ __('Give') }}</span>
                                    <input
                                        type="number" step="0.5" min="0" inputmode="decimal"
                                        value="{{ $number($row['allotted']) }}"
                                        wire:change="setAllotted({{ $type->id }}, $event.target.value)"
                                        aria-label="{{ __('Days of :type given to :name', ['type' => $type->name, 'name' => $balanceStaff->fullName()]) }}"
                                        class="u-input w-24 py-1.5 text-sm"
                                    />
                                </label>
                            @endif
                        </div>
                    </div>

                    @if ($row['pending'] > 0)
                        <p class="text-sm text-warning">{{ __(':days more waiting on a decision', ['days' => $number($row['pending'])]) }}</p>
                    @endif

                    @unless ($type->isUnlimited())
                        <div class="h-1.5 w-full bg-line-soft" role="img"
                            aria-label="{{ __(':percent% of :type used', ['percent' => $share, 'type' => $type->name]) }}">
                            <div class="u-grow-x h-full {{ $share >= 100 ? 'bg-error' : 'bg-copper' }}"
                                style="width: {{ $share }}%; --i: {{ $loop->index }}"></div>
                        </div>
                    @endunless
                </li>
            @endforeach
        </ol>
    @endif
</x-card>
