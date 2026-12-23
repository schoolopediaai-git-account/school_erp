<div class="flex flex-col gap-8">
    <x-page-header
        :title="$readOnly ? __('Late library books') : __('Late books')"
        :subtitle="$readOnly
            ? __('Library books your class has not brought back on time. You can only look here; the librarian reminds the parents. Yellow means late. Red means :days days late or more.', ['days' => $alertDays])
            : __('Books that did not come back by their return date. See who has each book, and phone them. Yellow means late. Red means :days days late or more.', ['days' => $alertDays])"
    >
        <x-slot:actions>
            @if (! $readOnly)
                <livewire:library.library-switcher />
            @elseif (count($readLibraries) > 1)
                {{-- A class teacher whose classes are in two libraries: only those two. --}}
                <x-form.select name="readLibraryId" :label="__('Library')" :options="$readLibraries" keyed class="w-48" wire:model.live="readLibraryId" />
            @endif
            @if ($library)
                <x-button variant="ghost" wire:click="export" wire:loading.attr="disabled" wire:target="export">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                    <span wire:loading.remove wire:target="export">{{ __('Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="printList" wire:loading.attr="disabled" wire:target="printList">
                    <span wire:loading.remove wire:target="printList">{{ __('Print') }}</span>
                    <span wire:loading wire:target="printList">{{ __('Preparing…') }}</span>
                </x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if (! $library)
        <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10" role="status">
            @if ($readOnly && $ownSections === 0)
                <p class="t-overline text-ink-muted">{{ __('No class of your own') }}</p>
                <p class="text-body leading-6 text-ink-soft">{{ __('This page shows the late library books of your own class. You are not the class teacher of any section this year. The admin can make you a class teacher on the Class teachers page.') }}</p>
            @elseif ($readOnly)
                <p class="t-overline text-ink-muted">{{ __('No library yet') }}</p>
                <p class="text-body leading-6 text-ink-soft">{{ __('Your class is not part of any library yet. The admin can add your class to a library on the Library setup page.') }}</p>
            @else
                <p class="t-overline text-ink-muted">{{ __('No library yet') }}</p>
                <p class="text-body leading-6 text-ink-soft">{{ __('There is no library for you yet. The admin can add a library and its librarian on the Library setup page.') }}</p>
            @endif
        </div>
    @else
    <x-card tone="raised" accent="copper" :lift="false">
        {{-- Filters, every one in the URL so the list can be bookmarked. --}}
        <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 lg:flex-row lg:items-end lg:gap-6">
            <div class="lg:max-w-xs lg:flex-1">
                <x-form.field
                    name="search"
                    :label="__('Search')"
                    :placeholder="__('Name, admission no or book')"
                    wire:model.live.debounce.300ms="search"
                />
            </div>

            <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 sm:gap-6 lg:w-auto">
                <x-form.select
                    name="class"
                    :label="__('Class')"
                    :options="$classes"
                    keyed
                    :placeholder="__('All classes')"
                    class="lg:w-40"
                    wire:model.live="class"
                />

                <x-form.select
                    name="section"
                    :label="__('Section')"
                    :options="$sections"
                    keyed
                    :placeholder="$class ? __('All sections') : __('Pick a class first')"
                    :disabled="! $class"
                    class="lg:w-36"
                    wire:model.live="section"
                />

                <x-form.select
                    name="band"
                    :label="__('Show')"
                    :options="['past' => __('All late books'), 'alert' => __('Very late (:days+ days)', ['days' => $alertDays])]"
                    keyed
                    class="col-span-2 sm:col-span-1 lg:w-48"
                    wire:model.live="band"
                />
            </div>

            <div class="flex items-center gap-4 lg:ml-auto lg:pb-1">
                <p class="t-overline text-ink-muted" wire:loading.remove wire:target="search,class,section,band">
                    {{ trans_choice('{0}No late books|{1}1 late book|[2,*]:count late books', $issues->total(), ['count' => $issues->total()]) }}
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="search,class,section,band">{{ __('Searching…') }}</p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                @endif
            </div>
        </div>

        @if ($issues->isEmpty())
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10" data-empty>
                <p class="t-overline text-ink-muted">{{ __('No late books') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    @if ($this->hasFilters())
                        {{ __('No late book matches what you picked. Press Clear to see every late book in :library.', ['library' => $library->name]) }}
                    @elseif ($readOnly)
                        {{ __('Nobody in your class has a late book from :library. Good news!', ['library' => $library->name]) }}
                    @else
                        {{ __('No book from :library is late. Every book is back, or its return date has not come yet.', ['library' => $library->name]) }}
                    @endif
                </p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @endif
            </div>
        @else
            @if ($canRemind)
                {{-- Reminders: the ticked rows, or every book the filters leave. --}}
                <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <p class="text-sm text-ink-muted">
                        @if (count($selected) > 0)
                            {{ trans_choice('{1}1 book ticked|[2,*]:count books ticked', count($selected), ['count' => count($selected)]) }}
                        @else
                            {{ __('Tick the books whose parents you want to remind, or remind the parents of everyone on this list.') }}
                        @endif
                    </p>
                    <div class="flex flex-wrap gap-3">
                        @if (count($selected) > 0)
                            <x-button size="sm" wire:click="askRemind('selected')">{{ __('Remind parents of ticked books') }}</x-button>
                        @endif
                        <x-button size="sm" variant="ghost" wire:click="askRemind('all')">
                            {{ trans_choice('{1}Remind the parent (1 book)|[2,*]Remind parents of all :count', $issues->total(), ['count' => $issues->total()]) }}
                        </x-button>
                    </div>
                </div>
            @endif

            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $issues->hasPages()])>
                @php $pageIds = collect($rows)->pluck('id')->all(); @endphp
                <table class="w-full min-w-[48rem] border-collapse text-body" data-stack data-pin="{{ $canRemind ? 2 : 1 }}" @if ($canRemind) style="--pin-offset: 3rem" @endif>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            @if ($canRemind)
                                <th class="w-12 py-3 pl-6">
                                    <input type="checkbox" class="h-4 w-4 accent-copper"
                                        aria-label="{{ __('Tick every book on this page') }}"
                                        @checked($pageIds !== [] && array_diff($pageIds, array_map('intval', $selected)) === [])
                                        wire:click="togglePage([{{ implode(',', $pageIds) }}])">
                                </th>
                            @endif
                            <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted">{{ $phoneHidden ? __('Student or staff') : __('Student or staff · phone') }}</th>
                            <th class="t-overline px-3 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Class') }}</th>
                            <th class="t-overline px-3 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Book') }}</th>
                            <th class="t-overline px-3 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Return by') }}</th>
                            <th class="t-overline px-3 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Days late') }}</th>
                            @if ($canRemind)
                                <th class="px-4 py-3"><span class="sr-only">{{ __('Actions') }}</span></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr wire:key="late-{{ $row['id'] }}" @class(['u-row border-b border-line-soft last:border-0', 'bg-surface-tint' => in_array($row['id'], array_map('intval', $selected), true)])>
                                @if ($canRemind)
                                    <td class="w-12 py-3 pl-6" data-label="{{ __('Tick') }}">
                                        <input type="checkbox" class="h-4 w-4 accent-copper" value="{{ $row['id'] }}" wire:model.live="selected"
                                            aria-label="{{ __('Tick :book with :name', ['book' => $row['book'], 'name' => $row['name']]) }}">
                                    </td>
                                @endif
                                <td class="px-4 py-3" data-cell="identity">
                                    <span class="block font-medium whitespace-nowrap text-ink">{{ $row['name'] }} <x-rte-badge :rte="(bool) ($row['rte'] ?? false)" class="ml-1" /></span>
                                    <span class="t-num block text-sm text-ink-muted">{{ $row['member_id'] ?? '—' }}</span>
                                    {{-- The number to ring sits under the name it belongs to. --}}
                                    @if ($phoneHidden)
                                    @elseif ($row['phone'])
                                        <a href="tel:+91{{ $row['phone'] }}" class="t-num mt-0.5 inline-block text-sm whitespace-nowrap text-ink underline decoration-line-strong underline-offset-4 hover:decoration-copper" data-phone>+91 {{ $row['phone'] }}</a>
                                    @else
                                        <span class="mt-0.5 block text-sm text-ink-muted">{{ __('No phone on record') }}</span>
                                    @endif
                                </td>
                                <td class="px-3 py-3 whitespace-nowrap text-ink" data-label="{{ __('Class') }}">{{ $row['class'] ?? '—' }}</td>
                                <td class="min-w-48 px-3 py-3 text-ink" data-label="{{ __('Book') }}">
                                    <span class="block">
                                        {{ $row['book'] }}
                                        <span class="t-num block text-sm text-ink-muted">{{ $row['accession_no'] }}</span>
                                    </span>
                                </td>
                                <td class="t-num px-3 py-3 whitespace-nowrap text-ink" data-label="{{ __('Return by') }}">
                                    <span class="block">
                                        {{ $row['due_on'] }}
                                        <span class="block text-sm text-ink-muted">{{ __('Given :date', ['date' => $row['issued_on']]) }}</span>
                                    </span>
                                </td>
                                <td class="px-3 py-3 whitespace-nowrap" data-label="{{ __('Days late') }}">
                                    {{-- The colour always travels with its words. --}}
                                    <span data-band="{{ $row['band'] }}" @class([
                                        't-overline inline-flex flex-col items-start px-2 py-1',
                                        'bg-error-fill text-error' => $row['band'] === 'alert',
                                        'bg-warning-fill text-warning' => $row['band'] !== 'alert',
                                    ])>
                                        <span class="t-num">{{ trans_choice('{1}1 day|[2,*]:count days', $row['days'], ['count' => $row['days']]) }}</span>
                                        <span>{{ $row['band_label'] }}</span>
                                    </span>
                                </td>
                                @if ($canRemind)
                                    <td class="px-4 py-3" data-cell="actions">
                                        <div class="flex items-center justify-end">
                                            <x-button variant="ghost" size="sm" wire:click="askRemind('one', {{ $row['id'] }})">{{ __('Remind the parent') }}</x-button>
                                        </div>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($issues->hasPages())
                <div class="mt-6 border-t border-line-soft pt-5">{{ $issues->links() }}</div>
            @endif
        @endif
    </x-card>
    @endif

    @if ($remindMode)
        {{-- The app's own dialog, naming what will happen. --}}
        <x-confirm
            :title="trans_choice('{1}Remind the parent about 1 book?|[2,*]Remind the parents about :count books?', $remindCount, ['count' => $remindCount])"
            :body="__('The parent gets a message in the app and in the bell. If a staff member has the book, they get the message themselves. Nobody is reminded twice for the same book on the same day.')"
            :confirm="__('Yes, remind')"
            action="remind"
            cancel="cancelRemind"
            variant="primary"
        />
    @endif
</div>
