@php
    // A period's cell, whichever way the routine is being read.
    $cell = function ($entry) use ($mode) {
        if ($entry === null) {
            return null;
        }

        return $mode === 'teacher'
            ? ['top' => $entry->sectionLabel(), 'mid' => $entry->subject?->label(), 'low' => $entry->room?->name, 'tag' => $entry->subject]
            : ['top' => $entry->subject?->name, 'mid' => $entry->staff?->fullName(), 'low' => $entry->room?->name, 'tag' => $entry->subject];
    };
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Timetable')"
        :subtitle="__('The timetable in use: one class\'s week, or one teacher\'s. The system makes it, and it starts on the date you pick.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" :href="route('timetable.generate')" wire:navigate data-guide="generate">{{ __('Make timetable') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="timetable" :steps="$guide" />

    @if (! $timetable)
        <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
            <p class="t-overline text-ink-muted">{{ __('No timetable yet') }}</p>
            <p class="text-body leading-6 text-ink-soft">{{ __('Set the periods and teachers for each class, then let the generator build one.') }}</p>
            <div class="flex flex-wrap gap-2 pt-1">
                <x-button :href="route('timetable.generate')" wire:navigate>{{ __('Make the timetable') }}</x-button>
                <x-button variant="ghost" :href="route('timetable.setup')" wire:navigate data-guide="setup-link">{{ __('Timetable setup') }}</x-button>
            </div>
        </div>
    @else
        {{-- What to show. --}}
        <section class="u-hover-shadow flex flex-col gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-3 sm:p-5" aria-label="{{ __('What to show') }}">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:gap-6">
                <div class="grid grid-cols-2 border border-line-strong sm:w-64" role="group" aria-label="{{ __('Read by') }}" data-guide="read-by">
                    @foreach (['class' => __('Class'), 'teacher' => __('Teacher')] as $key => $label)
                        <button type="button" wire:click="setMode('{{ $key }}')" aria-pressed="{{ $mode === $key ? 'true' : 'false' }}"
                            @class([
                                't-label h-11 transition-colors duration-200',
                                'bg-copper text-ink-invert' => $mode === $key,
                                'text-ink-muted hover:bg-surface-tint hover:text-ink' => $mode !== $key,
                            ])>{{ $label }}</button>
                    @endforeach
                </div>

                <div @class(['w-full', 'lg:w-72' => $mode === 'teacher', 'lg:w-[26rem]' => $mode !== 'teacher']) wire:key="pick-{{ $mode }}-{{ $for }}" data-guide="pick">
                    @if ($mode === 'teacher')
                        <x-form.select name="for" :label="__('Teacher')" :options="$teachers" keyed wire:model.live="for" />
                    @else
                        <x-form.class-section property="for" :options="$sections" :value="$for" />
                    @endif
                </div>

                <div class="flex flex-col gap-1 lg:ml-auto lg:text-right">
                    <p class="t-overline text-ink-muted">
                        {{ $timetable->statusLabel() }}
                        @if ($timetable->effective_from)
                            · {{ __('from :date', ['date' => $timetable->effective_from->format('d/m/Y')]) }}
                        @endif
                    </p>
                    <p class="text-body font-medium text-ink">{{ $timetable->name }}</p>
                    @if ($versions->count() > 1)
                        <div class="w-48 lg:ml-auto" data-guide="version">
                            <x-form.select
                                name="timetableId"
                                :label="__('Version')"
                                :options="$versions->mapWithKeys(fn ($version) => [
                                    $version->id => $version->statusLabel().' · '.($version->effective_from?->format('d/m/y') ?? $version->created_at->format('d/m/y')),
                                ])->all()"
                                keyed
                                required
                                wire:model.live="timetableId"
                            />
                        </div>
                    @endif
                </div>
            </div>
        </section>

        @php
            $title = $mode === 'teacher'
                ? ($staff?->fullName() ?? __('Nobody'))
                : (($class?->name ?? '').($section ? ' · '.$section->name : ''));
            $placed = collect($grid)->flatten()->count();
        @endphp

        {{-- A white card with a coloured top rule, like every section of the
             page. Amber: the chooser above is copper. --}}
        <x-card :title="$title" tone="raised" accent="amber" data-guide="week">
            <x-slot:action>
                <p class="t-num text-sm text-ink-muted">{{ trans_choice('{0}No periods|{1}1 period a week|[2,*]:count periods a week', $placed, ['count' => $placed]) }}</p>
            </x-slot:action>

        @if ($placed === 0)
            <div class="border-l-[3px] border-l-warning bg-warning-fill px-5 py-4 text-body text-warning">
                {{ $mode === 'teacher' ? __('This teacher has no periods in this routine.') : __('This section has no periods in this routine.') }}
            </div>
        @else
            {{-- Phone: one day at a time, as a list. --}}
            <section class="flex flex-col gap-3 lg:hidden" aria-label="{{ __('Day') }}">
                <div class="grid grid-flow-col gap-1.5" role="group" aria-label="{{ __('Day') }}">
                    @foreach ($days as $number => $info)
                        <button type="button" wire:click="$set('day', {{ $number }})" aria-pressed="{{ $day === $number ? 'true' : 'false' }}"
                            @class([
                                't-label h-10 border text-sm transition-colors duration-200',
                                'border-copper bg-copper text-ink-invert' => $day === $number,
                                'border-line-strong text-ink hover:bg-surface-tint' => $day !== $number,
                            ])>{{ $info['name'] }}</button>
                    @endforeach
                </div>

                <ol class="flex flex-col border-t border-line-soft">
                    @foreach ($rows as $row)
                        @php
                            $entry = $row->kind === 'PERIOD' ? ($grid[$day][$row->period_no] ?? null) : null;
                            $content = $cell($entry);
                            $beyond = $row->kind === 'PERIOD' && $row->period_no > ($days[$day]['periods'] ?? 0);
                        @endphp
                        @continue($beyond)
                        <li @class([
                            'flex items-stretch gap-3 border-b border-line-soft',
                            'bg-surface-alt' => $row->kind !== 'PERIOD',
                        ])>
                            <span class="flex w-20 shrink-0 flex-col justify-center bg-surface-sunk px-2 py-3">
                                <span class="t-overline text-sm text-ink-muted">{{ $row->kind === 'PERIOD' ? __('P:n', ['n' => $row->period_no]) : ($row->label ?: __('Break')) }}</span>
                                <span class="t-num text-sm text-ink-soft">{{ $row->startLabel() }}</span>
                            </span>
                            <span class="flex min-w-0 flex-1 flex-col justify-center py-3 pr-3">
                                @if ($row->kind !== 'PERIOD')
                                    <span class="text-sm text-ink-muted">{{ $row->label ?: __('Break') }}</span>
                                @elseif ($content)
                                    <span class="truncate text-body font-medium text-ink">{{ $content['top'] }}</span>
                                                @if ($mode !== 'teacher')<x-subject-tag :subject="$content['tag']" class="truncate" />@endif
                                    <span class="truncate text-sm text-ink-soft">{{ $content['mid'] }}@if ($content['low']) · {{ $content['low'] }}@endif</span>
                                                @if ($mode === 'teacher')<x-subject-tag :subject="$content['tag']" class="truncate" />@endif
                                @else
                                    <span class="text-sm text-ink-muted">{{ __('Free') }}</span>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ol>
            </section>

            {{-- Wider: the whole week. --}}
            <section class="-mx-6 hidden overflow-x-auto lg:block" aria-label="{{ __('The week') }}">
                <table class="w-full border-collapse text-sm">
                    <thead>
                        <tr class="bg-surface-sunk">
                            <th class="t-overline sticky left-0 z-10 w-28 bg-surface-sunk px-6 py-3 text-left font-medium text-ink-muted">{{ __('Period') }}</th>
                            @foreach ($days as $number => $info)
                                <th class="t-overline min-w-40 px-3 py-3 text-left font-medium text-ink last:pr-6">{{ $info['long'] }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @if ($row->kind !== 'PERIOD')
                                <tr class="bg-surface-alt">
                                    <th scope="row" class="sticky left-0 z-10 bg-surface-alt px-6 py-1.5 text-left">
                                        <span class="t-overline text-sm text-ink-muted">{{ $row->label ?: __('Break') }}</span>
                                    </th>
                                    <td colspan="{{ count($days) }}" class="px-3 py-1.5 pr-6">
                                        <span class="t-num text-sm text-ink-muted">{{ $row->startLabel() }} – {{ $row->endLabel() }}</span>
                                    </td>
                                </tr>
                                @continue
                            @endif

                            <tr class="u-row border-b border-line-soft last:border-0">
                                <th scope="row" class="sticky left-0 z-10 bg-surface-raised px-6 py-2 text-left font-normal">
                                    <span class="t-num block text-body font-medium text-ink">{{ $row->period_no }}</span>
                                    <span class="t-num block text-sm text-ink-muted">{{ $row->startLabel() }}</span>
                                </th>
                                @foreach ($days as $number => $info)
                                    @php
                                        $entry = $grid[$number][$row->period_no] ?? null;
                                        $content = $cell($entry);
                                        $closed = $row->period_no > $info['periods'];
                                    @endphp
                                    <td @class(['px-2 py-1.5 align-top last:pr-6', 'bg-line-soft' => $closed])>
                                        @if ($closed)
                                            <span class="t-overline text-sm text-ink-muted">{{ __('No period') }}</span>
                                        @elseif ($content)
                                            <span @class([
                                                'flex flex-col gap-0.5 border-l-[3px] px-2 py-1.5',
                                                'border-l-copper bg-surface-tint' => ! $entry->is_double,
                                                'border-l-amber bg-amber-fill' => $entry->is_double,
                                            ])>
                                                <span class="truncate text-sm font-medium text-ink">{{ $content['top'] }}</span>
                                                @if ($mode !== 'teacher')<x-subject-tag :subject="$content['tag']" class="truncate" />@endif
                                                <span class="truncate text-sm text-ink-soft">{{ $content['mid'] }}</span>
                                                @if ($mode === 'teacher')<x-subject-tag :subject="$content['tag']" class="truncate" />@endif
                                                @if ($content['low'])
                                                    <span class="truncate text-sm text-ink-muted">{{ $content['low'] }}</span>
                                                @endif
                                            </span>
                                        @else
                                            <span class="block px-2 py-1.5 text-sm text-ink-muted">{{ __('Free') }}</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>

            <p class="mt-4 border-t border-line-soft pt-4 text-sm text-ink-muted lg:mt-0">{{ __('A period with an amber edge is half of a double.') }}</p>
        @endif
        </x-card>
    @endif
</div>
