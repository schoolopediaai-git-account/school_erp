{{--
 | Reports -> Game report (smart-class-games-plan.md 7 Q6, 8, 9.4).
 |
 | Pick a class (and a section): each student on this session's roll, how
 | many times they played between the two dates, their best and last score,
 | best stars and when they last played - or "Not played". A student clicked
 | opens their whole history in the drawer, newest first. A removed game
 | keeps its plays and says "(removed)". Times are IST.
--}}
@php
    use App\Services\SmartClass\GameReport as Report;

    $playedCount = collect($stats)->filter(fn ($s) => $s['plays'] > 0)->count();
    $totalPlays = collect($stats)->sum('plays');
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Game report')"
        :subtitle="__('How each student of a class played the games on the app: how many times, their best and last score, and when they last played. Click a student to see every play.')"
    >
        @if ($class !== null && $students->isNotEmpty())
            <x-slot:actions>
                <x-button wire:click="export" variant="ghost" size="sm" wire:loading.attr="disabled" wire:target="export">
                    <span wire:loading.remove wire:target="export">{{ __('Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    {{-- ----------------------------------------------------------- filters --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-wrap items-end gap-4">
            <div class="w-full sm:w-44">
                <x-form.select name="class" :label="__('Class')" wire:model.live="class"
                    :options="$classes" :keyed="true" :placeholder="__('Pick a class')" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select name="section" :label="__('Section')" wire:model.live="section"
                    :options="$sections" :keyed="true" wire:key="game-section-{{ $class }}"
                    :placeholder="$class ? __('All sections') : __('Pick a class first')"
                    :disabled="! $class" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select name="game" :label="__('Game')" wire:model.live="game"
                    :options="$games" :keyed="true" :placeholder="__('Any game')" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.date name="from" :label="__('From')" :value="$from" range="any" required wire:model.live="from" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.date name="to" :label="__('To')" :value="$to" range="any" required wire:model.live="to" />
            </div>
        </div>

        <div class="mt-5 flex flex-wrap items-center justify-between gap-4 border-t border-line-soft pt-4">
            <p class="t-overline text-ink-muted" wire:loading.remove wire:target="class,section,game,from,to">
                @if ($class === null)
                    {{ __('Pick a class to see its students') }}
                @else
                    {{ trans_choice('{0}No student played|{1}1 student played|[2,*]:count students played', $playedCount, ['count' => number_format($playedCount)]) }}
                    &middot; {{ trans_choice('{0}no plays|{1}1 play|[2,*]:count plays', $totalPlays, ['count' => number_format($totalPlays)]) }}
                @endif
            </p>
            <p class="t-overline text-ink-muted" wire:loading wire:target="class,section,game,from,to">{{ __('Loading…') }}</p>
            <x-button wire:click="clearFilters" variant="ghost" size="sm">{{ __('Clear filters') }}</x-button>
        </div>
    </x-card>

    {{-- -------------------------------------------------------------- table --}}
    <x-card :title="__('Students')" tone="raised" accent="copper" :lift="false">
        <div wire:loading.class="opacity-60" wire:target="class,section,game,from,to">
            @if ($class === null)
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                    <p class="t-overline text-ink-muted">{{ __('Pick a class') }}</p>
                    <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('Choose a class above (and a section if you like) to see how its students played.') }}</p>
                </div>
            @elseif ($students->isEmpty())
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                    <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                    <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No student is on this class’s roll this session. Pick another class or section.') }}</p>
                </div>
            @else
                <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                    <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Student') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Roll no') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Plays') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Best score') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Last score') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Best stars') }}</th>
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Last played') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($students as $enrollment)
                                @php
                                    $s = $stats[(int) $enrollment->student_id] ?? ['plays' => 0, 'best' => null, 'last' => null, 'stars' => null, 'last_played' => null];
                                    $played = $s['plays'] > 0;
                                @endphp
                                <tr wire:key="game-row-{{ $enrollment->student_id }}" @class(['u-row border-b border-line-soft last:border-0', 'bg-surface-sunk' => $studentId === (int) $enrollment->student_id])>
                                    <td class="min-w-[13rem] px-6 py-4 align-top" data-cell="identity">
                                        <button type="button" wire:click="open({{ $enrollment->student_id }})" class="text-left font-medium text-ink hover:text-copper-text"
                                            dusk="game-student-{{ $enrollment->student_id }}"
                                            aria-label="{{ __('Show every play of :name', ['name' => $enrollment->student->fullName()]) }}">
                                            {{ $enrollment->student->fullName() }}
                                        </button>
                                        <x-rte-badge :student="$enrollment->student" class="ml-1" />
                                        @if ($section === null && $enrollment->section)
                                            <span class="block text-sm text-ink-muted">{{ __('Section :name', ['name' => $enrollment->section->name]) }}</span>
                                        @endif
                                    </td>
                                    <td class="t-num px-4 py-4 align-top text-ink-soft" data-label="{{ __('Roll no') }}">{{ $enrollment->roll_no ?: '—' }}</td>
                                    @if ($played)
                                        <td class="t-num px-4 py-4 text-right align-top text-ink" data-label="{{ __('Plays') }}">{{ number_format($s['plays']) }}</td>
                                        <td class="t-num px-4 py-4 text-right align-top text-ink" data-label="{{ __('Best score') }}">{{ $s['best'] ?? __('No score from this game') }}</td>
                                        <td class="t-num px-4 py-4 text-right align-top text-ink-soft" data-label="{{ __('Last score') }}">{{ $s['last'] ?? __('No score from this game') }}</td>
                                        <td class="t-num px-4 py-4 text-right align-top text-ink-soft" data-label="{{ __('Best stars') }}">{{ $s['stars'] ?? '—' }}</td>
                                        <td class="t-num px-6 py-4 align-top whitespace-nowrap text-ink-soft" data-label="{{ __('Last played') }}">{{ Report::when($s['last_played']) }}</td>
                                    @else
                                        <td class="t-num px-4 py-4 text-right align-top text-ink-muted" data-label="{{ __('Plays') }}">0</td>
                                        {{-- One cell across the score columns and Last played: nothing to show. --}}
                                        <td class="px-4 py-4 align-top text-ink-muted" colspan="4" data-label="{{ __('Score') }}">
                                            <span class="t-overline">{{ __('Not played') }}</span>
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </x-card>

    {{-- ------------------------------------------------------------- drawer --}}
    @if ($open && $history !== null)
        <x-drawer wire:key="game-history-drawer" close="closeHistory" :label="__('Every play of :name', ['name' => $open->student->fullName()])">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Every play') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium break-words text-ink">
                    {{ $open->student->fullName() }} <x-rte-badge :student="$open->student" class="ml-1" />
                </h2>
                <p class="pt-2 text-sm text-ink-soft">
                    {{ collect([$open->roll_no ? __('Roll no :roll', ['roll' => $open->roll_no]) : null, $open->section ? __('Section :name', ['name' => $open->section->name]) : null])->filter()->implode(' · ') }}
                </p>
            </x-slot:header>

            @if ($history->isEmpty())
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                    <p class="t-overline text-ink-muted">{{ __('Not played') }}</p>
                    <p class="text-body text-ink-soft">{{ __('This student has not played any game yet.') }}</p>
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[32rem] border-collapse text-body" data-stack data-pin>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Played on') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Game') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Score') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Stars') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($history as $play)
                                <tr wire:key="game-play-{{ $play->id }}" class="u-row border-b border-line-soft last:border-0">
                                    <td class="t-num px-4 py-3 align-top whitespace-nowrap text-ink" data-cell="identity">{{ Report::when($play->finished_at) }}</td>
                                    <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Game') }}">{{ Report::gameName($play->game) }}</td>
                                    <td class="t-num px-4 py-3 text-right align-top text-ink" data-label="{{ __('Score') }}">{{ Report::score($play) ?? __('No score from this game') }}</td>
                                    <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('Stars') }}">{{ $play->stars ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <x-slot:footer>
                <x-button variant="ghost" wire:click="closeHistory">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
