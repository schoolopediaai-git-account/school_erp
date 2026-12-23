{{--
 | Character certificates (M14-04), kept simple (owner, 2026-12-12).
 |
 | Top: the counts. Then "Issue a certificate" - pick the Class and Section,
 | press Issue beside a student - and the register, to search later. Issuing
 | opens the side panel: conduct, dates, the wording and the last line for
 | this one certificate, and the preview is exactly what will print. An
 | issued certificate offers Print, Edit (same number) and Cancel.
--}}
@php
    $canAdd = Gate::allows('students.character:add');
    $canEdit = Gate::allows('students.character:edit');
    $canDelete = Gate::allows('students.character:delete');
    $badge = [
        'ISSUED' => 'bg-success-fill text-success',
        'CANCELLED' => 'bg-surface-sunk text-ink-muted',
    ];
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Character certificates')"
        :subtitle="__('Pick the class and section, then press Issue beside the student. Every certificate is saved in the list below, to find and print later.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="character-certificates" :steps="$guides['page']" />

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3" data-guide="cc-counts">
        <x-stat :label="__('This session')" :value="$counts['session']" :meta="__('Issued and not cancelled')" icon="register" accent="copper" :index="0"
            :note="__('Certificates given out this session that are still valid.')" />
        <x-stat :label="__('Issued')" :value="$counts['ISSUED']" :meta="__('Given out, still valid')" icon="register" accent="amber" :index="1"
            :href="route('students.character', ['status' => 'ISSUED'])"
            :click="$status === 'ISSUED' ? '$set(\'status\', \'\')' : '$set(\'status\', \'ISSUED\')'" :picked="$status === 'ISSUED'"
            :note="__('Certificates given to students this session.')" />
        <x-stat :label="__('Cancelled')" :value="$counts['CANCELLED']" :meta="__('Their numbers are never used again')" icon="register" accent="stone" :index="2"
            :href="route('students.character', ['status' => 'CANCELLED'])"
            :click="$status === 'CANCELLED' ? '$set(\'status\', \'\')' : '$set(\'status\', \'CANCELLED\')'" :picked="$status === 'CANCELLED'"
            :note="__('Certificates taken back this session. Press to list them.')" />
    </div>

    @if ($canAdd)
        {{-- ------------------------------------------------ one student --}}
        <x-card :lift="false" tone="raised" accent="copper" data-guide="cc-find">
            <div class="flex flex-col gap-5">
                <h2 class="t-title text-xl">{{ __('Issue a certificate') }}</h2>

                <div class="flex flex-col gap-4 sm:flex-row sm:flex-wrap sm:items-start">
                    <x-form.select name="findClass" :label="__('Class')" :options="$activeClasses" :placeholder="__('Pick a class')" class="sm:w-44" wire:model.live="findClass" />
                    <x-form.select
                        name="findSection"
                        :label="__('Section')"
                        :options="$findSections"
                        keyed
                        :placeholder="$findClass ? __('All sections') : __('Pick a class first')"
                        :disabled="! $findClass"
                        class="sm:w-44"
                        wire:model.live="findSection"
                    />
                </div>

                @if ($matches->isNotEmpty())
                    <ul class="flex flex-col border-t border-line-soft">
                        @foreach ($matches as $match)
                            @php $live = $match->liveCertificate; @endphp
                            <li wire:key="match-{{ $match->id }}" @if ($loop->first) data-guide="cc-match" @endif class="flex flex-wrap items-center gap-3 border-b border-line-soft py-3 pr-2 sm:flex-nowrap">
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
                                @if ($live)
                                    <x-button variant="ghost" size="sm" wire:click="open({{ $live->id }})">{{ __('Certificate :number', ['number' => $live->number]) }}</x-button>
                                @else
                                    <x-button size="sm" wire:click="start({{ $match->id }})" wire:loading.attr="disabled" wire:target="start({{ $match->id }})">
                                        <span wire:loading.remove wire:target="start({{ $match->id }})">{{ __('Issue') }}</span>
                                        <span wire:loading wire:target="start({{ $match->id }})">{{ __('Opening…') }}</span>
                                    </x-button>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @elseif ($findClass)
                    <p class="border-t border-line-soft pt-4 text-body text-ink-muted">{{ __('No students in this class this session.') }}</p>
                @endif
            </div>
        </x-card>

    @endif

    {{-- ------------------------------------------------ the register --}}
    <x-card tone="raised" accent="copper" :lift="false" data-guide="cc-register">
        <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 lg:flex-row lg:items-end lg:gap-6" data-guide="cc-filters">
            <div class="lg:max-w-xs lg:flex-1">
                <x-form.field name="search" :label="__('Search')" :placeholder="__('No., name or admission no.')" wire:model.live.debounce.300ms="search" />
            </div>
            <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 sm:gap-6">
                <x-form.select name="status" :label="__('Status')" :options="\App\Models\CharacterCertificate::statusLabels()" keyed :placeholder="__('All')" class="lg:w-40" wire:model.live="status" />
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
                <p class="t-overline text-ink-muted">{{ __('No character certificates') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    @if ($search !== '' || $status !== '' || $class)
                        {{ __('Nothing found with these filters. Clear them to see the full list.') }}
                    @elseif ($canAdd)
                        {{ __('None issued yet. Find a student above and press Issue, or issue to a whole class.') }}
                    @else
                        {{ __('None issued yet.') }}
                    @endif
                </p>
            </div>
        @else
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $register->hasPages()])>
                <table class="w-full min-w-[48rem] border-collapse text-body" data-stack data-pin="2" style="--pin-offset: 7rem">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <x-sort-header column="number" :label="__('No.')" :sort="$sort" :dir="$dir" class="w-[7rem] px-6 py-3 text-ink-muted" />
                            <x-sort-header column="student" :label="__('Student')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="class" :label="__('Class')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="status" :label="__('Status')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="issued" :label="__('Issued on')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Printed') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($register as $row)
                            <tr wire:key="cc-{{ $row->id }}" wire:click="open({{ $row->id }})" @class([
                                'u-row cursor-pointer border-b border-line-soft last:border-0',
                                'bg-surface-tint' => $certificateId === $row->id,
                            ])>
                                <td class="t-num w-[7rem] px-6 py-3 whitespace-nowrap text-ink" data-label="{{ __('No.') }}">{{ $row->number }}</td>
                                <td class="px-4 py-3" data-cell="identity">
                                    <button type="button" wire:click.stop="open({{ $row->id }})" class="text-left font-medium text-ink transition-colors hover:text-copper-text">
                                        {{ $row->student?->fullName() ?? '—' }}
                                    </button> <x-rte-badge :student="$row->student" class="ml-1" />
                                    <span class="t-num block text-sm text-ink-muted">{{ $row->student?->admission_no }}</span>
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap text-ink" data-label="{{ __('Class') }}">
                                    {{ $row->schoolClass?->name ?? '—' }}@if ($row->section) / {{ $row->section->name }}@endif
                                    <span class="t-num block text-sm text-ink-muted">{{ $row->academicSession?->name }}</span>
                                </td>
                                <td class="px-4 py-3" data-label="{{ __('Status') }}">
                                    <span class="t-overline px-2 py-1 {{ $badge[$row->status] ?? '' }}">{{ $row->statusLabel() }}</span>
                                </td>
                                <td class="t-num px-4 py-3 whitespace-nowrap text-ink-muted" data-label="{{ __('Issued on') }}">{{ $row->issue_date?->format('d/m/Y') }}</td>
                                <td class="px-4 py-3 text-sm text-ink-muted" data-label="{{ __('Printed') }}">
                                    @if ($row->first_printed_at)
                                        {{ $row->reprint_count > 0 ? trans_choice('{1}Printed again once|[2,*]Printed again :count times', $row->reprint_count, ['count' => $row->reprint_count]) : __('Once') }}
                                    @else
                                        {{ __('Not yet') }}
                                    @endif
                                </td>
                                <td class="px-6 py-3" data-cell="actions" x-on:click.stop @if ($loop->first) data-guide="cc-row-actions" @endif>
                                    <div class="flex items-center justify-end">
                                        <x-row-actions :actions="[
                                            ['label' => __('View'), 'click' => 'open('.$row->id.')'],
                                            $row->status === 'CANCELLED' ? null : ['label' => $row->first_printed_at ? __('Print again') : __('Print'), 'href' => route('students.character.print', $row->id), 'navigate' => false],
                                            $row->status === 'ISSUED' ? ['label' => __('Cancel certificate'), 'click' => 'confirmCancel('.$row->id.')', 'danger' => true, 'can' => 'students.character:delete'] : null,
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

    {{-- =============================================== issuing one --}}
    @if ($student && $preview)
        <x-drawer wire:key="cc-drawer" close="close" :label="__('Character certificate for :name', ['name' => $student->fullName()])" :wide="true">
            <x-slot:header>
                <div class="flex items-center gap-4">
                    <x-student-link :student="$student"><x-person-photo :person="$student" size="md" /></x-student-link>
                    <div class="min-w-0">
                        <p class="t-overline text-ink-muted">{{ __('Adm. no') }} <span class="t-num">{{ $student->admission_no }}</span></p>
                        <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink"><x-student-link :student="$student" /></h2>
                        <p class="pt-2 text-sm text-ink-soft" data-guide="cc-n-number">{{ __('Gets no. :n when issued', ['n' => $nextNumber]) }}</p>
                    </div>
                </div>
                <div class="mt-3">
                    <x-button @click="$dispatch('guide-start', { id: 'character-certificates-new' })" variant="ghost" size="sm" dusk="show-me-how-character-certificates-new">{{ __('Show me how') }}</x-button>
                </div>
            </x-slot:header>

            <x-guide id="character-certificates-new" :steps="$guides['new']" :only="true" />

            @include('livewire.students.partials.certificate-form', ['preview' => $preview])

            <x-slot:footer>
                <x-button wire:click="confirmIssue" wire:loading.attr="disabled" wire:target="confirmIssue" data-guide="cc-n-issue">{{ __('Issue certificate') }}</x-button>
                <x-button variant="ghost" wire:click="close" data-guide="cc-n-close">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>

        @if ($confirmingIssue)
            <x-confirm
                :title="__('Issue character certificate no. :n?', ['n' => $nextNumber])"
                :body="__('The certificate of :name gets no. :n and is saved exactly as the preview shows. You can change it later with Edit. The number stays the same.', ['name' => $student->fullName(), 'n' => $nextNumber])"
                :confirm="__('Issue certificate')"
                action="issue"
                cancel="$set('confirmingIssue', false)"
                variant="primary"
            >
                <div class="mt-4">
                    <x-button @click="$dispatch('guide-start', { id: 'character-certificates-confirm' })" variant="ghost" size="sm" dusk="show-me-how-character-certificates-confirm">{{ __('Show me how') }}</x-button>
                </div>
                <x-guide id="character-certificates-confirm" :steps="$guides['confirm']" :only="true" />
            </x-confirm>
        @endif
    @endif

    {{-- =============================================== an issued one --}}
    @if ($open)
        @php $print = $open->data; @endphp
        <x-drawer wire:key="cc-drawer" close="close" :label="__('Character certificate :number', ['number' => $open->number])" :wide="true">
            <x-slot:header>
                <div class="flex items-center gap-4">
                    @if ($open->student)
                        <x-student-link :student="$open->student"><x-person-photo :person="$open->student" size="md" /></x-student-link>
                    @endif
                    <div class="min-w-0">
                        <p class="t-overline text-ink-muted">{{ __('Adm. no') }} <span class="t-num">{{ $open->student?->admission_no }}</span></p>
                        <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink">@if ($open->student)<x-student-link :student="$open->student" />@endif</h2>
                        <p class="flex flex-wrap items-center gap-2 pt-2 text-sm text-ink-soft" data-guide="cc-v-number">
                            <span class="t-overline px-2 py-0.5 {{ $badge[$open->status] ?? '' }}">{{ $open->statusLabel() }}</span>
                            <span class="t-num">{{ __('No. :n', ['n' => $open->number]) }}</span>
                        </p>
                    </div>
                </div>
                <div class="mt-3">
                    <x-button @click="$dispatch('guide-start', { id: '{{ $editing ? 'character-certificates-edit' : 'character-certificates-issued' }}' })" variant="ghost" size="sm" dusk="show-me-how-character-certificates-issued">{{ __('Show me how') }}</x-button>
                </div>
            </x-slot:header>

            <x-guide id="character-certificates-issued" :steps="$guides['issued']" :only="true" />
            <x-guide id="character-certificates-edit" :steps="$guides['edit']" :only="true" />

            @if ($editing && $editPreview)
                @include('livewire.students.partials.certificate-form', ['preview' => $editPreview])
            @else
            @if ($open->isCancelled())
                <div class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-soft" data-guide="cc-v-cancelled">
                    {{ __('Cancelled on :date by :who: :reason', ['date' => $open->cancelled_at?->format('d/m/Y'), 'who' => $open->cancelledBy?->name ?? '—', 'reason' => $open->cancel_reason]) }}
                </div>
            @endif

            <x-drawer.section :title="__('As printed')" cols="1">
                <div class="flex flex-col gap-3" data-guide="cc-v-printed">
                    <p class="text-center font-medium tracking-wide text-ink">{{ $print['title'] ?? '' }}</p>
                    @foreach ([...($print['body'] ?? []), ...($print['closing'] ?? [])] as $lines)
                        {{-- Runs joined with nothing between them, each escaped (e()). --}}
                        <p class="text-body leading-7 text-ink-soft">{!! collect($lines)->map(fn (array $runs) => collect($runs)->map(fn (array $run) => $run['bold'] ? '<strong class="text-ink">'.e($run['text']).'</strong>' : e($run['text']))->implode(''))->implode('<br>') !!}</p>
                    @endforeach
                </div>
            </x-drawer.section>

            <dl class="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2" data-guide="cc-v-details">
                <div><dt class="t-overline text-ink-muted">{{ __('Class') }}</dt><dd class="text-ink">{{ $open->schoolClass?->name ?? '—' }}@if ($open->section) / {{ $open->section->name }}@endif</dd></div>
                <div><dt class="t-overline text-ink-muted">{{ __('Issued') }}</dt><dd class="text-ink">{{ __(':date by :who', ['date' => $open->issued_at?->format('d/m/Y H:i'), 'who' => $open->issuedBy?->name ?? '—']) }}</dd></div>
                <div><dt class="t-overline text-ink-muted">{{ __('Date of issue') }}</dt><dd class="t-num text-ink">{{ $open->issue_date?->format('d/m/Y') }}</dd></div>
                @if ($open->edited_at)
                    <div><dt class="t-overline text-ink-muted">{{ __('Last changed') }}</dt><dd class="text-ink">{{ __(':date by :who', ['date' => $open->edited_at->format('d/m/Y H:i'), 'who' => $open->editedBy?->name ?? '—']) }}</dd></div>
                @endif
                <div><dt class="t-overline text-ink-muted">{{ __('Printed') }}</dt><dd class="text-ink">
                    @if ($open->first_printed_at)
                        {{ $open->reprint_count > 0 ? trans_choice('{1}Printed again once|[2,*]Printed again :count times', $open->reprint_count, ['count' => $open->reprint_count]) : __('Once') }}
                    @else
                        {{ __('Not yet') }}
                    @endif
                </dd></div>
            </dl>
            @endif

            <x-slot:footer>
                @if ($editing)
                    <x-button wire:click="confirmEdit" wire:loading.attr="disabled" wire:target="confirmEdit" data-guide="cc-e-save">{{ __('Save changes') }}</x-button>
                    <x-button variant="ghost" wire:click="cancelEdit" data-guide="cc-e-cancel">{{ __('Cancel') }}</x-button>
                @elseif ($open->isIssued())
                    <x-button :href="route('students.character.print', $open->id)" target="_blank" data-guide="cc-v-print">{{ $open->first_printed_at ? __('Print again') : __('Print') }}</x-button>
                    @if ($canEdit)
                        <x-button variant="ghost" wire:click="startEdit" wire:loading.attr="disabled" wire:target="startEdit" data-guide="cc-v-edit">{{ __('Edit') }}</x-button>
                    @endif
                    @if ($canDelete)
                        <div class="ml-auto">
                            <x-button variant="ghost-danger" wire:click="confirmCancel({{ $open->id }})" data-guide="cc-v-cancel">{{ __('Cancel certificate') }}</x-button>
                        </div>
                    @endif
                @else
                    <x-button variant="ghost" wire:click="close">{{ __('Close') }}</x-button>
                @endif
            </x-slot:footer>
        </x-drawer>
    @endif

    @if ($open && $confirmingEdit)
        <x-confirm
            :title="__('Save changes to certificate no. :n?', ['n' => $open->number])"
            :body="__('The certificate of :name is saved exactly as the preview shows. It keeps no. :n. A copy printed before does not change: print it again to give the new copy.', ['name' => $open->student?->fullName(), 'n' => $open->number])"
            :confirm="__('Save changes')"
            action="saveEdit"
            cancel="$set('confirmingEdit', false)"
            variant="primary"
        >
            <div class="mt-4">
                <x-button @click="$dispatch('guide-start', { id: 'character-certificates-confirm-edit' })" variant="ghost" size="sm" dusk="show-me-how-character-certificates-confirm-edit">{{ __('Show me how') }}</x-button>
            </div>
            <x-guide id="character-certificates-confirm-edit" :steps="$guides['confirm-edit']" :only="true" />
        </x-confirm>
    @endif

    @if ($cancelling)
        <x-confirm
            :title="__('Cancel certificate no. :n?', ['n' => $cancelling->number])"
            :body="__('Certificate :n of :name will be marked cancelled and cannot be printed again. Its number is never given to another certificate.', ['n' => $cancelling->number, 'name' => $cancelling->student?->fullName()])"
            :confirm="__('Cancel certificate')"
            action="cancelCertificate"
            cancel="$set('cancellingId', null)"
        >
            <div class="mt-4">
                <x-button @click="$dispatch('guide-start', { id: 'character-certificates-cancel' })" variant="ghost" size="sm" dusk="show-me-how-character-certificates-cancel">{{ __('Show me how') }}</x-button>
            </div>
            <x-guide id="character-certificates-cancel" :steps="$guides['cancel']" :only="true" />
            <div class="mt-4" data-guide="cc-c-reason">
                <x-form.textarea name="cancelReason" :label="__('Reason')" rows="2" wire:model="cancelReason" required />
            </div>
        </x-confirm>
    @endif
</div>
