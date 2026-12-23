@php
    $n = fn ($v) => $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
    $statusChip = fn (string $status) => match ($status) {
        'PASS' => 'bg-success-fill text-success',
        'COMPARTMENT' => 'bg-warning-fill text-warning',
        'FAIL', 'NOT_ELIGIBLE' => 'bg-error-fill text-error',
        default => 'bg-surface-sunk text-ink-muted',
    };
    // Settings -> Permissions, on top of results.manage: what is not allowed is not drawn.
    $canAdd = $canManage && Gate::allows('exams.results:add');
    $canEdit = Gate::allows('exams.results:edit');
    $canDelete = $canManage && Gate::allows('exams.results:delete');
@endphp

<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Results')"
        :subtitle="__('Each result is made from the exams you choose, weighted as you say. Make it once the marks are in, check the tabulation, then publish it and print the report cards.')"
    >
        <x-slot:actions>
            @if ($canManage && $editingId === null)
                <x-button variant="ghost" :href="route('exams.report-card-designs')" wire:navigate>{{ __('Report card designs') }}</x-button>
                @if ($canAdd)
                    <x-button wire:click="compose">{{ __('Add result') }}</x-button>
                @endif
            @endif
        </x-slot:actions>
    </x-page-header>

    {{-- ============================================================ form --}}
    @if ($editingId !== null)
        <x-card :lift="false" wire:key="result-form-{{ $editingId }}" :title="$editingId ? __('Edit result') : __('Add a result')" tone="raised" accent="amber">
            <div class="flex flex-col gap-6">
                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-4">
                    <x-form.field name="form.name" wire:model="form.name" :label="__('Name')" :helper="__('Term 1, Annual')" required />
                    <x-form.field name="form.report_title" wire:model="form.report_title" :label="__('Report card heading')" :helper="__('Annual Report Card 2026-27 — the name if empty')" />
                    {{-- Which design the cards print in; the school's default when none is chosen. --}}
                    <div class="flex flex-col gap-1">
                        <x-form.select name="form.design" wire:model="form.design" keyed :label="__('Report card design')"
                            :placeholder="($designs->firstWhere('is_default', true)?->name ?? __('Standard')).' — '.__('the default')"
                            :options="$designs->mapWithKeys(fn ($d) => [$d->id => $d->name])->all()" />
                        <a href="{{ route('exams.report-card-designs') }}" wire:navigate class="t-label self-start text-sm text-copper-text hover:text-copper">{{ __('Make or change designs') }} ›</a>
                    </div>
                    <x-form.field name="form.compartment_limit" wire:model="form.compartment_limit" inputmode="numeric" :label="__('Compartment up to')"
                        :helper="__('Subjects a student may fail and still get a compartment. Empty: none')" />
                    <x-form.field name="form.min_attendance" wire:model="form.min_attendance" inputmode="numeric" :label="__('Attendance needed (%)')"
                        :helper="__('Below this a student is not eligible. Empty: no rule')" />
                </div>

                <fieldset class="flex flex-col gap-3 border-t border-line-soft pt-5">
                    <legend class="t-overline mb-1 text-ink-muted">{{ __('Exams and their weight') }} <span class="text-error" aria-hidden="true">*</span></legend>
                    <p class="text-sm text-ink-muted">{{ __('Give a weight to each exam this result is made from — Term 1 40 and Term 2 60, or one exam at 100. Leave the others empty.') }}</p>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        @forelse ($exams as $exam)
                            <label class="flex items-center justify-between gap-3 border border-line px-3 py-2" wire:key="w-{{ $exam->id }}">
                                <span class="min-w-0">
                                    <span class="block truncate font-medium text-ink">{{ $exam->name }}</span>
                                    <span class="block text-sm text-ink-muted">{{ $exam->dateLabel() }}</span>
                                </span>
                                <span class="flex shrink-0 items-center gap-1">
                                    <input type="text" inputmode="decimal" wire:model="form.exams.{{ $exam->id }}" class="u-input t-num h-10 w-20 text-center" aria-label="{{ __('Weight of :exam', ['exam' => $exam->name]) }}" />
                                    <span class="text-sm text-ink-muted">%</span>
                                </span>
                            </label>
                        @empty
                            <p class="text-sm text-ink-muted">{{ __('No exams this session yet.') }}</p>
                        @endforelse
                    </div>
                    @error('form.exams') <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p> @enderror
                </fieldset>

                <fieldset class="flex flex-col gap-3 border-t border-line-soft pt-5">
                    <div class="flex flex-wrap items-baseline justify-between gap-3">
                        <legend class="t-overline text-ink-muted">{{ __('Classes') }} <span class="text-error" aria-hidden="true">*</span></legend>
                        <span class="flex gap-4">
                            <button type="button" wire:click="allClasses(true)" class="t-label text-copper-text hover:text-copper">{{ __('All') }}</button>
                            <button type="button" wire:click="allClasses(false)" class="t-label text-ink-muted hover:text-ink">{{ __('None') }}</button>
                        </span>
                    </div>
                    <div class="grid grid-cols-2 gap-x-4 gap-y-2 sm:grid-cols-4 xl:grid-cols-6">
                        @foreach ($classes as $schoolClass)
                            <label class="flex cursor-pointer items-center gap-2 text-body text-ink">
                                <input type="checkbox" value="{{ $schoolClass->id }}" wire:model="form.classes" class="h-4 w-4 accent-copper" />
                                {{ $schoolClass->name }}
                            </label>
                        @endforeach
                    </div>
                    @error('form.classes') <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p> @enderror
                </fieldset>

                <p class="border-l-[3px] border-l-copper bg-surface-sunk px-4 py-3 text-sm leading-6 text-ink-soft">
                    {{ __('How it is worked out: each subject’s marks and maximum are the weighted averages of its exams; a student passes when every subject with a pass mark reaches it. Subjects graded directly, and subjects without a pass mark, do not decide it. Grades come from Grade scales; how many subjects the total counts comes from Board rules.') }}
                </p>

                <div class="flex flex-wrap gap-3">
                    <x-button wire:click="save" wire:loading.attr="disabled">{{ $editingId ? __('Save') : __('Add result') }}</x-button>
                    <x-button variant="ghost" wire:click="cancel">{{ __('Cancel') }}</x-button>
                </div>
            </div>
        </x-card>
    @endif

    {{-- ====================================================== tabulation --}}
    @if ($setup)
        <x-card :lift="false" tone="raised" accent="copper" :title="$setup->name" wire:key="tab-{{ $setup->id }}">
            <x-slot:action>
                <span class="flex flex-wrap items-center gap-2">
                    <span @class(['t-label px-2 py-1', 'bg-success-fill text-success' => $setup->isPublished(), 'bg-warning-fill text-warning' => ! $setup->isPublished()])>
                        {{ $setup->isPublished() ? __('Published') : __('Not published') }}
                    </span>
                    <x-button variant="ghost" size="sm" wire:click="close">{{ __('Close') }}</x-button>
                </span>
            </x-slot:action>

            <div class="flex flex-col gap-5">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:gap-5">
                        <div class="sm:w-56" wire:key="tab-class-{{ $setup->id }}">
                            <x-form.select name="classId" :label="__('Class')" keyed wire:model.live="classId"
                                :options="$tabClasses" />
                        </div>
                        @if (count($sections) > 1 || $mustPickSection)
                            <div class="sm:w-48" wire:key="tab-section-{{ $setup->id }}-{{ $classId }}">
                                <x-form.select name="sectionId" :label="__('Section')" keyed wire:model.live="sectionId" :placeholder="$mustPickSection ? __('Choose a section') : __('All sections')"
                                    :options="collect($sections)->all()" />
                            </div>
                        @endif
                    </div>
                    @if ($rows->isNotEmpty())
                        <span class="flex flex-wrap items-center gap-2">
                            {{-- The office's own sheets: the class on one page,
                                 and the whole year on one line a student. --}}
                            <x-button variant="ghost" size="sm" target="_blank"
                                :href="route('exams.results.tabulation', ['setup' => $setup->id, 'class' => $classId, 'section' => $sectionId])">
                                {{ __('Tabulation sheet') }}
                            </x-button>
                            <x-button variant="ghost" size="sm" target="_blank"
                                :href="route('exams.results.consolidated', ['class' => $classId, 'section' => $sectionId])">
                                {{ __('Consolidated') }}
                            </x-button>
                            <x-button variant="ghost" size="sm" wire:click="prepareCards" wire:loading.attr="disabled" wire:target="prepareCards">
                                {{ __('All report cards (PDF)') }}
                            </x-button>
                        </span>
                    @endif
                </div>

                {{-- Files the queue is building, or has built. --}}
                @if ($files->isNotEmpty())
                    <div class="flex flex-col gap-3 border border-line-soft bg-surface-raised p-4"
                        @if ($files->contains(fn ($f) => $f->isWaiting())) wire:poll.5s @endif>
                        <p class="t-overline text-ink-muted">{{ __('Report card files') }}</p>
                        <ul class="flex flex-col divide-y divide-line-soft">
                            @foreach ($files as $file)
                                <li class="flex flex-col gap-2 py-2 sm:flex-row sm:items-center sm:justify-between" wire:key="file-{{ $file->id }}">
                                    <span class="min-w-0">
                                        <span class="block truncate text-body text-ink">{{ $file->label }}</span>
                                        <span class="block text-sm text-ink-muted">
                                            {{ $file->created_at->format('d/m/Y H:i') }}
                                            @if ($file->pages) · {{ trans_choice('{1}1 card|[2,*]:count cards', $file->pages, ['count' => $file->pages]) }} @endif
                                            @if ($file->sizeLabel()) · {{ $file->sizeLabel() }} @endif
                                            @if ($file->error) · <span class="text-error">{{ $file->error }}</span> @endif
                                        </span>
                                    </span>
                                    <span class="flex shrink-0 items-center gap-3">
                                        <span @class([
                                            't-label px-2 py-1',
                                            'bg-success-fill text-success' => $file->isReady(),
                                            'bg-warning-fill text-warning' => $file->isWaiting(),
                                            'bg-error-fill text-error' => $file->status === 'FAILED',
                                            'bg-surface-sunk text-ink-muted' => $file->hasExpired() && $file->status !== 'FAILED',
                                        ])>{{ $file->statusLabel() }}</span>
                                        @if ($file->isReady())
                                            <x-button variant="ghost" size="sm" target="_blank"
                                                :href="\Illuminate\Support\Facades\URL::temporarySignedRoute('exams.results.file', now()->addMinutes(30), ['file' => $file->id])">
                                                {{ __('Download') }}
                                            </x-button>
                                        @endif
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                        <p class="text-sm text-ink-muted">{{ __('Files are built in the background and kept for a week. A link lasts 30 minutes.') }}</p>
                    </div>
                @endif

                @if (! $setup->isGenerated())
                    <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('Not made yet. Make the results once the marks are in.') }}</p>
                @elseif ($mustPickSection)
                    <p class="border-l-[3px] border-l-copper bg-surface-tint px-5 py-3 text-body text-ink-soft">{{ __('Now choose the section.') }}</p>
                @elseif ($rows->isEmpty())
                    <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('No results for this class.') }}</p>
                @else
                    @php $counts = $rows->countBy('status'); @endphp
                    <div class="flex flex-wrap gap-2">
                        @foreach ($statuses as $code => $label)
                            @if ($counts->get($code))
                                <span class="t-label px-2.5 py-1 {{ $statusChip($code) }}">{{ $label }} · <span class="t-num">{{ $counts->get($code) }}</span></span>
                            @endif
                        @endforeach
                    </div>

                    @if ($summary)
                        @include('livewire.exams.partials.class-summary', ['summary' => $summary, 'n' => $n])
                    @endif

                    <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                        <table class="w-full border-collapse text-body md:min-w-[var(--tab-min)]" style="--tab-min: {{ 34 + $columns->count() * 6 }}rem" data-stack data-pin="1">
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <x-sort-header column="name" :label="__('Student')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted md:pl-6" />
                                    @foreach ($columns as $col)
                                        <th class="t-overline px-2 py-3 text-center font-medium text-ink-muted" title="{{ $col['name'] }}">{{ $col['code'] }}@if ($col['type'])<span class="block text-sm font-normal normal-case">{{ $col['type'] }}</span>@endif</th>
                                    @endforeach
                                    <x-sort-header column="total" :label="__('Total')" :sort="$sort" :dir="$dir" align="right" class="px-3 py-3 text-right text-ink-muted" />
                                    <x-sort-header column="percent" label="%" :sort="$sort" :dir="$dir" align="right" class="px-3 py-3 text-right text-ink-muted" />
                                    <x-sort-header column="rank" :label="__('Rank')" :sort="$sort" :dir="$dir" class="px-3 py-3 text-ink-muted" />
                                    <x-sort-header column="result" :label="__('Result')" :sort="$sort" :dir="$dir" class="px-3 py-3 text-ink-muted" />
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted md:pr-6">{{ __('Remark') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    @php $lines = collect($row->subjects)->keyBy('id'); @endphp
                                    <tr wire:key="res-{{ $row->id }}" class="u-row border-b border-line-soft align-top">
                                        <td class="px-4 py-3 md:pl-6" data-cell="identity">
                                            <span class="block font-medium text-ink">{{ $row->student?->fullName() }} <x-rte-badge :student="$row->student" class="ml-1" /></span>
                                            <span class="flex flex-wrap items-center gap-x-3 text-sm text-ink-muted">
                                                <span>{{ $row->section ? __('Section :s', ['s' => $row->section->name]) : '' }}</span>
                                                @if ($row->attendance_percent !== null)
                                                    <span>{{ __('Attendance :p%', ['p' => $n($row->attendance_percent)]) }}</span>
                                                @endif
                                                <a href="{{ route('exams.results.card', $row) }}" target="_blank" class="t-label text-copper-text hover:text-copper">{{ __('Report card') }} ↗</a>
                                            </span>
                                        </td>
                                        @foreach ($columns as $col)
                                            @php $line = $lines->get($col['id']); @endphp
                                            <td class="px-2 py-3 text-center" data-label="{{ $col['name'].' ('.collect([$col['code'], $col['type']])->filter()->implode(' · ').')' }}">
                                                @if (! $line)
                                                    <span class="text-line-strong">·</span>
                                                @elseif ($line['graded'])
                                                    <span class="font-medium text-ink">{{ $line['absent'] ? __('AB') : ($line['grade'] ?? '—') }}</span>
                                                @else
                                                    {{-- One wrapper: a stacked card's cell is a two-column grid,
                                                         and two loose spans would take two rows. --}}
                                                    <span>
                                                    <span @class(['t-num md:block', 'text-error font-medium' => $line['passed'] === false, 'text-warning' => ! $line['complete'], 'text-ink' => $line['passed'] !== false && $line['complete']])>
                                                        {{ $line['complete'] ? $n($line['obtained']) : __('missing') }}@if (($line['counted'] ?? true) === false)<span class="text-ink-muted" title="{{ __('Not counted in the total — best of the subjects only') }}">*</span>@endif
                                                    </span>
                                                    @if ($line['grade'])
                                                        <span class="ml-2 text-sm text-ink-muted md:ml-0 md:block">{{ $line['grade'] }}</span>
                                                    @endif
                                                    </span>
                                                @endif
                                            </td>
                                        @endforeach
                                        <td class="t-num px-3 py-3 text-right" data-label="{{ __('Total') }}"><span>{{ $n($row->obtained) }}<span class="text-ink-muted">/{{ $n($row->max) }}</span></span></td>
                                        <td class="t-num px-3 py-3 text-right font-medium" data-label="%"><span>{{ $row->percent !== null ? $n($row->percent) : '—' }}
                                            @if ($row->grade) <span class="ml-2 text-sm font-normal text-ink-muted md:ml-0 md:block">{{ $row->grade }}</span> @endif
                                        </span></td>
                                        <td class="t-num px-3 py-3" data-label="{{ __('Rank') }}"><span>{{ $row->rank ?? '—' }}
                                            @if ($row->section_rank && $row->section_rank !== $row->rank)
                                                <span class="ml-2 text-sm text-ink-muted md:ml-0 md:block">{{ __('section :n', ['n' => $row->section_rank]) }}</span>
                                            @endif
                                        </span></td>
                                        <td class="px-3 py-3" data-label="{{ __('Result') }}">
                                            <span class="t-label px-2 py-0.5 whitespace-nowrap {{ $statusChip($row->status) }}">{{ $row->statusLabel() }}</span>
                                            @if ($row->failed_subjects)
                                                <span class="block text-sm text-ink-muted">{{ trans_choice('{1}1 subject|[2,*]:count subjects', $row->failed_subjects, ['count' => $row->failed_subjects]) }}</span>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 md:pr-6" data-label="{{ __('Remark') }}">
                                            @if (! $setup->isPublished() && $canRemarkFor($row))
                                                <div class="flex w-full min-w-0 flex-col items-stretch gap-2 sm:flex-row sm:items-start md:min-w-[14rem]">
                                                    <textarea rows="2" maxlength="500" wire:model="remarks.{{ $row->id }}" class="u-input w-full text-sm"
                                                        aria-label="{{ __('Remark for :name', ['name' => $row->student?->fullName()]) }}"></textarea>
                                                    <button type="button" wire:click="saveRemark({{ $row->id }})" class="t-label shrink-0 self-start text-sm text-copper-text hover:text-copper sm:pt-2">{{ __('Save') }}</button>
                                                </div>
                                                @error("remarks.{$row->id}") <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                                            @else
                                                <span class="text-sm text-ink-soft">{{ $row->getAttribute('remark') ?: '—' }}</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </x-card>
    @endif

    {{-- ============================================================ list --}}
    @if ($setups->isEmpty() && $editingId === null)
        <div class="flex flex-col items-start gap-4 border border-dashed border-line bg-surface-raised px-6 py-10">
            <p class="t-overline text-ink-muted">{{ __('No results yet') }}</p>
            <p class="text-body leading-6 text-ink-soft">{{ __('Add a result — say Term 1 from the Half Yearly exam, or Annual from both terms — then make it once the marks are in.') }}</p>
            @if ($canAdd)
                <x-button size="sm" wire:click="compose">{{ __('Add result') }}</x-button>
            @endif
        </div>
    @else
        <div class="grid grid-cols-1 gap-6 xl:grid-cols-2 xl:items-start">
            @foreach ($setups as $s)
                <x-card wire:key="setup-{{ $s->id }}" :title="$s->name" tone="raised" :accent="$s->isPublished() ? 'copper' : 'amber'" class="u-lift">
                    <x-slot:action>
                        <span @class([
                            't-label px-2 py-1',
                            'bg-success-fill text-success' => $s->isPublished(),
                            'bg-warning-fill text-warning' => ! $s->isPublished() && $s->isGenerated(),
                            'bg-surface-sunk text-ink-muted' => ! $s->isGenerated(),
                        ])>
                            {{ $s->isPublished() ? __('Published') : ($s->isGenerated() ? __('Made, not published') : __('Not made yet')) }}
                        </span>
                    </x-slot:action>

                    <div class="flex flex-col gap-4">
                        <p class="-mt-2 text-sm text-ink-muted">
                            {{ $s->exams->whereNull('school_class_id')->map(fn ($e) => $e->exam?->name.' '.rtrim(rtrim((string) $e->weight, '0'), '.').'%')->join(' + ') }}
                        </p>
                        <p class="text-sm text-ink-soft">{{ $s->classes->pluck('name')->join(', ') }}</p>
                        <dl class="grid grid-cols-3 border-y border-line-soft py-3 text-center">
                            <div><dt class="t-overline text-ink-muted">{{ __('Results') }}</dt><dd class="t-num text-heading text-ink">{{ $s->results_count }}</dd></div>
                            <div><dt class="t-overline text-ink-muted">{{ __('Compartment') }}</dt><dd class="t-num text-heading text-ink">{{ $s->compartment_limit ?? '—' }}</dd></div>
                            <div><dt class="t-overline text-ink-muted">{{ __('Attendance') }}</dt><dd class="t-num text-heading text-ink">{{ $s->min_attendance ? $s->min_attendance.'%' : '—' }}</dd></div>
                        </dl>
                        @if ($s->generated_at)
                            <p class="text-sm text-ink-muted">
                                {{ __('Made on :date by :name', ['date' => $s->generated_at->format('d/m/Y H:i'), 'name' => $s->generatedBy?->name ?? __('someone')]) }}
                                @if ($s->published_at) · {{ __('published :date', ['date' => $s->published_at->format('d/m/Y')]) }} @endif
                            </p>
                        @endif

                        <div class="flex flex-wrap gap-2">
                            @if ($s->isGenerated())
                                <x-button size="sm" :active="$setupId === $s->id" wire:click="open({{ $s->id }})">{{ __('Open') }}</x-button>
                            @endif
                            @if ($canManage && $canEdit)
                                @if ($s->isPublished())
                                    <x-button variant="ghost" size="sm" wire:click="unpublish({{ $s->id }})"
                                        wire:confirm="{{ __('Unpublish :name? It can then be made again and changed.', ['name' => $s->name]) }}">{{ __('Unpublish') }}</x-button>
                                @else
                                    <x-button variant="ghost" size="sm" wire:click="generate({{ $s->id }})" wire:loading.attr="disabled" wire:target="generate({{ $s->id }})"
                                        wire:confirm="{{ $s->isGenerated() ? __('Make :name again from the marks as they are now? Remarks are kept.', ['name' => $s->name]) : __('Make :name from the marks as they are now?', ['name' => $s->name]) }}">
                                        {{ $s->isGenerated() ? __('Make again') : __('Make results') }}
                                    </x-button>
                                    @if ($s->isGenerated())
                                        <x-button variant="ghost" size="sm" wire:click="publish({{ $s->id }})"
                                            wire:confirm="{{ __('Publish :name? It is then read-only until unpublished.', ['name' => $s->name]) }}">{{ __('Publish') }}</x-button>
                                    @endif
                                    <x-button variant="ghost" size="sm" :active="$editingId === $s->id" wire:click="edit({{ $s->id }})">{{ __('Edit') }}</x-button>
                                @endif
                            @endif
                            @if ($canDelete && ! $s->isPublished())
                                <x-button variant="ghost-danger" size="sm" wire:click="$set('confirmingDelete', {{ $s->id }})">{{ __('Delete') }}</x-button>
                            @endif
                        </div>
                    </div>
                </x-card>
            @endforeach
        </div>
    @endif

    @if ($confirming && $canDelete)
        <x-confirm
            :title="__('Remove this result?')"
            :body="__('“:name” and every result made from it will be removed. Remarks go too.', ['name' => $confirming->name])"
            :confirm="__('Remove')"
            action="delete"
            cancel="$set('confirmingDelete', null)"
        />
    @endif
</div>
