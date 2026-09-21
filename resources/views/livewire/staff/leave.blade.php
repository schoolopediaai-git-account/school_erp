<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Leave')"
        :subtitle="__('Applications waiting on a decision, what each person has left, and the kinds of leave the school gives. Approving a leave marks the register itself.')"
    >
        <x-slot:actions>
            <x-button wire:click="openApply" :active="$applyOpen">{{ __('Apply for leave') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- The four numbers somebody opens this screen to see. --}}
    <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 xl:grid-cols-4">
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="amber" icon="leave" :index="0"
            :label="__('Waiting on a decision')"
            :value="$summary['waiting']"
            :meta="$summary['waiting'] ? trans_choice('{1}1 day asked for|[2,*]:count days asked for', $summary['waiting_days'] > 1 ? 2 : 1, ['count' => rtrim(rtrim(number_format($summary['waiting_days'], 1), '0'), '.')]) : __('Nothing pending')"
        />
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="copper" icon="check" :index="1"
            :label="__('Away today')"
            :value="$summary['away_today']"
            :meta="__('On approved leave, :date', ['date' => now()->format('d/m/Y')])"
        />
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="stone" icon="attendance" :index="2"
            :label="__('Approved this month')"
            :value="rtrim(rtrim(number_format($summary['this_month'], 1), '0'), '.')"
            :meta="__('Days, starting in :month', ['month' => now()->format('F')])"
        />
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="ink" icon="staff" :index="3"
            :label="__('Kinds of leave')"
            :value="$activeTypes->count()"
            :meta="trans_choice('{0}Nobody on the roll|{1}Given to 1 person on the roll|[2,*]:count people on the roll may take them', $people->count(), ['count' => $people->count()])"
        />
    </div>

    @if ($applyOpen)
        @include('livewire.staff.partials.leave-apply')
    @endif

    {{-- Buttons, not links: the tab is state on this screen and in the URL. --}}
    <nav class="-mb-px flex overflow-x-auto border-b border-line [scrollbar-width:none]" aria-label="{{ __('What to show') }}">
        @foreach ([
            'requests' => [__('Applications'), __('Applications')],
            'balances' => [__('What is left'), __('Balances')],
            'types' => [__('Kinds of leave'), __('Kinds')],
        ] as $key => $labels)
            <button
                type="button"
                wire:click="$set('tab', '{{ $key }}')"
                aria-pressed="{{ $tab === $key ? 'true' : 'false' }}"
                @class([
                    't-label u-sheen u-sheen-light shrink-0 border-b-[3px] px-3 py-3 whitespace-nowrap transition-colors duration-200 sm:px-4',
                    'border-b-copper text-ink' => $tab === $key,
                    'border-b-transparent text-ink-muted hover:bg-surface-tint hover:text-ink' => $tab !== $key,
                ])
            ><span class="sm:hidden">{{ $labels[1] }}</span><span class="hidden sm:inline">{{ $labels[0] }}</span></button>
        @endforeach
    </nav>

    @if ($tab === 'requests')
        @include('livewire.staff.partials.leave-requests')
    @elseif ($tab === 'balances')
        @include('livewire.staff.partials.leave-balances')
    @else
        @include('livewire.staff.partials.leave-types')
    @endif
</div>
