{{--
 | Dues and defaulters (M08-12).
 |
 | The aging tiles are the point of this screen. "Four lakh outstanding" and
 | "four lakh outstanding, three of it past ninety days" are different schools,
 | and the legacy system could only say the first.
--}}
@php use App\Support\Fees\Money; @endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Fee dues')"
        :subtitle="__('Who owes what, and for how long. Late fees are posted nightly, and again whenever money is taken.')"
    >
        <x-slot:actions>
            <div class="flex items-center gap-1 border border-line-soft p-1">
                <x-button wire:click="$set('view', 'dues')" size="sm" :variant="$view === 'dues' ? 'primary' : 'ghost'">
                    {{ __('All dues') }}
                </x-button>
                <x-button wire:click="$set('view', 'defaulters')" size="sm" :variant="$view === 'defaulters' ? 'primary' : 'ghost'">
                    {{ __('Defaulters') }}
                </x-button>
            </div>
        </x-slot:actions>
    </x-page-header>

    {{-- ------------------------------------------------------------- aging --}}
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        @foreach ($aging as $band => $figures)
            <button type="button" wire:click="showBucket('{{ $band }}')" class="text-left" wire:key="bucket-{{ $band }}">
                <x-stat
                    :label="__(':band days', ['band' => $band])"
                    :value="Money::rupees($figures['total'], false)"
                    :meta="trans_choice('{0}nobody|{1}1 student|[2,*]:count students', $figures['count'], ['count' => $figures['count']])"
                    :accent="$bucket === $band ? 'copper' : 'stone'"
                    :index="$loop->index"
                />
            </button>
        @endforeach
    </div>

    {{-- ----------------------------------------------------------- filters --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-4">
            <x-form.field
                name="search" :label="__('Search')" wire:model.live.debounce.400ms="search"
                placeholder="{{ __('Name or admission number') }}"
            />
            <x-form.select
                name="class" :label="__('Class')" wire:model.live="class"
                :options="$classes->pluck('name', 'id')->all()" :placeholder="__('Every class')"
            />
            <x-form.select
                name="section" :label="__('Section')" wire:model.live="section"
                :options="$sections->pluck('name', 'id')->all()" :placeholder="__('Every section')"
            />
            <x-form.field
                name="min" type="number" min="0" :label="__('At least')"
                :helper="__('Hide balances under this.')" wire:model.live.debounce.500ms="min"
            />
        </div>

        @if ($search || $class || $section || $bucket || $min !== '')
            <div class="mt-5 flex flex-wrap items-center gap-3 border-t border-line-soft pt-4">
                @if ($bucket)
                    <span class="t-overline border border-line-soft bg-surface-tint px-3 py-1.5 text-copper-text">
                        {{ __(':band days', ['band' => $bucket]) }}
                    </span>
                @endif
                <x-button wire:click="clearFilters" variant="ghost" size="sm">{{ __('Clear filters') }}</x-button>
            </div>
        @endif
    </x-card>

    {{-- -------------------------------------------------------------- list --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        <div class="mb-5 flex flex-wrap items-baseline justify-between gap-3 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">
                {{ $view === 'defaulters' ? __('Defaulters') : __('Outstanding') }}
                <span class="t-num ml-2 text-ink-muted">{{ trans_choice('{0}nobody|{1}1 student|[2,*]:count students', $totals['students'], ['count' => $totals['students']]) }}</span>
            </p>
            <p class="t-num text-lead font-medium text-ink">{{ Money::rupees($totals['total']) }}</p>
        </div>

        @if ($rows->isEmpty())
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ $view === 'defaulters' ? __('Nobody is late') : __('Nothing outstanding') }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ __('Try a wider filter, or check that fees have been assigned.') }}</p>
            </div>
        @else
            {{-- The project's one answer for a list of records (app.css):
                 below 768 each row becomes a card, 768-1023 it scrolls with the
                 student pinned. No screen invents its own. --}}
            <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                <table class="w-full min-w-[46rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Student') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Class') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Oldest due') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Age') }}</th>
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Lines') }}</th>
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Balance') }}</th>
                            <th class="t-overline px-6 py-3 text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr class="u-row border-b border-line-soft last:border-0" wire:key="due-{{ $row['student_id'] }}">
                                <td class="px-6 py-3" data-cell="identity">
                                    {{-- The name is the way into the record, so the
                                         row needs two buttons rather than three: at
                                         1280 a third pushed the table past the page. --}}
                                    <a href="{{ route('fees.student', $row['student_id']) }}" wire:navigate
                                       class="block font-medium text-ink underline-offset-4 hover:underline">{{ $row['name'] }}</a>
                                    <span class="t-num block text-sm text-ink-muted">{{ $row['admission_no'] }}</span>
                                </td>
                                <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Class') }}">{{ $row['class'] }}</td>
                                <td class="t-num px-4 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('Oldest due') }}">
                                    {{ $row['oldest_due']->format('d M Y') }}
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap" data-label="{{ __('Age') }}">
                                    @if ($row['days_overdue'] > 0)
                                        <span class="t-overline {{ $row['bucket'] === '90+' ? 'text-error' : 'text-copper-text' }}">
                                            {{ __(':band days', ['band' => $row['bucket']]) }}
                                        </span>
                                    @else
                                        <span class="t-overline text-ink-muted">{{ __('Not due yet') }}</span>
                                    @endif
                                </td>
                                <td class="t-num px-4 py-3 text-right text-ink-muted" data-label="{{ __('Lines') }}">{{ $row['lines'] }}</td>
                                <td class="t-num px-4 py-3 text-right font-medium text-ink" data-label="{{ __('Balance') }}">
                                    {{ Money::group($row['balance']) }}
                                </td>
                                <td class="px-6 py-3 text-right whitespace-nowrap" data-cell="actions">
                                    <x-button wire:click="toggle({{ $row['student_id'] }})" variant="ghost" size="sm" :active="$openId === $row['student_id']">
                                        {{ $openId === $row['student_id'] ? __('Hide') : __('Lines') }}
                                    </x-button>
                                    <x-button href="{{ route('fees.collect', ['student' => $row['student_id']]) }}" wire:navigate variant="ghost" size="sm">
                                        {{ __('Collect') }}
                                    </x-button>
                                </td>
                            </tr>

                            @if ($openId === $row['student_id'])
                                <tr class="border-b border-line-soft bg-surface-alt" wire:key="lines-{{ $row['student_id'] }}">
                                    <td colspan="7" class="px-6 py-4" data-cell="identity">
                                        <p class="t-overline mb-3 text-ink-muted">{{ __('What is outstanding') }}</p>
                                        <div class="flex flex-col gap-2">
                                            @foreach ($lines as $line)
                                                <div class="grid grid-cols-1 gap-1 border-b border-line-soft pb-2 sm:grid-cols-[minmax(0,1fr)_8rem_8rem] sm:gap-4">
                                                    <span class="text-ink">
                                                        {{ $line->head?->name }}
                                                        <span class="text-ink-muted">· {{ __('instalment :n', ['n' => $line->instalment_seq]) }}</span>
                                                    </span>
                                                    <span class="t-num text-sm text-ink-muted">{{ $line->due_date->format('d M Y') }}</span>
                                                    <span class="t-num font-medium text-ink sm:text-right">{{ Money::group((float) $line->balance) }}</span>
                                                </div>
                                            @endforeach
                                        </div>
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-card>
</div>
