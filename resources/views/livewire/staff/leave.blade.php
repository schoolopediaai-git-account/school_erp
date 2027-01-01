<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Staff leave')"
        :subtitle="__('Applications waiting on a decision, what each person has left, and the kinds of leave the school gives. Approving a leave marks the register itself.')"
    >
        {{-- Applying is the page's Add; deciding, taking back and changing a
             balance its Edit; removing a kind its Delete (Settings ->
             Permissions). Each control shows only to someone who has it. --}}
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @can('leave.manage:add')
                <x-button wire:click="openApply" :active="$applyOpen" data-guide="leave-apply">{{ __('Apply for leave') }}</x-button>
            @endcan
        </x-slot:actions>
    </x-page-header>

    <x-guide :id="$guideId" :steps="$guide" />

    {{-- The four numbers somebody opens this screen to see. --}}
    <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 xl:grid-cols-4" data-guide="leave-stats">
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="amber" icon="leave" :index="0"
            :label="__('Waiting on a decision')"
            :value="$summary['waiting']"
            :href="route('staff.leave', ['tab' => 'requests', 'show' => 'PENDING'])"
            :picked="$tab === 'requests' && $show === 'PENDING'"
            :note="__('Leave applications nobody has approved or turned down yet.')"
            :meta="$summary['waiting'] ? trans_choice('{1}1 day asked for|[2,*]:count days asked for', $summary['waiting_days'] > 1 ? 2 : 1, ['count' => rtrim(rtrim(number_format($summary['waiting_days'], 1), '0'), '.')]) : __('Nothing pending')"
        />
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="copper" icon="check" :index="1"
            :label="__('Away today')"
            :value="$summary['away_today']"
            :href="route('staff.leave', ['tab' => 'requests', 'show' => 'AWAY_TODAY'])"
            :picked="$tab === 'requests' && $show === 'AWAY_TODAY'"
            :note="__('Staff on approved leave today.')"
            :meta="__('On approved leave, :date', ['date' => now()->format('d/m/Y')])"
        />
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="stone" icon="attendance" :index="2"
            :label="__('Approved this month')"
            :value="rtrim(rtrim(number_format($summary['this_month'], 1), '0'), '.')"
            :href="route('staff.leave', ['tab' => 'requests', 'show' => 'THIS_MONTH'])"
            :picked="$tab === 'requests' && $show === 'THIS_MONTH'"
            :note="__('Leave days approved that start this month.')"
            :meta="__('Days, starting in :month', ['month' => now()->format('F')])"
        />
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="ink" icon="staff" :index="3"
            :label="__('Kinds of leave')"
            :value="$activeTypes->count()"
            :href="route('staff.leave', ['tab' => 'types'])"
            :picked="$tab === 'types'"
            :note="__('Types of leave in use, like casual or sick leave.')"
            :meta="trans_choice('{0}Nobody enrolled|{1}Given to 1 person enrolled|[2,*]:count people enrolled may take them', $people->count(), ['count' => $people->count()])"
        />
    </div>

    @if ($applyOpen && Gate::allows('leave.manage:add'))
        @include('livewire.staff.partials.leave-apply')
    @endif

    {{-- Buttons, not links: the tab is state on this screen and in the URL. --}}
    <nav class="-mb-px flex overflow-x-auto border-b border-line [scrollbar-width:none]" aria-label="{{ __('What to show') }}" data-guide="leave-tabs">
        @foreach ([
            'requests' => [__('Applications'), __('Applications')],
            'balances' => [__('Remaining leaves to take'), __('Balances')],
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
