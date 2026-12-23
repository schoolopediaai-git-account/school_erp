{{--
 | Transfer certificates (M14-02, M14-03).
 |
 | Top: the counts, each a link to its part of the register. Then "Prepare a
 | TC" - find the pupil, one press - and the register itself. A TC opens in
 | the side panel: every item already filled from the record, the subjects
 | as chips that can be removed or added to but never have to be picked.
 |
 | An issued TC is read-only here, because it is on paper: the panel shows
 | what was printed and offers Print and Cancel, nothing that edits.
--}}
@php
    $canAdd = Gate::allows('students.tc:add');
    $canEdit = Gate::allows('students.tc:edit');
    $canDelete = Gate::allows('students.tc:delete');
    $badge = [
        'DRAFT' => 'bg-warning-fill text-warning',
        'ISSUED' => 'bg-success-fill text-success',
        'CANCELLED' => 'bg-surface-sunk text-ink-muted',
    ];
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Transfer certificates')"
        :subtitle="__('Pick a student. The TC fills itself in from their record: subjects, attendance, result and fees. Check it, fix what is wrong, and issue it. An issued TC gets a number and never changes.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="transfer-certificates" :steps="$guides['page']" />

    {{-- Every count opens its part of the register. --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3" data-guide="tc-counts">
        <x-stat :label="__('Drafts')" :value="$counts['DRAFT']" :meta="__('Made, not issued yet')" icon="register" accent="amber" :index="0"
            :href="route('students.tc', ['status' => 'DRAFT'])"
            :click="$status === 'DRAFT' ? '$set(\'status\', \'\')' : '$set(\'status\', \'DRAFT\')'" :picked="$status === 'DRAFT'"
            :note="__('TCs made but not given yet. Press to list them.')" />
        <x-stat :label="__('Issued')" :value="$counts['ISSUED']" :meta="__('Numbered and given to the student')" icon="register" accent="copper" :index="1"
            :href="route('students.tc', ['status' => 'ISSUED'])"
            :click="$status === 'ISSUED' ? '$set(\'status\', \'\')' : '$set(\'status\', \'ISSUED\')'" :picked="$status === 'ISSUED'"
            :note="__('TCs given to students. Press to list them.')" />
        <x-stat :label="__('Cancelled')" :value="$counts['CANCELLED']" :meta="__('Their numbers are never used again')" icon="register" accent="stone" :index="2"
            :href="route('students.tc', ['status' => 'CANCELLED'])"
            :click="$status === 'CANCELLED' ? '$set(\'status\', \'\')' : '$set(\'status\', \'CANCELLED\')'" :picked="$status === 'CANCELLED'"
            :note="__('TCs taken back. Press to list them.')" />
    </div>

    {{-- ------------------------------------------------ prepare a TC --}}
    @if ($canAdd)
        <x-card :lift="false" tone="raised" accent="copper" data-guide="tc-find">
            <div class="flex flex-col gap-5">
                <h2 class="t-title text-xl">{{ __('Make a TC') }}</h2>

                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4 lg:items-start">
                    <div class="sm:col-span-2">
                        <x-form.field
                            name="find"
                            :label="__('Student')"
                            :helper="__('Name or admission number.')"
                            wire:model.live.debounce.350ms="find"
                            placeholder="{{ __('Start typing…') }}"
                        />
                    </div>
                    <x-form.select name="findClass" :label="__('Class')" :options="$findClasses" :placeholder="__('All classes')" wire:model.live="findClass" />
                    <x-form.select
                        name="findSection"
                        :label="__('Section')"
                        :options="$findSections"
                        :placeholder="$findClass ? __('All sections') : __('Pick a class first')"
                        :disabled="! $findClass"
                        wire:model.live="findSection"
                    />
                </div>

                @if ($matches->isNotEmpty())
                    <ul class="flex flex-col border-t border-line-soft">
                        @foreach ($matches as $match)
                            @php $live = $match->liveTc; @endphp
                            <li wire:key="match-{{ $match->id }}" @if ($loop->first) data-guide="tc-match" @endif class="flex flex-wrap items-center gap-3 border-b border-line-soft py-3 pr-2 sm:flex-nowrap">
                                <span class="flex min-w-0 flex-1 items-center gap-4 pl-2">
                                    <x-person-photo :person="$match" size="sm" />
                                    <span class="min-w-0">
                                        <span class="flex min-w-0 items-center"><span class="truncate font-medium text-ink">{{ $match->fullName() }}</span><x-rte-badge :student="$match" class="ml-1 shrink-0" /></span>
                                        <span class="t-num block text-sm text-ink-muted">
                                            {{ $match->admission_no }}
                                            @if ($match->enrollments->first()?->schoolClass)
                                                · {{ $match->enrollments->first()->classLabel() }}
                                            @endif
                                        </span>
                                    </span>
                                </span>
                                @if ($live && $live->status === 'ISSUED')
                                    <x-button variant="ghost" size="sm" wire:click="open({{ $live->id }})">{{ __('TC :number', ['number' => $live->number]) }}</x-button>
                                @elseif ($live)
                                    <x-button variant="ghost" size="sm" wire:click="open({{ $live->id }})">{{ __('Open draft') }}</x-button>
                                @else
                                    <x-button size="sm" wire:click="prepare({{ $match->id }})" wire:loading.attr="disabled" wire:target="prepare({{ $match->id }})">
                                        <span wire:loading.remove wire:target="prepare({{ $match->id }})">{{ __('Make TC') }}</span>
                                        <span wire:loading wire:target="prepare({{ $match->id }})">{{ __('Filling in…') }}</span>
                                    </x-button>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @elseif (mb_strlen(trim($find)) >= 2)
                    <p class="border-t border-line-soft pt-4 text-body text-ink-muted">{{ __('No student found for “:term”.', ['term' => $find]) }}</p>
                @elseif ($findClass)
                    <p class="border-t border-line-soft pt-4 text-body text-ink-muted">{{ __('No students in this class this session.') }}</p>
                @endif
            </div>
        </x-card>
    @endif

    {{-- ------------------------------------------------ the register --}}
    <x-card tone="raised" accent="copper" :lift="false" data-guide="tc-register">
        <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 lg:flex-row lg:items-end lg:gap-6" data-guide="tc-filters">
            <div class="lg:max-w-xs lg:flex-1">
                <x-form.field name="search" :label="__('Search')" :placeholder="__('TC no., name or admission no.')" wire:model.live.debounce.300ms="search" />
            </div>
            <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 sm:gap-6">
                <x-form.select name="status" :label="__('Status')" :options="\App\Models\TransferCertificate::statusLabels()" keyed :placeholder="__('All')" class="lg:w-40" wire:model.live="status" />
                <x-form.select name="class" :label="__('Class')" :options="$classes" :placeholder="__('All classes')" class="lg:w-40" wire:model.live="class" />
                <x-form.select name="section" :label="__('Section')" :options="$sections" keyed :placeholder="$class ? __('All sections') : __('Pick a class first')" :disabled="! $class" class="lg:w-40" wire:model.live="section" />
            </div>
            <div class="flex items-center gap-4 lg:ml-auto lg:pb-1">
                <p class="t-overline text-ink-muted" wire:loading.remove wire:target="search,status,class,section">
                    {{ trans_choice('{0}No certificates|{1}1 certificate|[2,*]:count certificates', $register->total(), ['count' => $register->total()]) }}
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="search,status,class,section">{{ __('Searching…') }}</p>
                @if ($search !== '' || $status !== '' || $class)
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                @endif
            </div>
        </div>

        @if ($register->isEmpty())
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10">
                <p class="t-overline text-ink-muted">{{ __('No transfer certificates') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    @if ($search !== '' || $status !== '' || $class)
                        {{ __('Nothing found with these filters. Clear them to see the full list.') }}
                    @elseif ($canAdd)
                        {{ __('No TC made yet. Find a student above and press Make TC.') }}
                    @else
                        {{ __('No TC made yet.') }}
                    @endif
                </p>
            </div>
        @else
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $register->hasPages()])>
                <table class="w-full min-w-[48rem] border-collapse text-body" data-stack data-pin="2" style="--pin-offset: 7rem">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <x-sort-header column="number" :label="__('TC no.')" :sort="$sort" :dir="$dir" class="w-[7rem] px-6 py-3 text-ink-muted" />
                            <x-sort-header column="student" :label="__('Student')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="class" :label="__('Class')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="status" :label="__('Status')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="issued" :label="__('Issued on')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            @can('fees.dues')
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Fees') }}</th>
                            @endcan
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Printed') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($register as $row)
                            <tr wire:key="tc-{{ $row->id }}" wire:click="open({{ $row->id }})" @class([
                                'u-row cursor-pointer border-b border-line-soft last:border-0',
                                'bg-surface-tint' => $tcId === $row->id,
                            ])>
                                <td class="t-num w-[7rem] px-6 py-3 whitespace-nowrap text-ink" data-label="{{ __('TC no.') }}">{{ $row->number ?? '—' }}</td>
                                <td class="px-4 py-3" data-cell="identity">
                                    <button type="button" wire:click.stop="open({{ $row->id }})" class="text-left font-medium text-ink transition-colors hover:text-copper-text">
                                        {{ $row->student?->fullName() ?? '—' }}
                                    </button> <x-rte-badge :student="$row->student" class="ml-1" />
                                    <span class="t-num block text-sm text-ink-muted">{{ $row->student?->admission_no }}</span>
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap text-ink" data-label="{{ __('Class') }}">
                                    {{ $row->schoolClass?->name ?? '—' }}@if ($row->section) / {{ $row->section->name }}@endif
                                </td>
                                <td class="px-4 py-3" data-label="{{ __('Status') }}">
                                    <span class="t-overline px-2 py-1 {{ $badge[$row->status] ?? '' }}">{{ $row->statusLabel() }}</span>
                                    @if ($row->dues_override_reason)
                                        <span class="t-overline ml-1 bg-error-fill px-2 py-1 text-error" title="{{ $row->dues_override_reason }}">{{ __('Fees due') }}</span>
                                    @endif
                                </td>
                                <td class="t-num px-4 py-3 whitespace-nowrap text-ink-muted" data-label="{{ __('Issued on') }}">
                                    {{ $row->status === 'DRAFT' ? '—' : $row->issue_date?->format('d/m/Y') }}
                                </td>
                                @can('fees.dues')
                                    {{-- Where the student's fees stand, and the way to look closer
                                         (owner, 2026-11-19). --}}
                                    @php
                                        $fs = $feeState[(int) $row->student_id] ?? ['tc' => 0.0, 'due' => 0.0];
                                        $tcReport = route('reports.fees.tc-adjustments', ['search' => $row->student?->admission_no]);
                                    @endphp
                                    <td class="px-4 py-3 text-sm whitespace-nowrap" data-label="{{ __('Fees') }}" x-on:click.stop dusk="tc-fees-{{ $row->id }}">
                                        @if ($fs['due'] > 0.004)
                                            <a href="{{ route('fees.collect', ['student' => $row->student_id]) }}" wire:navigate class="t-num text-error underline underline-offset-4">{{ __('Due :amount', ['amount' => $money($fs['due'])]) }}</a>
                                        @endif
                                        @if ($fs['tc'] > 0.004)
                                            <a href="{{ $tcReport }}" wire:navigate class="t-num block text-copper-text underline underline-offset-4">{{ __('Closed on TC :amount', ['amount' => $money($fs['tc'])]) }}</a>
                                        @elseif ($fs['due'] <= 0.004)
                                            <span class="text-success">{{ __('Paid') }}</span>
                                        @endif
                                    </td>
                                @endcan
                                <td class="px-4 py-3 text-sm text-ink-muted" data-label="{{ __('Printed') }}">
                                    @if ($row->first_printed_at)
                                        {{ $row->reprint_count > 0 ? trans_choice('{1}Printed again once|[2,*]Printed again :count times', $row->reprint_count, ['count' => $row->reprint_count]) : __('Once') }}
                                    @else
                                        {{ __('Not yet') }}
                                    @endif
                                </td>
                                <td class="px-6 py-3" data-cell="actions" x-on:click.stop @if ($loop->first) data-guide="tc-row-actions" @endif>
                                    <div class="flex items-center justify-end">
                                        <x-row-actions :actions="[
                                            ['label' => $row->status === 'DRAFT' ? __('Open') : __('View'), 'click' => 'open('.$row->id.')'],
                                            $row->status === 'CANCELLED' ? null : ['label' => $row->status === 'DRAFT' ? __('Preview') : __('Print'), 'href' => route('students.tc.print', $row->id), 'navigate' => false],
                                            // Closed on TC: the TC report for this student; otherwise Collect
                                            // fees, where the dues are - and TC taken (owner, 2026-11-19).
                                            ['label' => __('Fee status'), 'href' => (($feeState[(int) $row->student_id]['tc'] ?? 0) > 0.004)
                                                ? route('reports.fees.tc-adjustments', ['search' => $row->student?->admission_no])
                                                : route('fees.collect', ['student' => $row->student_id]), 'can' => 'fees.dues'],
                                            $row->status === 'ISSUED' ? ['label' => __('Cancel TC'), 'click' => 'confirmCancel('.$row->id.')', 'danger' => true, 'can' => 'students.tc:delete'] : null,
                                        ]" />
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($register->hasPages())
                <div class="mt-6 border-t border-line-soft pt-5">{{ $register->links() }}</div>
            @endif
        @endif
    </x-card>

    {{-- ======================================================= the TC --}}
    @if ($tc && $student)
        @php
            $editable = $tc->isDraft() && $canEdit;
            $print = $tc->data['print'] ?? null;
            $tcGuide = $tc->isDraft() ? 'transfer-certificates-draft' : 'transfer-certificates-issued';
        @endphp

        <x-drawer wire:key="tc-drawer" close="close" :label="__('Transfer certificate of :name', ['name' => $student->fullName()])" :half="true">
            <x-slot:header>
                <div class="flex items-center gap-4">
                    <x-student-link :student="$student"><x-person-photo :person="$student" size="md" /></x-student-link>
                    <div class="min-w-0">
                        <p class="t-overline text-ink-muted">{{ __('Adm. no') }} <span class="t-num">{{ $student->admission_no }}</span></p>
                        <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink"><x-student-link :student="$student" /></h2>
                        <p class="flex flex-wrap items-center gap-2 pt-2 text-sm text-ink-soft" data-guide="{{ $tc->isDraft() ? 'tc-d-number' : 'tc-v-number' }}">
                            <span class="t-overline px-2 py-0.5 {{ $badge[$tc->status] ?? '' }}">{{ $tc->statusLabel() }}</span>
                            @if ($tc->number)
                                <span class="t-num">{{ __('TC no. :n', ['n' => $tc->number]) }}</span>
                            @else
                                <span>{{ __('Gets no. :n when issued', ['n' => $nextNumber]) }}</span>
                            @endif
                        </p>
                    </div>
                </div>
                <div class="mt-3">
                    <x-button @click="$dispatch('guide-start', { id: '{{ $tcGuide }}' })" variant="ghost" size="sm" dusk="show-me-how-tc">{{ __('Show me how') }}</x-button>
                </div>
            </x-slot:header>

            <x-guide :id="$tcGuide" :steps="$tc->isDraft() ? $guides['draft'] : $guides['issued']" :only="true" />

            {{-- What stands in the way, said before anybody presses Issue. --}}
            @if ($tc->isDraft() && $dues > 0)
                <div class="flex flex-col gap-3 border-l-[3px] border-l-error bg-error-fill px-4 py-3" role="status" data-guide="tc-d-dues">
                    <p class="text-body text-ink">
                        <span class="font-medium">{{ __(':amount in fees is due.', ['amount' => $money($dues)]) }}</span>
                        {{ Gate::allows(\App\Services\TransferCertificateService::DUES_OVERRIDE)
                            ? __('You can issue the TC only if you write a reason. The reason is saved with it.')
                            : __('The TC cannot be issued until the fees are paid.') }}
                    </p>
                    @can('fees.collect')
                        <x-button size="sm" variant="ghost" :href="route('fees.collect', ['student' => $student->id, 'view' => 'collect'])" wire:navigate class="w-fit">{{ __('Collect fees') }}</x-button>
                    @endcan
                </div>
            @endif

            @if ($tc->isCancelled())
                <div class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-soft" data-guide="tc-v-cancelled">
                    {{ __('Cancelled on :date by :who: :reason', ['date' => $tc->cancelled_at?->format('d/m/Y'), 'who' => $tc->cancelledBy?->name ?? '—', 'reason' => $tc->cancel_reason]) }}
                </div>
            @endif

            @if ($tc->isDraft())
                {{-- The form: every item filled from the record. --}}
                <fieldset @disabled(! $editable) class="flex flex-col gap-6" data-guide="tc-d-items">
                    <x-form.field name="values.pen" :label="__('PEN')" wire:model="values.pen" :helper="__('Permanent Education Number. It is printed at the top.')" />

                    @foreach ($items as $item)
                        @php
                            $field = 'values.'.$item['key'];
                            $label = $item['no'].'. '.$item['label'];
                            // What issuing refuses to go without (TransferCertificateService::normalise).
                            $needed = in_array($item['key'], ['pupil_name', 'dob', 'last_class', 'application_date', 'issue_date', 'reason'], true);
                        @endphp
                        <div wire:key="item-{{ $item['key'] }}" class="flex flex-col gap-2">
                            @switch($item['type'])
                                @case('subjects')
                                    {{-- Filled from the class and the pupil's own choices.
                                         Remove or add; nothing has to be picked. --}}
                                    <p class="t-overline text-ink-muted">{{ $label }}</p>
                                    <ol class="flex flex-wrap gap-2" data-guide="tc-d-subjects">
                                        @forelse ((array) ($values['subjects'] ?? []) as $i => $subject)
                                            <li wire:key="subject-{{ $i }}-{{ md5($subject) }}" class="flex items-center gap-1 border border-line bg-surface-raised pl-2">
                                                <span class="t-num text-sm text-ink-muted">{{ $i + 1 }}.</span>
                                                <span class="text-body text-ink">{{ $subject }}</span>
                                                @if ($editable)
                                                    <button type="button" wire:click="moveSubject({{ $i }}, -1)" @disabled($i === 0) class="flex h-8 w-7 items-center justify-center text-ink-muted hover:text-copper-text disabled:opacity-30" aria-label="{{ __('Move :s up', ['s' => $subject]) }}">↑</button>
                                                    <button type="button" wire:click="removeSubject({{ $i }})" class="flex h-8 w-8 items-center justify-center text-ink-muted hover:text-error" aria-label="{{ __('Remove :s', ['s' => $subject]) }}">×</button>
                                                @endif
                                            </li>
                                        @empty
                                            <li class="text-sm text-ink-muted">{{ __('No subjects found for the class. Add them below.') }}</li>
                                        @endforelse
                                    </ol>
                                    @error('values.subjects')<p class="font-mono text-sm text-error">{{ $message }}</p>@enderror
                                    @if ($editable)
                                        <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
                                            <div class="sm:flex-1">
                                                <x-form.field name="newSubject" :label="__('Add a subject')" wire:model="newSubject" list="tc-subject-choices" wire:keydown.enter.prevent="addSubject" />
                                                <datalist id="tc-subject-choices">
                                                    @foreach ($subjectChoices as $choice)
                                                        <option value="{{ $choice }}"></option>
                                                    @endforeach
                                                </datalist>
                                            </div>
                                            <x-button variant="ghost" size="sm" wire:click="addSubject">{{ __('Add') }}</x-button>
                                        </div>
                                    @endif
                                    @break

                                @case('dob')
                                    <x-form.date :name="$field" :label="$label" :value="$values['dob'] ?? ''" range="lifetime" wire:model.live="{{ $field }}" required />
                                    <p class="text-sm text-ink-soft">{{ __('In words') }}: <span class="text-ink">{{ $dobWords ?? '—' }}</span></p>
                                    @break

                                @case('date')
                                    <x-form.date :name="$field" :label="$label" :value="$values[$item['key']] ?? ''" range="past" wire:model="{{ $field }}" required />
                                    @break

                                @case('long')
                                    <x-form.textarea :name="$field" :label="$label" rows="2" wire:model="{{ $field }}" />
                                    @break

                                @default
                                    <x-form.field :name="$field" :label="$label" wire:model="{{ $field }}" :required="$needed" />
                                    @if ($editable && $item['suggestions'] !== [])
                                        <div class="flex flex-wrap gap-2">
                                            @foreach ($item['suggestions'] as $suggestion)
                                                <button type="button" wire:click="$set('{{ $field }}', @js($suggestion))" class="t-label border border-line px-2 py-1 text-sm text-ink-soft transition-colors hover:border-copper hover:text-copper-text">{{ $suggestion }}</button>
                                            @endforeach
                                        </div>
                                    @endif
                            @endswitch
                        </div>
                    @endforeach
                </fieldset>
            @else
                {{-- An issued (or cancelled) TC: exactly what was printed. --}}
                <x-drawer.section :title="__('As printed')" cols="1">
                    <dl class="flex flex-col" data-guide="tc-v-printed">
                        @foreach (($print['items'] ?? []) as $item)
                            <div class="grid grid-cols-1 gap-1 border-b border-line-soft py-2 sm:grid-cols-[1fr_1fr] sm:gap-4">
                                <dt class="text-sm text-ink-muted">{{ $item['no'] }}. {{ $item['label'] }}</dt>
                                <dd class="text-body text-ink">
                                    @if (isset($item['list']))
                                        {{ collect($item['list'])->map(fn ($s, $i) => ($i + 1).'. '.$s)->implode('  ') ?: '—' }}
                                    @else
                                        {{ $item['value'] !== '' ? $item['value'] : '—' }}
                                        @if (! empty($item['words']))<span class="block text-sm text-ink-soft">({{ $item['words'] }})</span>@endif
                                    @endif
                                </dd>
                            </div>
                        @endforeach
                    </dl>
                </x-drawer.section>
                <p class="text-sm text-ink-muted">
                    {{ __('Issued on :date by :who.', ['date' => $tc->issued_at?->format('d/m/Y H:i'), 'who' => $tc->issuedBy?->name ?? '—']) }}
                    @if ($tc->dues_override_reason)
                        {{ __('Issued with :amount fees not paid: :reason', ['amount' => $money((float) $tc->dues_at_issue), 'reason' => $tc->dues_override_reason]) }}
                    @endif
                </p>
            @endif

            <x-slot:footer>
                @if ($tc->isDraft())
                    @if ($canEdit)
                        <x-button wire:click="confirmIssue" wire:loading.attr="disabled" wire:target="confirmIssue" data-guide="tc-d-issue">{{ __('Issue TC') }}</x-button>
                        <x-button variant="ghost" wire:click="save" wire:loading.attr="disabled" wire:target="save" data-guide="tc-d-save">
                            <span wire:loading.remove wire:target="save">{{ __('Save draft') }}</span>
                            <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                        </x-button>
                    @endif
                    <x-button variant="ghost" :href="route('students.tc.print', $tc->id)" target="_blank" data-guide="tc-d-preview">{{ __('Preview') }}</x-button>
                    @if ($canEdit)
                        <x-button variant="ghost" wire:click="refill" data-guide="tc-d-refill" wire:confirm="{{ __('Fill every item again from the student’s record? What you typed in items 17 to 23 stays.') }}">{{ __('Fill again from record') }}</x-button>
                    @endif
                    <span wire:dirty class="t-overline self-center text-warning">{{ __('Not saved yet') }}</span>
                    @if ($canDelete)
                        <div class="ml-auto">
                            <x-button variant="ghost-danger" wire:click="$set('confirmingDiscard', true)" data-guide="tc-d-delete">{{ __('Delete draft') }}</x-button>
                        </div>
                    @endif
                @elseif ($tc->isIssued())
                    <x-button :href="route('students.tc.print', $tc->id)" target="_blank" data-guide="tc-v-print">{{ __('Print') }}</x-button>
                    @if ($canDelete)
                        <div class="ml-auto">
                            <x-button variant="ghost-danger" wire:click="confirmCancel({{ $tc->id }})" data-guide="tc-v-cancel">{{ __('Cancel TC') }}</x-button>
                        </div>
                    @endif
                @endif
            </x-slot:footer>
        </x-drawer>

        @if ($confirmingIssue)
            <x-confirm
                :title="__('Issue TC no. :n?', ['n' => $nextNumber])"
                :body="__(':name will be marked Transferred and taken off the :class list. The TC gets a number and cannot be changed later. If there is a mistake, you must cancel it and issue a new one.', ['name' => $student->fullName(), 'class' => $tc->schoolClass?->name ?? __('class')])"
                :confirm="__('Issue TC')"
                action="issue"
                cancel="$set('confirmingIssue', false)"
                variant="primary"
            >
                <div class="mt-4">
                    <x-button @click="$dispatch('guide-start', { id: 'transfer-certificates-issue' })" variant="ghost" size="sm" dusk="show-me-how-transfer-certificates-issue">{{ __('Show me how') }}</x-button>
                </div>
                <x-guide id="transfer-certificates-issue" :steps="$guides['issue']" :only="true" />
                @if ($dues > 0)
                    <div class="mt-4 flex flex-col gap-3 border-l-[3px] border-l-error bg-error-fill px-4 py-3" data-guide="tc-i-dues">
                        <p class="text-body text-ink">{{ __(':amount in fees is due.', ['amount' => $money($dues)]) }}</p>
                        @can(\App\Services\TransferCertificateService::DUES_OVERRIDE)
                            <x-form.textarea name="overrideReason" :label="__('Why are you issuing it before the fees are paid?')" rows="2" wire:model="overrideReason" required />
                        @else
                            <p class="text-sm text-ink-soft">{{ __('Collect the fees first. Until then the TC cannot be issued.') }}</p>
                        @endcan
                    </div>
                @endif
            </x-confirm>
        @endif

        @if ($confirmingDiscard)
            <x-confirm
                :title="__('Delete this draft?')"
                :body="__('The draft TC of :name will be deleted. It had no number and was never issued, so nothing is lost from the list.', ['name' => $student->fullName()])"
                :confirm="__('Delete draft')"
                action="discard"
                cancel="$set('confirmingDiscard', false)"
            >
                <div class="mt-4">
                    <x-button @click="$dispatch('guide-start', { id: 'transfer-certificates-discard' })" variant="ghost" size="sm" dusk="show-me-how-transfer-certificates-discard">{{ __('Show me how') }}</x-button>
                </div>
                <x-guide id="transfer-certificates-discard" :steps="$guides['discard']" :only="true" />
            </x-confirm>
        @endif
    @endif

    @if ($cancelling)
        <x-confirm
            :title="__('Cancel TC no. :n?', ['n' => $cancelling->number])"
            :body="__('TC :n of :name will be marked cancelled and cannot be printed again. Its number is never given to another TC. :name comes back on the class list with their old status.', ['n' => $cancelling->number, 'name' => $cancelling->student?->fullName()])"
            :confirm="__('Cancel TC')"
            action="cancelTc"
            cancel="$set('cancellingId', null)"
        >
            <div class="mt-4">
                <x-button @click="$dispatch('guide-start', { id: 'transfer-certificates-cancel' })" variant="ghost" size="sm" dusk="show-me-how-transfer-certificates-cancel">{{ __('Show me how') }}</x-button>
            </div>
            <x-guide id="transfer-certificates-cancel" :steps="$guides['cancel']" :only="true" />
            <div class="mt-4" data-guide="tc-c-reason">
                <x-form.textarea name="cancelReason" :label="__('Reason')" rows="2" wire:model="cancelReason" required />
            </div>
        </x-confirm>
    @endif
</div>
