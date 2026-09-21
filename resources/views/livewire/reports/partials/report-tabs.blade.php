{{-- Which report. Buttons, not links: the report is state on this screen
     (and in the URL), not a page of its own. Needs $reportTabs and $report;
     a tab's label can be [long, short], the short one for a phone so four
     tabs fit without scrolling. --}}
<nav class="-mb-px flex overflow-x-auto border-b border-line [scrollbar-width:none]" aria-label="{{ __('Report') }}">
    @foreach ($reportTabs as $key => $tabLabel)
        @php [$long, $short] = is_array($tabLabel) ? $tabLabel : [$tabLabel, $tabLabel]; @endphp
        <button
            type="button"
            wire:click="show('{{ $key }}')"
            aria-pressed="{{ $report === $key ? 'true' : 'false' }}"
            @class([
                't-label u-sheen u-sheen-light shrink-0 border-b-[3px] px-3 py-3 whitespace-nowrap transition-colors duration-200 sm:px-4',
                'border-b-copper text-ink' => $report === $key,
                'border-b-transparent text-ink-muted hover:bg-surface-tint hover:text-ink' => $report !== $key,
            ])
        ><span class="sm:hidden">{{ $short }}</span><span class="hidden sm:inline">{{ $long }}</span></button>
    @endforeach
</nav>
