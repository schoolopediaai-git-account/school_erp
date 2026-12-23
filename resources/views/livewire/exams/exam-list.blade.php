@php use Illuminate\Support\Facades\Gate; @endphp
@php
    $canAdd = Gate::allows('exams.setup:add');
    $showForm = $editingId ? Gate::allows('exams.setup:edit') : $canAdd;
@endphp
<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Exam name')"
        :subtitle="__('Add the exams of this session. Next: Exam setup for classes and marks, then Exam subjects.')"
    />

    {{-- The form on the left, the list on the right (owner, 2026-12-04). --}}
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-12 lg:items-start lg:gap-x-(--gutter)">
        @if ($showForm)
            <x-card :lift="false" wire:key="exam-form-{{ $editingId ?? 0 }}-{{ $feeding['part'] ?? '' }}" tone="raised" accent="amber"
                :title="$editingId ? __('Edit exam') : ($feedingInto ? __('Add a test to :part of :exam', $feedingInto) : __('Add exam'))"
                class="min-w-0 scroll-mt-24 lg:col-span-12 xl:col-span-4"
                x-data x-init="{{ $editingId || $feeding ? '$el.scrollIntoView({ behavior: \'smooth\', block: \'start\' })' : '' }}">
                <div class="flex flex-col gap-5">
                {{-- A test a part of another exam takes its marks from - say which. --}}
                @if ($feedingInto)
                    <p class="border-l-[3px] border-l-copper bg-surface-alt px-4 py-3 text-body text-ink-soft">
                        {{ __('This test is added to :part of :exam as soon as it is saved. Next, set what it is out of, then its subjects.', $feedingInto) }}
                    </p>
                @elseif ($feedsInto->isNotEmpty())
                    <p class="border-l-[3px] border-l-copper bg-surface-alt px-4 py-3 text-body text-ink-soft">
                        {{ __('This test feeds :parts.', ['parts' => $feedsInto->map(fn ($f) => __(':part of :exam', $f))->join(', ')]) }}
                    </p>
                @endif

                <x-form.field name="form.name" wire:model="form.name" wire:keydown.enter="save" :label="__('Name')" :helper="__('Like Term 1 or Annual Exam')" required />
                @error('form.classes')
                    <p class="text-sm text-error" role="alert">{{ $message }}</p>
                @enderror

                <div class="flex flex-wrap gap-3">
                    <x-button wire:click="save" wire:loading.attr="disabled">{{ __('Save') }}</x-button>
                    @canany(['exams.marks', 'exams.papers'])
                        <x-button variant="ghost" wire:click="saveAndContinue" wire:loading.attr="disabled">{{ __('Save and next') }}</x-button>
                    @endcanany
                    @if ($editingId || $feeding)
                        <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
                    @endif
                </div>
                </div>
            </x-card>
        @endif

        <x-card :lift="false" tone="raised" accent="copper" :class="'min-w-0 lg:col-span-12 '.($showForm ? 'xl:col-span-8' : '')" :title="__('Exam list')">
            {{-- Which exams to list, with how many. --}}
            <nav class="mb-5 flex flex-wrap gap-2" aria-label="{{ __('Which exams to list') }}">
                @foreach ([
                    ['all', __('All'), $listed],
                    ['ready', __('Ready'), $summary['ready']],
                    ['empty', __('Subjects not set'), $needSubjects],
                ] as [$key, $tab, $count])
                    <a href="{{ route('exams.index', $key === 'all' ? [] : ['show' => $key]) }}" wire:navigate
                        @if ($show === $key) aria-current="page" @endif
                        @class([
                            't-label border px-3 py-2 transition-colors',
                            'border-copper bg-copper text-ink-invert' => $show === $key,
                            'border-line bg-surface-raised text-ink-soft hover:border-copper hover:text-copper-text' => $show !== $key,
                        ])>{{ $tab }} {{ $count }}</a>
                @endforeach
            </nav>

                @if ($show !== 'all')
                    <p class="flex flex-wrap items-center gap-x-3 gap-y-1 border-l-[3px] border-l-copper bg-surface-alt px-4 py-3 text-sm text-ink-soft" data-filter-note>
                        <span>
                            {{ match ($show) {
                                'ready' => trans_choice('{0}No exam is ready yet.|{1}Showing the 1 exam that is ready.|[2,*]Showing the :count exams that are ready.', $exams->count(), ['count' => $exams->count()]),
                                default => trans_choice('{0}Every class has its subjects.|{1}Showing the 1 exam with a class that has no subjects — the grey classes.|[2,*]Showing the :count exams with a class that has no subjects — the grey classes.', $exams->count(), ['count' => $exams->count()]),
                            } }}
                        </span>
                        <a href="{{ route('exams.index') }}" wire:navigate class="t-label text-copper-text underline underline-offset-4 hover:text-copper">{{ __('Show all :count', ['count' => $listed]) }}</a>
                    </p>
                @endif

            <div class="-mx-6 -mb-6 overflow-x-auto">
                <table class="w-full border-collapse text-body" data-stack>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline py-3 pr-3 pl-6 font-medium text-ink-muted">{{ __('Exam name') }}</th>
                            <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Classes') }}</th>
                            <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Marks set') }}</th>
                            <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Subjects set') }}</th>
                            <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Status') }}</th>
                            <th class="t-overline py-3 pr-6 pl-3 text-right font-medium text-ink-muted">{{ __('Action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($exams as $exam)
                            @php
                                $rows = $progress[$exam->id];
                                $total = $rows->count();
                                $papers = $rows->sum('papers');
                                $marked = $rows->where('distributed', true)->count();
                                $ready = $rows->where('papers', '>', 0)->count();
                                $isReady = $readyExams[$exam->id];
                                $parts = $takes->get($exam->id, []);
                            @endphp
                            <tr wire:key="exam-{{ $exam->id }}" @class([
                                'u-row border-b border-line-soft last:border-0',
                                'bg-surface-tint' => $editingId === $exam->id,
                            ])>
                                <td class="py-3 pr-3 pl-6 align-top font-medium text-ink" data-cell="identity">{{ $exam->name }}</td>
                                <td class="t-num px-3 py-3 align-top text-ink" data-label="{{ __('Classes') }}">{{ $total ?: '—' }}</td>
                                @foreach ([[__('Marks set'), $marked], [__('Subjects set'), $ready]] as [$label, $done])
                                    <td class="t-num px-3 py-3 align-top whitespace-nowrap" data-label="{{ $label }}">
                                        @if ($total)
                                            <span @class(['text-success' => $done === $total, 'text-warning' => $done < $total])>{{ __(':done of :total', ['done' => $done, 'total' => $total]) }}</span>
                                        @else
                                            <span class="text-ink-muted">—</span>
                                        @endif
                                    </td>
                                @endforeach
                                <td class="px-3 py-3 align-top" data-label="{{ __('Status') }}">
                                    <span @class([
                                        't-label px-2 py-1 whitespace-nowrap',
                                        'bg-success-fill text-success' => $isReady,
                                        'bg-warning-fill text-warning' => ! $isReady,
                                    ])>{{ $isReady ? __('Ready') : __('Setting up') }}</span>
                                </td>
                                <td class="py-3 pr-6 pl-3 align-top" data-label="{{ __('Action') }}">
                                    <div class="flex justify-end">
                                        <x-row-actions menu :label="__('Actions')" :actions="[
                                            ['label' => __('Edit name'), 'click' => 'edit('.$exam->id.')', 'active' => $editingId === $exam->id, 'can' => 'exams.setup:edit'],
                                            Gate::allows('exams.marks') ? ['label' => __('Exam setup'), 'href' => route('exams.marks', ['exam' => $exam->id])] : null,
                                            Gate::allows('exams.papers') ? ['label' => __('Exam subjects'), 'href' => route('exams.subjects', ['exam' => $exam->id])] : null,
                                            $papers > 0 && Gate::allows('exam.marks.enter') ? ['label' => __('Enter marks'), 'href' => route('exams.entry', ['exam' => $exam->id])] : null,
                                            Gate::allows('exams.results') ? ['label' => __('Results'), 'href' => route('exams.results')] : null,
                                            ['label' => __('Remove'), 'click' => 'delete('.$exam->id.')', 'danger' => true,
                                             'confirm' => __('Remove :exam and every subject set for it?', ['exam' => $exam->name]), 'can' => 'exams.setup:delete'],
                                        ]" />
                                    </div>
                                </td>
                            </tr>
                            @if ($parts)
                                {{-- A part made from other tests (PT from PT-1, PT-2, PT-3):
                                     the tests listed here, not as rows of their own. --}}
                                <tr wire:key="exam-parts-{{ $exam->id }}" class="border-b border-line-soft last:border-0">
                                    <td colspan="6" class="px-6 pt-2 pb-5">
                    @foreach ($takes->get($exam->id, []) as $part)
                        @if ($part['typed_in_part'])
                            {{-- Tests typed in this part (PT from PT-1, PT-2, PT-3): one PT,
                                 as the old ERP - one Enter marks, the tests under it
                                 (owner, 2026-12-05). --}}
                            @include('livewire.exams.partials.typed-part', ['exam' => $exam, 'part' => $part])
                            @continue
                        @endif
                        <div class="flex flex-col gap-3 pt-1" wire:key="takes-{{ $exam->id }}-{{ $part['key'] }}">
                            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                                <p class="t-overline text-ink-muted">{{ __(':part is made from', ['part' => $part['title']]) }}</p>
                                <p class="t-num text-sm text-ink-soft">
                                    {{ __('out of :n', ['n' => $part['marks']]) }} ·
                                    {{ $part['best_of']
                                        ? __('best :n of :count, averaged', ['n' => $part['best_of'], 'count' => count($part['from'])])
                                        : trans_choice('{1}from 1 test|[2,*]all :count averaged', count($part['from']), ['count' => count($part['from'])]) }}
                                </p>
                            </div>

                            <ul class="flex flex-col border border-line-soft">
                                @forelse ($part['exams'] as $test)
                                    @php
                                        $testRows = $progress[$test->id];
                                        $testPapers = $testRows->sum('papers');
                                        $testReady = $readyExams[$test->id];
                                    @endphp
                                    <li wire:key="test-{{ $exam->id }}-{{ $test->id }}" @class([
                                        'flex flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2.5',
                                        'border-t border-line-soft' => ! $loop->first,
                                        'bg-surface-tint' => $editingId === $test->id,
                                    ])>
                                        @can('exams.setup:edit')
                                            <button type="button" wire:click="edit({{ $test->id }})" class="min-w-0 text-left font-medium text-ink hover:text-copper-text">{{ $test->name }}</button>
                                        @else
                                            <span class="font-medium text-ink">{{ $test->name }}</span>
                                        @endcan
                                        <span class="t-num text-sm text-ink-muted">
                                            {{ $outOf[$test->id] ? __('out of :n', ['n' => $outOf[$test->id]]) : __('no marks split yet') }}
                                            · {{ trans_choice('{0}no subjects|{1}1 subject|[2,*]:count subjects', $testPapers, ['count' => $testPapers]) }}
                                        </span>
                                        <span @class([
                                            't-label px-2 py-0.5 text-sm',
                                            'bg-success-fill text-success' => $testReady,
                                            'bg-warning-fill text-warning' => ! $testReady,
                                        ])>{{ $testReady ? __('Ready') : __('Setting up') }}</span>
                                        <span class="ml-auto flex items-center gap-2">
                                            @if ($testPapers > 0)
                                                @can('exam.marks.enter')
                                                    <x-button size="sm" variant="ghost" :href="route('exams.entry', ['exam' => $test->id])" wire:navigate>{{ __('Enter marks') }}</x-button>
                                                @endcan
                                            @endif
                                            <x-row-actions :label="__('More for :exam', ['exam' => $test->name])" :actions="[
                                                ['label' => __('Edit'), 'click' => 'edit('.$test->id.')', 'active' => $editingId === $test->id, 'can' => 'exams.setup:edit'],
                                                Gate::allows('exams.marks') ? ['label' => __('Exam setup'), 'href' => route('exams.marks', ['exam' => $test->id])] : null,
                                                Gate::allows('exams.papers') ? ['label' => __('Exam subjects'), 'href' => route('exams.subjects', ['exam' => $test->id])] : null,
                                                ['label' => __('Remove'), 'click' => 'delete('.$test->id.')', 'danger' => true,
                                                 'confirm' => __('Remove :exam? :part stops taking marks from it.', ['exam' => $test->name, 'part' => $part['title']]), 'can' => 'exams.setup:delete'],
                                            ]" />
                                        </span>
                                    </li>
                                @empty
                                    <li class="px-3 py-2.5 text-sm text-ink-muted">{{ __('No test yet.') }}</li>
                                @endforelse
                            </ul>

                            <div class="flex flex-wrap items-center gap-3">
                                @can('exams.setup:add')
                                    <x-button size="sm" variant="ghost" wire:click="composeFor({{ $exam->id }}, @js($part['key']))">+ {{ __('Add a test to :part', ['part' => $part['title']]) }}</x-button>
                                @endcan
                                @can('exams.marks')
                                    <a href="{{ route('exams.marks', ['exam' => $exam->id, 'class' => $part['classes'][0] ?? null]) }}" wire:navigate class="t-label text-sm text-copper-text hover:text-copper">{{ __('Change which tests, or best of') }} ›</a>
                                @endcan
                            </div>
                        </div>
                    @endforeach
                                    </td>
                                </tr>
                            @endif
                        @empty
                            <tr>
                                <td colspan="6" class="px-6 py-6 text-body text-ink-muted">
                                    {{ $listed ? __('No exam to show here.') : ($canAdd ? __('No exams this session yet. Add the first one — Periodic Test 1, say.') : __('No exams this session yet.')) }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-card>
    </div>
</div>
