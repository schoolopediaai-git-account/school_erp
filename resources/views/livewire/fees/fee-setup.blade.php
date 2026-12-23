{{--
 | Fee setup (M08-22), laid out like the school's paper fee chart (owner,
 | 2026-10-13).
 |
 | The first tab is the class fee chart. Adding a fee head, an instalment or
 | a class is a shortcut on the chart; mid-year admissions are under
 | Settings. Each of those is its own component, mounted here once and opened
 | by an event - so the page itself holds only the tab.
 |
 | "Who pays what" is read only. The late fee rule (LateFeeRule) is in
 | Settings since 2026-11-24; an old ?tab=fine link opens Settings. "Assign to students" (FeeAssignments, TickGroups) is hidden
 | from the tab bar by the owner (2026-10-14) - see FeeSetup.
--}}
@php
    use App\Livewire\Fees\FeeSetup;

    $chart = FeeSetup::TAB_CHART;
    $overview = FeeSetup::TAB_OVERVIEW;
@endphp
{{-- A chart just made opens by pressing its button, so fee-chart.js can ask
     about typing not saved first; until the switcher is drawn, it waits. --}}
<div class="flex flex-col gap-10"
    x-data="{
        openChart(id, tries = 0) {
            const tab = this.$root.querySelector('[data-chart-tab=&quot;' + id + '&quot;]');
            if (tab) { if (tab.getAttribute('aria-selected') !== 'true') tab.click(); return; }
            if (tries < 20) { setTimeout(() => this.openChart(id, tries + 1), 100); return; }
            $wire.showChart(id);
        },
    }"
    x-on:fee-chart-open.window="openChart($event.detail.id)"
    @if ($openSettings) x-init="setTimeout(() => $dispatch('open-fee-settings'), 0)" @endif
>
    <x-page-header
        data-print-hide
        :title="__('Fee setup')"
        :subtitle="$tab === $chart
            ? ($session ? __('Session :session · Type each class\'s fees on the chart and press Save fees.', ['session' => $session->name]) : null)
            : __('Every student this session with the fee groups and heads they carry, what that bills and what is still due.')"
    >
        <x-slot:actions>
            {{-- Every tab has its own walk-through (FeeSetup::render); the
                 chart's needs a session to point at. --}}
            @if ($guide !== [] && ($tab !== $chart || $session))
                <x-button @click="$dispatch('guide-start')" variant="ghost" size="sm" dusk="show-me-how">
                    {{ __('Show me how') }}
                </x-button>
            @endif
            @if ($tab === $chart && $session)
                <x-button variant="ghost" size="sm" x-on:click="$dispatch('open-fee-settings')" data-guide="settings" dusk="open-settings">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M2 4.5h7M12 4.5h2M2 11.5h2M7 11.5h7"/><circle cx="10.5" cy="4.5" r="1.5"/><circle cx="5.5" cy="11.5" r="1.5"/></svg>
                    {{ __('Settings') }}
                </x-button>
                {{-- One chart: no switcher row, so a new chart starts here. --}}
                @if ($canAddChart && count($charts) === 1)
                    <x-button variant="ghost" size="sm" x-on:click="$dispatch('open-fee-chart')" data-guide="new-chart" dusk="new-fee-chart">{{ __('+ New fee chart') }}</x-button>
                @endif
                <x-button variant="ghost" size="sm" x-on:click="window.print()" dusk="chart-print">{{ __('Print') }}</x-button>
                @php
                    $chartQuery = count($charts) > 1 && $current ? ['chart' => $current->id] : [];
                @endphp
                <x-row-actions
                    :label="__('Excel')"
                    dusk="chart-excel"
                    :actions="[
                        ['label' => __('Download template'), 'href' => route('fees.setup.import.template', $chartQuery), 'navigate' => false],
                        ($canEdit || $canAdd) && ! $closed ? ['label' => __('Fill from Excel'), 'href' => route('fees.setup.import', $chartQuery)] : null,
                    ]"
                />
            @endif
        </x-slot:actions>
    </x-page-header>

    {{-- Two tabs; at 360 the row scrolls inside itself rather than the page,
         and opens scrolled to the selected tab (only the row moves, never the page). --}}
    <div class="-mt-4 flex gap-6 overflow-x-auto overflow-y-hidden border-b border-line [scrollbar-width:none] [&::-webkit-scrollbar]:hidden" role="tablist" aria-label="{{ __('Fee setup') }}" data-print-hide
        x-data
        x-init="$nextTick(() => { const t = $el.querySelector('[aria-selected=true]'); if (t && $el.scrollWidth > $el.clientWidth) $el.scrollLeft = t.offsetLeft - $el.offsetLeft - ($el.clientWidth - t.offsetWidth) / 2; })"
    >
        @foreach ([$chart => __('Class fee chart'), $overview => __('Who pays what')] as $key => $label)
            <button
                type="button"
                role="tab"
                aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                wire:click="showTab('{{ $key }}')"
                dusk="tab-{{ $key }}"
                @class([
                    't-label -mb-px shrink-0 border-b-2 pb-2 text-sm whitespace-nowrap transition-colors',
                    'border-copper text-copper-text' => $tab === $key,
                    'border-transparent text-ink-muted hover:text-ink' => $tab !== $key,
                ])
            >{{ $label }}</button>
        @endforeach
    </div>

    {{-- The open tab's walk-through; its steps point into the tab's own
         component below. Nothing is drawn when there are no steps. --}}
    <x-guide :id="$guideId" :steps="$guide" />

    @if ($tab === $overview)
        <livewire:fees.fee-overview key="fee-overview" />
    @else

        @if (count($charts) > 1 && $current)
            {{-- ============================================ chart switcher
                 One button per fee chart, with its classes in short. They are
                 tabs, so fee-chart.js asks before leaving unsaved typing (it
                 guards every role="tab" outside the grid). The two actions sit
                 on their own row above; from sm up the chart buttons wrap onto
                 more lines however many charts there are, at 360 the row
                 scrolls inside itself. --}}
            <div class="-mt-4 flex flex-col gap-3" data-print-hide data-chart-switcher wire:key="chart-switcher">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="t-label text-xs text-ink-muted">{{ __('Fee charts') }} ({{ count($charts) }})</p>
                    @if ($canChangeCharts)
                        <div class="flex flex-wrap items-center gap-3">
                            <x-button variant="ghost" size="sm" x-on:click="$dispatch('open-fee-chart', { id: {{ $current->id }} })" data-guide="chart-settings" dusk="edit-fee-chart">
                                {{ __('Change :chart', ['chart' => $current->name]) }}
                            </x-button>
                            @if ($canAddChart)
                                <x-button variant="ghost" size="sm" x-on:click="$dispatch('open-fee-chart')" data-guide="new-chart" dusk="new-fee-chart">{{ __('+ New fee chart') }}</x-button>
                            @endif
                        </div>
                    @endif
                </div>
                <div
                    class="flex min-w-0 gap-2 overflow-x-auto overflow-y-hidden pb-1 [scrollbar-width:thin] sm:flex-wrap sm:overflow-visible sm:pb-0"
                    role="tablist"
                    aria-label="{{ __('Fee charts') }}"
                    data-guide="chart-switch"
                    x-data
                    x-init="$nextTick(() => { const t = $el.querySelector('[aria-selected=true]'); if (t && $el.scrollWidth > $el.clientWidth) $el.scrollLeft = t.offsetLeft - $el.offsetLeft - 16; })"
                >
                    @foreach ($charts as $item)
                        <button
                            type="button"
                            role="tab"
                            aria-selected="{{ $current->id === $item['id'] ? 'true' : 'false' }}"
                            wire:click="showChart({{ $item['id'] }})"
                            wire:key="chart-tab-{{ $item['id'] }}"
                            data-chart-tab="{{ $item['id'] }}"
                            dusk="chart-tab-{{ $item['id'] }}"
                            @class([
                                'flex min-w-36 shrink-0 flex-col items-start gap-0.5 border px-4 py-2 text-left transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-copper',
                                'border-copper bg-surface-tint text-copper-text' => $current->id === $item['id'],
                                'border-line text-ink-soft hover:border-line-strong hover:text-ink' => $current->id !== $item['id'],
                            ])
                        >
                            <span class="t-label text-sm whitespace-nowrap">{{ $item['name'] }}</span>
                            <span class="text-xs whitespace-nowrap text-ink-muted">{{ $item['classes'] }}</span>
                        </button>
                    @endforeach
                </div>
            </div>
        @endif

        {{-- Keyed on the chart: switching mounts it afresh for that chart. --}}
        <livewire:fees.class-fee-chart :chart-id="$current?->id" :key="'class-fee-chart-'.($current?->id ?? 0)" />
        <livewire:fees.picked-heads key="picked-heads" />

        {{-- The shortcuts' drawers: nothing on screen until opened. --}}
        <livewire:fees.fee-head-drawer key="fee-head-drawer" />
        <livewire:fees.instalment-drawer key="instalment-drawer" />
        <livewire:fees.fee-settings-drawer key="fee-settings-drawer" />
        <livewire:fees.fee-chart-drawer key="fee-chart-drawer" />
    @endif
</div>
