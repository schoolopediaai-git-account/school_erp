{{--
 | One student's block on Still to give: who (photo, name, admission no.,
 | class and section), then each item still owed, kit by kit - how many are
 | left of how many, the size noted, the fee receipt - with its flag in
 | amber and the note, and the session each due belongs to (an earlier
 | session's open due carries forward). Expects $student, $dues (that
 | student's rows), $qty, $sessionNames, $currentSessionId.
--}}
@php
    use App\Models\Inventory\StockHandoverDue;

    $enrolment = $student->enrollments->first();
    $canGive = $dues->contains(fn ($d) => $d->status === StockHandoverDue::OPEN);
    $flagLabels = [
        StockHandoverDue::FLAG_RECEIPT_CANCELLED => __('Receipt cancelled'),
        StockHandoverDue::FLAG_REFUNDED => __('Refund made'),
    ];
@endphp

<li wire:key="hd-student-{{ $student->id }}" class="flex flex-col gap-4 border-b border-line-soft py-5 lg:flex-row lg:items-start lg:gap-8" data-student="{{ $student->id }}">
    <div class="flex min-w-0 items-center gap-4 lg:w-72 lg:shrink-0">
        <x-student-photo :student="$student" size="sm" />
        <div class="min-w-0">
            <p class="truncate font-medium text-ink">{{ $student->fullName() }}</p>
            <p class="t-num text-sm text-ink-muted">
                {{ $student->admission_no }}@if ($enrolment) · {{ $enrolment->classLabel() }}@endif
            </p>
        </div>
    </div>

    <div class="flex min-w-0 flex-1 flex-col gap-4">
        @foreach ($dues->groupBy('item_kit_id') as $kitDues)
            <div class="flex flex-col gap-2" wire:key="hd-kit-{{ $student->id }}-{{ $kitDues->first()->item_kit_id }}">
                <p class="t-overline text-ink-muted">{{ $kitDues->first()->kit?->name }}</p>
                <ul class="flex flex-col divide-y divide-line-soft border border-line-soft" role="list">
                    @foreach ($kitDues as $due)
                        @php
                            $open = $due->status === StockHandoverDue::OPEN;
                            $unit = (string) $due->item->unit?->code;
                        @endphp
                        <li wire:key="hd-due-{{ $due->id }}" @class(['flex flex-col gap-2 px-4 py-3', 'bg-warning-fill' => $due->flag !== null]) data-due="{{ $due->id }}">
                            <div class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1">
                                <p class="min-w-0 text-ink">
                                    <span class="font-medium">{{ $due->item->name }}</span>
                                    @if ($due->variant && $due->variant->size !== '')
                                        <span class="text-ink-soft">· {{ __('size :size', ['size' => $due->variant->size]) }}</span>
                                    @endif
                                </p>
                                <p class="t-num text-ink" data-figure="left">
                                    @if ($open)
                                        <span class="font-medium">{{ $qty($due->outstanding()) }}</span>
                                        <span class="text-sm text-ink-muted">{{ $unit }} {{ __('left') }}</span>
                                        <span class="text-sm text-ink-muted">({{ __('given :given of :due', ['given' => $qty($due->qty_given), 'due' => $qty($due->qty_due)]) }})</span>
                                    @else
                                        <span class="t-overline text-ink-muted">{{ $due->status === StockHandoverDue::CLOSED ? __('Given in full') : __('Cancelled') }}</span>
                                        <span class="text-sm text-ink-muted">({{ __('given :given of :due', ['given' => $qty($due->qty_given), 'due' => $qty($due->qty_due)]) }})</span>
                                    @endif
                                </p>
                            </div>

                            <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2">
                                <p class="t-num text-sm text-ink-muted">
                                    {{ $due->fee_receipt_no ? __('Fee receipt :no', ['no' => $due->fee_receipt_no]) : __('No receipt number') }}
                                    @if (isset($sessionNames[(int) $due->academic_session_id]))
                                        <span @class(['text-warning' => (int) $due->academic_session_id !== (int) ($currentSessionId ?? 0)]) data-session="{{ $due->academic_session_id }}">· {{ __('Session :name', ['name' => $sessionNames[(int) $due->academic_session_id]]) }}</span>
                                    @endif
                                </p>
                                <div class="flex flex-wrap items-center gap-2">
                                    @if ($due->flag !== null)
                                        <x-button size="sm" variant="ghost" wire:click="clearFlag({{ $due->id }})" wire:loading.attr="disabled" wire:target="clearFlag({{ $due->id }})" dusk="hd-clear-flag-{{ $due->id }}">{{ __('Mark as checked') }}</x-button>
                                    @endif
                                    @if ($open)
                                        <x-button size="sm" variant="ghost" wire:click="askCancel({{ $due->id }})" wire:loading.attr="disabled" wire:target="askCancel({{ $due->id }})" dusk="hd-cancel-{{ $due->id }}">{{ __('Cancel') }}</x-button>
                                    @endif
                                </div>
                            </div>

                            @if ($due->flag !== null)
                                <p class="border-l-[3px] border-l-warning pl-3 text-sm leading-6 text-warning" data-flag="{{ $due->flag }}">
                                    <span class="t-overline">{{ $flagLabels[$due->flag] ?? __('Check first') }}</span>
                                    @if ($due->flag_note) <span class="text-ink-soft">— {{ $due->flag_note }}</span>@endif
                                </p>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    </div>

    @if ($canGive)
        <div class="lg:shrink-0">
            <x-button wire:click="startGive({{ $student->id }})" wire:loading.attr="disabled" wire:target="startGive({{ $student->id }})" :block="true" class="lg:w-auto" dusk="hd-give-{{ $student->id }}">
                <span wire:loading.remove wire:target="startGive({{ $student->id }})">{{ __('Give') }}</span>
                <span wire:loading wire:target="startGive({{ $student->id }})">{{ __('Opening…') }}</span>
            </x-button>
        </div>
    @endif
</li>
