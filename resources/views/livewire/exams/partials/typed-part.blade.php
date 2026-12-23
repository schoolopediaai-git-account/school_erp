{{--
    A part whose tests are typed in it (PT from PT-1, PT-2, PT-3), as the old
    ERP: one PT with one Enter marks - the test boxes are on this exam's
    marks entry - and its tests listed under it (owner, 2026-12-05).

    Needs: $exam, $part (MarkDistributionService::takenFrom), $outOf,
    $progress, $editingId.
--}}
@php
    $examPapers = $progress[$exam->id]->sum('papers');
    $howMade = $part['best_of']
        ? __('best :n of :count, averaged', ['n' => $part['best_of'], 'count' => count($part['from'])])
        : trans_choice('{1}from 1 test|[2,*]all :count averaged', count($part['from']), ['count' => count($part['from'])]);
@endphp

<div class="flex flex-col border border-line-soft" wire:key="typed-{{ $exam->id }}-{{ $part['key'] }}">
    {{-- The one PT. --}}
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2 bg-surface-sunk px-3 py-2.5">
        <span class="font-medium text-ink">{{ $part['title'] }}</span>
        <span class="t-num text-sm text-ink-muted">{{ __('out of :n', ['n' => $part['marks']]) }} · {{ $howMade }}</span>
        <span class="ml-auto flex items-center gap-2">
            @if ($examPapers > 0)
                @can('exam.marks.enter')
                    <x-button size="sm" variant="ghost" :href="route('exams.entry', ['exam' => $exam->id])" wire:navigate>{{ __('Enter marks') }}</x-button>
                @endcan
            @endif
            <x-row-actions menu :label="__('More for :part', ['part' => $part['title']])" :actions="[
                ['label' => __('Add a test to :part', ['part' => $part['title']]), 'click' => 'composeFor('.$exam->id.', '.\Illuminate\Support\Js::from($part['key']).')', 'can' => 'exams.setup:add'],
                Gate::allows('exams.marks') ? ['label' => __('Change which tests, or best of'), 'href' => route('exams.marks', ['exam' => $exam->id, 'class' => $part['classes'][0] ?? null])] : null,
            ]" />
        </span>
    </div>

    {{-- Its tests, under it. --}}
    <ul class="flex flex-col">
        @forelse ($part['exams'] as $test)
            <li wire:key="typed-test-{{ $exam->id }}-{{ $test->id }}" @class([
                'flex flex-wrap items-center gap-x-3 gap-y-1 border-t border-line-soft py-2 pr-3 pl-8',
                'bg-surface-tint' => $editingId === $test->id,
            ])>
                @can('exams.setup:edit')
                    <button type="button" wire:click="edit({{ $test->id }})" class="min-w-0 text-left text-ink hover:text-copper-text">{{ $test->name }}</button>
                @else
                    <span class="text-ink">{{ $test->name }}</span>
                @endcan
                <span class="t-num text-sm text-ink-muted">
                    {{ $outOf[$test->id] ? __('out of :n', ['n' => $outOf[$test->id]]) : __('no marks split yet') }}
                </span>
                <span class="ml-auto">
                    <x-row-actions dots :label="__('More for :exam', ['exam' => $test->name])" :actions="[
                        ['label' => __('Edit name'), 'click' => 'edit('.$test->id.')', 'active' => $editingId === $test->id, 'can' => 'exams.setup:edit'],
                        Gate::allows('exams.marks') ? ['label' => __('Out of'), 'href' => route('exams.marks', ['exam' => $test->id])] : null,
                        ['label' => __('Remove'), 'click' => 'delete('.$test->id.')', 'danger' => true,
                         'confirm' => __('Remove :exam? :part stops taking marks from it.', ['exam' => $test->name, 'part' => $part['title']]), 'can' => 'exams.setup:delete'],
                    ]" />
                </span>
            </li>
        @empty
            <li class="border-t border-line-soft py-2 pr-3 pl-8 text-sm text-ink-muted">{{ __('No test yet.') }}</li>
        @endforelse
    </ul>
</div>
