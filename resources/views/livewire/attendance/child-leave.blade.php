{{--
 | Leave notes: parents' leave notes for their children, sent from the app.
 | Status tabs with counts, class and section filters, the list, and the
 | drawer of one note where the class teacher approves it or not.
--}}
@use('App\Models\ChildLeaveRequest')
@php
    $pill = fn (string $status) => match ($status) {
        ChildLeaveRequest::PENDING => 'bg-warning-fill text-warning',
        ChildLeaveRequest::APPROVED => 'bg-success-fill text-success',
        ChildLeaveRequest::REJECTED => 'bg-error-fill text-error',
        default => 'bg-surface-sunk text-ink-muted',
    };
@endphp
<div class="flex flex-col gap-5 sm:gap-10">
    <x-page-header
        :title="__('Student leave')"
        :subtitle="$everywhere
            ? __('Parents ask for leave for their child from the app. Approve it, or say why not.')
            : __('Leave requests for the sections you are class teacher of. Approve it, or say why not.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="attendance-child-leave" :steps="$guide" />

    {{-- Status tabs: the count is always beside the word. --}}
    <nav class="-mb-4 flex gap-1 overflow-x-auto border-b border-line" aria-label="{{ __('Status') }}" data-guide="leave-tabs">
        @foreach ($statuses as $value => $label)
            <button
                type="button"
                wire:click="showTab('{{ $value }}')"
                wire:key="tab-{{ $value }}"
                @class([
                    't-label shrink-0 border-b-[3px] px-4 py-3 text-sm transition-colors',
                    'border-b-copper text-ink' => $tab === $value,
                    'border-b-transparent text-ink-muted hover:text-ink' => $tab !== $value,
                ])
                @if ($tab === $value) aria-current="page" @endif
                dusk="leave-tab-{{ strtolower($value) }}"
            >
                {{ $label }} <span class="t-num text-ink-muted">{{ $counts[$value] ?? 0 }}</span>
            </button>
        @endforeach
    </nav>

    <x-card tone="raised" accent="copper">
        <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 xl:flex-row xl:items-end xl:gap-6" data-guide="leave-filters">
            <div class="xl:max-w-xs xl:flex-1">
                <x-form.field name="search" :label="__('Search')" :placeholder="__('Child’s name or admission number')" wire:model.live.debounce.300ms="search" />
            </div>

            <div class="grid grid-cols-2 gap-4 sm:gap-6">
                <x-form.select name="class" :label="__('Class')" :options="$classes" keyed :placeholder="__('All classes')" class="xl:w-40" wire:model.live="class" />
                <x-form.select
                    name="section"
                    :label="__('Section')"
                    :options="$sections"
                    keyed
                    :placeholder="$class ? __('All sections') : __('Select section')"
                    :disabled="! $class"
                    class="xl:w-40"
                    wire:model.live="section"
                />
            </div>

            <div class="flex items-center gap-4 xl:ml-auto xl:pb-1">
                <p class="t-overline text-ink-muted" wire:loading.remove wire:target="search,class,section,showTab">
                    {{ trans_choice('{0}No requests|{1}1 request|[2,*]:count requests', $rows->total(), ['count' => $rows->total()]) }}
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="search,class,section,showTab">{{ __('Searching…') }}</p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                @endif
            </div>
        </div>

        @if ($rows->isEmpty())
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10">
                <p class="t-overline text-ink-muted">{{ __('No leave requests') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    @if ($noSections)
                        {{ __('You are not class teacher of any section this year, so no leave requests come to you. The admin sets class teachers on Academics → Class teachers.') }}
                    @elseif ($this->hasFilters())
                        {{ __('Nothing matches these filters. Clear them to see every request here.') }}
                    @elseif ($tab === ChildLeaveRequest::PENDING)
                        {{ __('No leave requests are waiting. When a parent sends one from the app, it shows here and you get a notification.') }}
                    @else
                        {{ __('Nothing in this tab. Look at the other tabs.') }}
                    @endif
                </p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @endif
            </div>
        @else
            {{-- Wide content scrolls inside its own box; below 768 each note
                 becomes a card of its own. --}}
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $rows->hasPages()])>
                <table class="w-full min-w-[56rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Student') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Class') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Leave dates') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Reason') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Sent by') }}</th>
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr
                                wire:key="leave-note-{{ $row->id }}"
                                wire:click="view({{ $row->id }})"
                                @class(['u-row cursor-pointer border-b border-line-soft last:border-0', 'bg-surface-tint' => $viewingId === $row->id])
                                dusk="leave-note-{{ $row->id }}"
                            >
                                <td class="px-6 py-3" data-cell="identity" @if ($loop->first) data-guide="leave-row" @endif>
                                    <button type="button" wire:click.stop="view({{ $row->id }})" class="text-left font-medium text-ink transition-colors hover:text-copper-text">{{ $row->student?->fullName() ?? '—' }}</button> <x-rte-badge :student="$row->student" class="ml-1" />
                                    <span class="t-num block text-sm text-ink-muted">{{ $row->student?->admission_no }}</span>
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap text-ink" data-label="{{ __('Class') }}">{{ $row->classLabel() }}</td>
                                <td class="px-4 py-3 whitespace-nowrap" data-label="{{ __('Leave dates') }}">
                                    <span class="t-num text-ink">{{ $row->dateLabel() }}</span>
                                    <span class="block text-sm text-ink-muted">{{ trans_choice('{1}1 school day|[2,*]:count school days', $row->days, ['count' => $row->days]) }}</span>
                                </td>
                                <td class="max-w-[22rem] px-4 py-3 text-sm text-ink-soft" data-label="{{ __('Reason') }}"><span class="line-clamp-2">{{ $row->reason }}</span></td>
                                <td class="px-4 py-3" data-label="{{ __('Sent by') }}">
                                    <span class="text-ink">{{ $row->askedBy?->name ?? '—' }}</span>
                                    <span class="t-num block text-sm text-ink-muted">{{ $row->created_at?->copy()->timezone('Asia/Kolkata')->format('d/m/Y') }}</span>
                                </td>
                                <td class="px-6 py-3" data-label="{{ __('Status') }}">
                                    <span class="t-overline px-2 py-1 whitespace-nowrap {{ $pill($row->status) }}">{{ $statuses[$row->status] ?? $row->status }}</span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($rows->hasPages())
                <div class="mt-6 border-t border-line-soft pt-5">{{ $rows->links() }}</div>
            @endif
        @endif
    </x-card>

    @if ($viewing)
        <x-drawer wire:key="leave-note-drawer" close="closePanel" :label="__('Student leave: :name', ['name' => $viewing->student?->fullName()])">
            <x-slot:header>
                <div class="min-w-0">
                    <p class="t-overline text-ink-muted">{{ __('Student leave') }} · {{ $viewing->classLabel() }}</p>
                    <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $viewing->student?->fullName() }} <x-rte-badge :student="$viewing->student" class="ml-1 align-middle" /></h2>
                    <p class="pt-2">
                        <span class="t-overline px-2 py-1 whitespace-nowrap {{ $pill($viewing->status) }}">{{ $statuses[$viewing->status] }}</span>
                    </p>
                </div>
            </x-slot:header>

            <section class="flex flex-col gap-4">
                <dl class="grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-2">
                    <div>
                        <dt class="t-overline text-ink-muted">{{ __('Leave dates') }}</dt>
                        <dd class="t-num pt-1 text-ink">{{ $viewing->dateLabel() }}</dd>
                    </div>
                    <div>
                        <dt class="t-overline text-ink-muted">{{ __('School days') }}</dt>
                        <dd class="t-num pt-1 text-ink">{{ $viewing->days }}</dd>
                    </div>
                    <div>
                        <dt class="t-overline text-ink-muted">{{ __('Sent by') }}</dt>
                        <dd class="pt-1 text-ink">{{ $viewing->askedBy?->name ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="t-overline text-ink-muted">{{ __('Sent on') }}</dt>
                        <dd class="t-num pt-1 text-ink">{{ $viewing->created_at?->copy()->timezone('Asia/Kolkata')->format('d/m/Y, H:i') }}</dd>
                    </div>
                </dl>

                <div>
                    <h3 class="t-title border-b border-line pb-4 text-xl">{{ __('Reason') }}</h3>
                    <p class="pt-3 text-body leading-6 whitespace-pre-line text-ink-soft">{{ $viewing->reason }}</p>
                </div>

                @if ($attachmentUrl)
                    <a href="{{ $attachmentUrl }}" target="_blank" rel="noopener" class="inline-flex items-center gap-2 text-body text-copper-text hover:underline">
                        {{ $viewing->attachment_name ?: __('Attached file') }}
                        <span class="t-num text-sm text-ink-muted">· {{ $viewing->attachmentLabel() }}</span>
                    </a>
                @endif

                @if (in_array($viewing->status, [ChildLeaveRequest::APPROVED, ChildLeaveRequest::REJECTED], true))
                    <div @class([
                        'border-l-[3px] px-5 py-4',
                        'border-l-success bg-success-fill' => $viewing->status === ChildLeaveRequest::APPROVED,
                        'border-l-error bg-error-fill' => $viewing->status === ChildLeaveRequest::REJECTED,
                    ])>
                        <p @class(['t-overline', 'text-success' => $viewing->status === ChildLeaveRequest::APPROVED, 'text-error' => $viewing->status === ChildLeaveRequest::REJECTED])>
                            {{ $statuses[$viewing->status] }} · {{ $viewing->decidedBy?->name ?? __('Somebody') }} · <span class="t-num">{{ $viewing->decided_at?->copy()->timezone('Asia/Kolkata')->format('d/m/Y, H:i') }}</span>
                        </p>
                        @if ($viewing->decision_note)
                            <p class="pt-1 text-body leading-6 whitespace-pre-line text-ink">{{ $viewing->decision_note }}</p>
                        @endif
                    </div>
                @elseif ($viewing->status === ChildLeaveRequest::CANCELLED)
                    <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('The parent took this request back before it was decided.') }}</p>
                @endif
            </section>

            @if ($mayDecide)
                <section class="flex flex-col gap-4">
                    <h3 class="t-title border-b border-line pb-4 text-xl">{{ __('Approve') }}</h3>
                    <p class="text-body leading-6 text-ink-soft">{{ __('The child is put on Leave in attendance for these days. A day already marked Absent changes to Leave; a day marked Present stays Present.') }}</p>
                    <x-form.textarea name="note" :label="__('Note to the parent')" rows="2" :helper="__('Optional.')" wire:model="note" />
                    <div>
                        <x-button wire:click="confirmApprove" wire:loading.attr="disabled" wire:target="confirmApprove,approve" dusk="leave-approve">{{ __('Approve leave') }}</x-button>
                    </div>
                </section>

                <section class="flex flex-col gap-4">
                    <h3 class="t-title border-b border-line pb-4 text-xl">{{ __('Not approve') }}</h3>
                    <x-form.textarea name="reason" :label="__('Why not?')" rows="2" required :helper="__('The parent reads this.')" wire:model="reason" />
                    <div>
                        <x-button variant="ghost-danger" wire:click="reject" wire:loading.attr="disabled" wire:target="reject" dusk="leave-reject">
                            <span wire:loading.remove wire:target="reject">{{ __('Do not approve') }}</span>
                            <span wire:loading wire:target="reject">{{ __('Saving…') }}</span>
                        </x-button>
                    </div>
                </section>
            @elseif ($viewing->isPending())
                <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('Only the class teacher of this section, or the principal, can decide this request.') }}</p>
            @endif
        </x-drawer>

        @if ($confirmingApprove && $mayDecide)
            <div wire:key="leave-approve-confirm-{{ $viewing->id }}">
                <x-confirm
                    :title="__('Approve this leave?')"
                    :body="trans_choice('{1}:name (:class) will be on leave on :dates - 1 school day. Days already marked Absent change to Leave. The parent is told.|[2,*]:name (:class) will be on leave on :dates - :count school days. Days already marked Absent change to Leave. The parent is told.', $viewing->days, ['name' => $viewing->student?->fullName(), 'class' => $viewing->classLabel(), 'dates' => $viewing->dateLabel(), 'count' => $viewing->days])"
                    :confirm="__('Approve leave')"
                    variant="primary"
                    action="approve"
                    cancel="cancelApprove"
                />
            </div>
        @endif
    @endif
</div>
