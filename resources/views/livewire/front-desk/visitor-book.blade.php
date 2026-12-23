{{--
 | The visitor book (front-desk-module.md §5; M23-30, M23-31).
 |
 | Top: Visitor in, Print today's register, Show me how. Then the tabs -
 | Inside now, Today, All, each with its count - the search and filters,
 | and the list (one card per visitor on a phone). Visitor in and Edit open
 | the drawer; Remove asks first, in the app's own dialog.
--}}
<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Visitor book')"
        :subtitle="__('Everyone who comes to the gate or the front desk. Write them in, mark them out when they leave, and print the day’s register.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" :href="route('frontdesk.visitors.print', $tab === 'all' && $date !== '' ? ['date' => $date] : [])" target="_blank" data-guide="visitor-print" dusk="visitor-print">
                {{ $tab === 'all' && $date !== '' && $date !== $today ? __('Print this day’s register') : __('Print today’s register') }}
            </x-button>
            @if ($canAdd)
                <x-button wire:click="start" wire:loading.attr="disabled" wire:target="start" data-guide="visitor-in" dusk="visitor-in">{{ __('Visitor in') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-guide id="visitor-book" :steps="$guide" />

    {{-- Tabs: the count is always beside the word. --}}
    <nav class="-mb-4 flex gap-1 overflow-x-auto border-b border-line" aria-label="{{ __('Visitors') }}" data-guide="visitor-tabs">
        @foreach (['inside' => __('Inside now'), 'today' => __('Today'), 'all' => __('All')] as $key => $label)
            <button
                type="button"
                wire:click="showTab('{{ $key }}')"
                @class([
                    't-label shrink-0 border-b-[3px] px-4 py-3 text-sm transition-colors',
                    'border-b-copper text-ink' => $tab === $key,
                    'border-b-transparent text-ink-muted hover:text-ink' => $tab !== $key,
                ])
                @if ($tab === $key) aria-current="page" @endif
                dusk="visitor-tab-{{ $key }}"
            >
                {{ $label }} <span class="t-num text-ink-muted">{{ $counts[$key] ?? 0 }}</span>
            </button>
        @endforeach
    </nav>

    @include('livewire.front-desk.visitor-book.list')

    @if ($showForm)
        @include('livewire.front-desk.visitor-book.form')
    @endif

    @if ($removing)
        <x-confirm
            :title="__('Remove this visit?')"
            :body="__('The visit of :name on :date at :time will be removed from the visitor book. The record is kept, not erased.', [
                'name' => $removing->name,
                'date' => $removing->visited_on->format('d/m/Y'),
                'time' => $removing->inLabel(),
            ])"
            :confirm="__('Remove visit')"
            action="remove"
            cancel="cancelRemove"
        />
    @endif
</div>
