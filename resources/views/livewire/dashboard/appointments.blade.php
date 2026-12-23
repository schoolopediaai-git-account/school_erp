{{--
    Parent appointments on the dashboard (appointments-plan.md §7). Today's
    confirmed meetings in time order, and how many parents wait for an
    answer. Every line opens that appointment on the Appointments page; the
    waiting count opens the waiting list. "Waiting" travels as a word.
--}}
<x-card :title="__('Appointments today')" tone="raised" accent="copper" data-section="dashboard.appointments">
    @if ($appointments['href'])
        <x-slot:action>
            <x-button variant="ghost" size="sm" :href="$appointments['href']" wire:navigate>{{ __('See all') }}</x-button>
        </x-slot:action>
    @endif
    <div class="flex flex-col gap-5">
        @if ($appointments['waiting'] > 0)
            <a @if ($appointments['href']) href="{{ $appointments['href'] }}" wire:navigate @endif class="flex flex-wrap items-baseline gap-3" data-appointments="waiting">
                <span class="t-num t-title text-2xl text-ink">{{ number_format($appointments['waiting']) }}</span>
                <span class="t-overline bg-warning-fill px-2 py-0.5 text-warning">{{ __('Waiting') }}</span>
                <span class="text-body text-ink-soft">{{ trans_choice('{1}parent waits for an answer|[2,*]parents wait for an answer', $appointments['waiting']) }}</span>
            </a>
        @endif

        @if ($appointments['today']->isEmpty())
            <p class="text-body text-ink-soft" data-appointments="none">{{ __('No appointments today.') }}</p>
        @else
            <ul class="flex flex-col">
                @foreach ($appointments['today'] as $appointment)
                    @php $link = $appointments['href'] ? route('frontdesk.appointments', ['appointment' => $appointment->id, 'status' => $appointment->status]) : null; @endphp
                    <li wire:key="dash-appointment-{{ $appointment->id }}" class="border-b border-line-soft py-3 first:pt-0 last:border-0 last:pb-0">
                        <a @if ($link) href="{{ $link }}" wire:navigate @endif class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                            <span class="min-w-0 text-body text-ink">
                                <span class="inline-flex items-center">{{ $appointment->student?->fullName() ?? '—' }}@if ($appointment->student)<x-rte-badge :student="$appointment->student" class="ml-1" />@endif</span>
                                <span class="block text-sm text-ink-muted">{{ $appointment->meetWith?->name }}@if ($appointment->meetStaff) · {{ $appointment->meetStaff->fullName() }}@endif</span>
                            </span>
                            <span class="t-num shrink-0 text-body text-ink-soft">{{ $appointment->timeLabel() }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</x-card>
