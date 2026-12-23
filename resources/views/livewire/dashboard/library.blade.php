{{--
    The library on the dashboard (LIBRARY_PLAN.md §10, L-16). $library comes
    from Livewire\Dashboard::library(), figures from LibraryDashboardService:

      none     no library yet - say so, and where it is set up
      compact  the admin's view of several libraries: one box each
      else     one library in full - figures, the month, due today, top five
--}}
@php
    $num = fn ($n) => number_format((int) $n);
@endphp

<section class="flex flex-col gap-6" aria-labelledby="library-heading" data-section="dashboard.library">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between sm:gap-4">
        <div class="flex flex-col gap-1">
            <h2 id="library-heading" class="t-title text-xl">{{ __('Library') }}</h2>
            @if (! ($library['none'] ?? false) && ! $library['compact'])
                <p class="t-overline text-ink-muted">{{ $library['name'] }}@if ($library['several']) · {{ __('change it on any library page') }}@endif</p>
            @endif
        </div>
        @if (! ($library['none'] ?? false) && ! $library['compact'] && $library['buttons'] !== [])
            <div class="flex flex-wrap gap-3" data-library-buttons>
                @foreach ($library['buttons'] as $button)
                    <x-button size="sm" :variant="$button['primary'] ? 'primary' : 'ghost'" :href="$button['href']" wire:navigate>{{ $button['label'] }}</x-button>
                @endforeach
            </div>
        @endif
    </div>

    @if ($library['none'] ?? false)
        <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body leading-6 text-ink-soft" role="status">
            {{ __('No library is set up for you yet.') }}
            @if ($library['setup'])
                <a href="{{ $library['setup'] }}" wire:navigate class="t-label ml-1 text-copper-text underline-offset-4 hover:underline">{{ __('Library setup') }} →</a>
            @else
                {{ __('The admin adds libraries and their librarians on Library setup.') }}
            @endif
        </p>
    @elseif ($library['compact'])
        {{-- Several libraries: a compact box each, the late figure in red with its words. --}}
        <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
            @foreach ($library['boxes'] as $box)
                @php $f = $box['figures']; @endphp
                <x-card :title="$box['name']" tone="raised" accent="stone" data-library-box>
                    @if ($box['list_href'])
                        <x-slot:action>
                            <x-button variant="ghost" size="sm" :href="$box['list_href']" wire:navigate>{{ __('Late books') }}</x-button>
                        </x-slot:action>
                    @endif
                    <dl class="grid grid-cols-2 gap-x-6 gap-y-4 sm:grid-cols-4">
                        <div class="flex flex-col gap-1">
                            <dt class="t-overline text-ink-muted">{{ __('Given today') }}</dt>
                            <dd class="t-num t-title text-2xl text-ink">{{ $num($f['issued_today']) }}</dd>
                        </div>
                        <div class="flex flex-col gap-1">
                            <dt class="t-overline text-ink-muted">{{ __('Returned today') }}</dt>
                            <dd class="t-num t-title text-2xl text-ink">{{ $num($f['returned_today']) }}</dd>
                        </div>
                        <div class="flex flex-col gap-1">
                            <dt class="t-overline text-ink-muted">{{ __('Given out now') }}</dt>
                            <dd class="t-num t-title text-2xl text-ink">{{ $num($f['out_now']) }}</dd>
                        </div>
                        <div class="flex flex-col gap-1" data-late>
                            <dt class="t-overline {{ $f['late'] > 0 ? 'text-error' : 'text-ink-muted' }}">{{ __('Very late (:days+ days)', ['days' => $f['alert_days']]) }}</dt>
                            <dd class="t-num t-title text-2xl {{ $f['late'] > 0 ? 'text-error' : 'text-ink' }}">
                                @if ($box['late_href'] && $f['late'] > 0)
                                    <a href="{{ $box['late_href'] }}" wire:navigate class="underline decoration-error underline-offset-4">{{ $num($f['late']) }}</a>
                                @else
                                    {{ $num($f['late']) }}
                                @endif
                            </dd>
                        </div>
                    </dl>
                    <p class="mt-5 border-t border-line-soft pt-4 text-sm text-ink-muted">
                        {{ __(':books books · :copies copies · :members members', ['books' => $num($f['books']), 'copies' => $num($f['copies']), 'members' => $num($f['members'])]) }}
                        @if ($f['past_due'] > $f['late'])
                            · {{ __(':count late', ['count' => $num($f['past_due'])]) }}
                        @endif
                    </p>
                </x-card>
            @endforeach
        </div>
    @else
        @php
            $f = $library['figures'];
            $tiles = [
                ['key' => 'issued', 'label' => __('Given today'), 'value' => $f['issued_today'], 'meta' => null],
                ['key' => 'returned', 'label' => __('Returned today'), 'value' => $f['returned_today'], 'meta' => null],
                ['key' => 'out', 'label' => __('Given out now'), 'value' => $f['out_now'], 'meta' => $f['past_due'] > 0 ? __(':count late', ['count' => $num($f['past_due'])]) : __('None late')],
                ['key' => 'late', 'label' => __('Very late (:days+ days)', ['days' => $f['alert_days']]), 'value' => $f['late'], 'meta' => $f['late'] > 0 ? __('Remind the parents') : __('Nothing that late')],
                ['key' => 'books', 'label' => __('Books'), 'value' => $f['books'], 'meta' => __(':count copies', ['count' => $num($f['copies'])])],
                ['key' => 'members', 'label' => __('Members'), 'value' => $f['members'], 'meta' => __(':students students · :staff staff', ['students' => $num($f['students']), 'staff' => $num($f['staff'])])],
            ];
        @endphp

        {{-- Today's figures. The late one is red only when there is something
             late, and always says so in words. --}}
        <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 xl:grid-cols-6">
            @foreach ($tiles as $tile)
                @php
                    $isLate = $tile['key'] === 'late' && $tile['value'] > 0;
                    $href = $tile['key'] === 'late' && $isLate ? $library['late_href'] : null;
                    $tag = $href ? 'a' : 'div';
                @endphp
                <{{ $tag }} @if ($href) href="{{ $href }}" wire:navigate @endif
                    data-tile="{{ $tile['key'] }}"
                    @class([
                        'u-lift @container flex flex-col gap-1 border border-line-soft border-t-[3px] bg-surface-raised p-4',
                        'border-t-error bg-error-fill' => $isLate,
                        'border-t-copper' => ! $isLate,
                    ])>
                    <span @class(['t-overline', 'text-error' => $isLate, 'text-ink-muted' => ! $isLate])>{{ $tile['label'] }}</span>
                    <span @class(['t-num t-figure leading-none font-medium', 'text-error' => $isLate, 'text-ink' => ! $isLate])>{{ $num($tile['value']) }}</span>
                    @if ($tile['meta'])
                        <span @class(['text-sm', 'text-error' => $isLate, 'text-ink-muted' => ! $isLate])>{{ $tile['meta'] }}@if ($href) →@endif</span>
                    @endif
                </{{ $tag }}>
            @endforeach
        </div>

        @php
            $days = $library['month'];
            $peak = max(1, collect($days)->max(fn ($d) => max($d['issued'], $d['returned'])));
            // A round top for the axis: 4, 8, 12 ... so the ticks are whole books.
            $top = (int) (ceil($peak / 4) * 4);
            $ticks = [$top, (int) ($top * 3 / 4), (int) ($top / 2), (int) ($top / 4), 0];
            $issuedMonth = collect($days)->sum('issued');
            $returnedMonth = collect($days)->sum('returned');
        @endphp

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            {{-- This month, day by day: books lent against books back. Two
                 series, so a legend; bars start at zero and grow in; each day
                 says its numbers on hover and in the table below. --}}
            <x-card :title="__('Given and returned, :month', ['month' => $library['month_label']])" tone="raised" accent="copper" class="lg:col-span-2" data-library-chart>
                <div class="-mt-2 flex flex-wrap items-center gap-x-6 gap-y-2 pb-5">
                    <span class="flex items-center gap-2 text-sm text-ink-soft"><span class="inline-block h-2.5 w-2.5 bg-copper" aria-hidden="true"></span>{{ __('Given') }} <span class="t-num font-medium text-ink">{{ $num($issuedMonth) }}</span></span>
                    <span class="flex items-center gap-2 text-sm text-ink-soft"><span class="inline-block h-2.5 w-2.5 bg-stone" aria-hidden="true"></span>{{ __('Returned') }} <span class="t-num font-medium text-ink">{{ $num($returnedMonth) }}</span></span>
                </div>

                @if ($issuedMonth === 0 && $returnedMonth === 0)
                    <div class="flex min-h-32 items-center border border-dashed border-line px-5 py-6">
                        <p class="text-sm text-ink-muted">{{ __('No book has been given or returned this month yet.') }}</p>
                    </div>
                @else
                    {{-- A month of days needs its width: on a phone the chart
                         scrolls inside its own box, the page never does. --}}
                    <div class="-mx-2 overflow-x-auto px-2 pt-3 lg:overflow-visible">
                        <div class="grid min-w-[36rem] grid-cols-[2rem_1fr] gap-x-2 lg:min-w-0">
                            <div class="relative h-48" aria-hidden="true">
                                @foreach ($ticks as $i => $tick)
                                    <span class="t-num absolute right-0 -translate-y-1/2 text-sm text-ink-muted" style="top: {{ $i * 25 }}%">{{ $tick }}</span>
                                @endforeach
                            </div>
                            <div class="relative h-48">
                                @foreach ($ticks as $i => $tick)
                                    <span @class(['absolute inset-x-0 h-px', 'bg-line' => $tick === 0, 'bg-line-soft' => $tick !== 0]) style="top: {{ $i * 25 }}%" aria-hidden="true"></span>
                                @endforeach
                                <div class="absolute inset-0 flex items-end justify-around gap-px">
                                    @foreach ($days as $d)
                                        <div tabindex="0" class="group relative flex h-full flex-1 items-end justify-center gap-px outline-none"
                                            aria-label="{{ \Illuminate\Support\Carbon::parse($d['date'])->translatedFormat('j M') }}: {{ __(':issued given, :returned returned', ['issued' => $d['issued'], 'returned' => $d['returned']]) }}">
                                            <span class="u-grow-y w-[40%] max-w-3 bg-copper group-hover:bg-copper-deep" style="height: {{ round($d['issued'] / $top * 100, 2) }}%; --i: {{ $loop->index }}"></span>
                                            <span class="u-grow-y w-[40%] max-w-3 bg-stone" style="height: {{ round($d['returned'] / $top * 100, 2) }}%; --i: {{ $loop->index }}"></span>
                                            <span class="u-tip absolute left-1/2 z-10 flex flex-col items-start bg-surface-dark px-3 py-2 whitespace-nowrap" style="bottom: calc({{ round(max($d['issued'], $d['returned']) / $top * 100, 2) }}% + 8px)" aria-hidden="true">
                                                <span class="text-sm text-on-dark-muted">{{ \Illuminate\Support\Carbon::parse($d['date'])->translatedFormat('D, j M') }}</span>
                                                <span class="t-num text-sm text-on-dark">{{ __('Given') }} {{ $d['issued'] }} · {{ __('Returned') }} {{ $d['returned'] }}</span>
                                            </span>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                            <div></div>
                            <div class="flex justify-around gap-px pt-2" aria-hidden="true">
                                @foreach ($days as $d)
                                    {{-- Every day's number would crowd; the 1st and every fifth. --}}
                                    <span class="t-num flex-1 text-center text-sm text-ink-muted">{{ $d['day'] === 1 || $d['day'] % 5 === 0 ? $d['day'] : '' }}</span>
                                @endforeach
                            </div>
                        </div>
                    </div>

                    <details class="mt-6 border-t border-line-soft pt-4">
                        <summary class="t-label cursor-pointer text-ink-muted transition-colors hover:text-copper-text">{{ __('Show as table') }}</summary>
                        <div class="max-h-72 overflow-auto pt-4">
                            <table class="w-full text-body">
                                <thead>
                                    <tr class="bg-surface-tint text-left">
                                        <th class="t-overline px-4 py-2 font-medium text-ink-muted">{{ __('Day') }}</th>
                                        <th class="t-overline px-4 py-2 text-right font-medium text-ink-muted">{{ __('Given') }}</th>
                                        <th class="t-overline px-4 py-2 text-right font-medium text-ink-muted">{{ __('Returned') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($days as $d)
                                        <tr class="border-b border-line-soft last:border-0">
                                            <td class="t-num px-4 py-1.5 text-ink">{{ \Illuminate\Support\Carbon::parse($d['date'])->format('d/m/Y') }}</td>
                                            <td class="t-num px-4 py-1.5 text-right text-ink-soft">{{ $d['issued'] }}</td>
                                            <td class="t-num px-4 py-1.5 text-right text-ink-soft">{{ $d['returned'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </details>
                @endif
            </x-card>

            <x-card :title="__('To be returned today')" tone="raised" accent="amber" data-library-due>
                @if ($library['due_count'] > 0)
                    <x-slot:action>
                        <span class="t-overline bg-surface-tint px-2 py-1 text-copper-text">{{ $num($library['due_count']) }}</span>
                    </x-slot:action>
                @endif
                <ul class="-mx-6 flex flex-col">
                    @forelse ($library['due'] as $row)
                        <li class="flex flex-col border-t border-line-soft px-6 py-3 first:border-t-0">
                            <span class="truncate text-body font-medium text-ink">{{ $row['book'] }}</span>
                            <span class="truncate text-sm text-ink-muted">{{ $row['name'] }}@if ($row['class']) · {{ $row['class'] }}@endif @if ($row['accession_no']) · <span class="t-num">{{ $row['accession_no'] }}</span>@endif</span>
                        </li>
                    @empty
                        <li class="px-6 py-3 text-sm text-ink-muted">{{ __('No book needs to come back today.') }}</li>
                    @endforelse
                </ul>
                @if ($library['due_count'] > count($library['due']))
                    <p class="mt-3 text-sm text-ink-muted">{{ __('and :count more', ['count' => $num($library['due_count'] - count($library['due']))]) }}</p>
                @endif
            </x-card>
        </div>

        {{-- The top five, as labelled bars against the first - one series each, so no legend. --}}
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            @foreach ([
                ['title' => __('Most read books, this session'), 'rows' => $library['top_books'], 'label' => 'title', 'empty' => __('No book has been given this session yet.'), 'key' => 'books'],
                ['title' => __('Classes that read most, this session'), 'rows' => $library['top_classes'], 'label' => 'class', 'empty' => __('No student has borrowed a book this session yet.'), 'key' => 'classes'],
            ] as $list)
                @php $first = max(1, $list['rows'][0]['count'] ?? 1); @endphp
                <x-card :title="$list['title']" tone="raised" accent="stone" data-library-top="{{ $list['key'] }}">
                    @if ($list['rows'] === [])
                        <p class="text-sm text-ink-muted">{{ $list['empty'] }}</p>
                    @else
                        <ol class="flex flex-col gap-4">
                            @foreach ($list['rows'] as $row)
                                <li class="flex flex-col gap-1.5">
                                    <div class="flex items-baseline justify-between gap-3">
                                        <span class="min-w-0 truncate text-body text-ink"><span class="t-num mr-2 text-ink-muted">{{ $loop->iteration }}</span>{{ $row[$list['label']] }}</span>
                                        <span class="t-num shrink-0 text-sm font-medium text-ink">{{ trans_choice('{1}Given 1 time|[2,*]Given :count times', $row['count'], ['count' => $num($row['count'])]) }}</span>
                                    </div>
                                    <div class="h-1.5 w-full bg-surface-sunk" role="presentation">
                                        <div class="u-grow-x h-full bg-copper" style="width: {{ round($row['count'] / $first * 100) }}%; --i: {{ $loop->index }}"></div>
                                    </div>
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </x-card>
            @endforeach
        </div>
    @endif
</section>
