{{--
 | Complaints (M23-34, front-desk-module.md §6). Status tabs with counts, a
 | list that says how long each one has been open, the "New complaint"
 | drawer, and the drawer of one complaint: its history and the update form.
--}}
@php
    $pill = fn (string $status) => match ($status) {
        \App\Models\FrontDesk\Complaint::OPEN => 'bg-warning-fill text-warning',
        \App\Models\FrontDesk\Complaint::IN_PROGRESS => 'bg-surface-tint text-copper-text',
        \App\Models\FrontDesk\Complaint::RESOLVED => 'bg-success-fill text-success',
        default => 'bg-surface-sunk text-ink-muted',
    };
@endphp
<div class="flex flex-col gap-5 sm:gap-10">
    <x-page-header
        :title="$desk ? __('Complaints') : __('Complaints given to you')"
        :subtitle="$desk
            ? __('Write down every complaint, give it to somebody, and keep a note of what was done.')
            : __('The complaints the school gave you to look into. Write what you did on each one.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @if ($canAdd)
                <x-button wire:click="compose" :active="$editingId === 0" data-guide="complaint-new" dusk="complaint-new">{{ __('New complaint') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-guide id="frontdesk-complaints" :steps="$guide" />

    {{-- Status tabs: the count is always beside the word. --}}
    <nav class="-mb-4 flex gap-1 overflow-x-auto border-b border-line" aria-label="{{ __('Status') }}" data-guide="complaint-tabs">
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
                dusk="complaint-tab-{{ strtolower($value) }}"
            >
                {{ $label }} <span class="t-num text-ink-muted">{{ $counts[$value] ?? 0 }}</span>
            </button>
        @endforeach
    </nav>

    <x-card tone="raised" accent="copper">
        <div class="mb-6 flex flex-wrap items-end gap-4 border-b border-line-soft pb-6" data-guide="complaint-filters">
            <div class="w-full sm:w-64">
                <x-form.field name="search" :label="__('Search')" :placeholder="__('Name, mobile or words')" wire:model.live.debounce.300ms="search" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select name="type" :label="__('Type')" :options="$types" keyed :placeholder="__('All types')" wire:model.live="type" />
            </div>
            @if ($desk)
                <div class="w-full sm:w-44">
                    <x-form.select name="assigned" :label="__('Given to')" :options="['none' => __('Nobody yet')] + $staff" keyed :placeholder="__('Anybody')" wire:model.live="assigned" />
                </div>
            @endif
            <div class="w-full sm:w-44">
                <x-form.date name="from" :label="__('From')" range="past" wire:model.live="from" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.date name="to" :label="__('To')" range="past" :min="$from ?: null" wire:model.live="to" />
            </div>

            <div class="flex items-center gap-4 xl:ml-auto xl:pb-1">
                <p class="t-overline text-ink-muted" wire:loading.remove wire:target="search,type,assigned,from,to,showTab">
                    {{ trans_choice('{0}No complaints|{1}1 complaint|[2,*]:count complaints', $rows->total(), ['count' => $rows->total()]) }}
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="search,type,assigned,from,to,showTab">{{ __('Searching…') }}</p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                @endif
            </div>
        </div>

        @if ($rows->isEmpty())
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10">
                <p class="t-overline text-ink-muted">{{ __('No complaints') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    @if ($this->hasFilters())
                        {{ __('Nothing matches these filters. Clear them to see every complaint here.') }}
                    @elseif ($tab === \App\Models\FrontDesk\Complaint::OPEN && $canAdd)
                        {{ __('No open complaints. When somebody complains, press New complaint and write it down.') }}
                    @else
                        {{ __('Nothing in this tab. Look at the other tabs.') }}
                    @endif
                </p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @elseif ($tab === \App\Models\FrontDesk\Complaint::OPEN && $canAdd)
                    <x-button size="sm" wire:click="compose">{{ __('New complaint') }}</x-button>
                @endif
            </div>
        @else
            {{-- Wide content scrolls inside its own box; below 768 each
                 complaint becomes a card of its own. --}}
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $rows->hasPages()])>
                <table class="w-full min-w-[60rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Complaint by') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Type') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Complaint') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Date') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Given to') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Status') }}</th>
                            @if ($canEdit || $canRemove)
                                <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php $days = $row->daysOpen($today); @endphp
                            <tr
                                wire:key="complaint-{{ $row->id }}"
                                wire:click="view({{ $row->id }})"
                                @class(['u-row cursor-pointer border-b border-line-soft last:border-0', 'bg-surface-tint' => $viewingId === $row->id || $editingId === $row->id])
                            >
                                <td class="px-6 py-3" data-cell="identity" @if ($loop->first) data-guide="complaint-row" @endif>
                                    <button type="button" wire:click.stop="view({{ $row->id }})" class="text-left font-medium text-ink transition-colors hover:text-copper-text">{{ $row->complainant_name }}</button>
                                    <span class="block text-sm text-ink-muted">
                                        {{ \App\Models\FrontDesk\Complaint::complainantLabel($row->complainant_type) }}@if ($row->mobile) · <span class="t-num">+91 {{ $row->mobile }}</span>@endif
                                    </span>
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap text-ink" data-label="{{ __('Type') }}">{{ $row->type?->name ?? '—' }}</td>
                                <td class="max-w-[22rem] px-4 py-3 text-sm text-ink-soft" data-label="{{ __('Complaint') }}"><span class="line-clamp-2">{{ $row->description }}</span></td>
                                <td class="px-4 py-3 whitespace-nowrap" data-label="{{ __('Date') }}" @if ($loop->first) data-guide="complaint-days" @endif>
                                    <span class="t-num text-ink">{{ $row->complained_on?->format('d/m/Y') }}</span>
                                    @if ($days !== null)
                                        {{-- Colour always ships with its words. --}}
                                        <span @class([
                                            't-overline ml-1 px-1.5 py-0.5 whitespace-nowrap',
                                            'bg-error-fill text-error' => $days >= \App\Models\FrontDesk\Complaint::LATE_DAYS,
                                            'bg-surface-sunk text-ink-soft' => $days < \App\Models\FrontDesk\Complaint::LATE_DAYS,
                                        ])>{{ $days === 0 ? __('Today') : trans_choice('{1}Open 1 day|[2,*]Open :count days', $days, ['count' => $days]) }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-ink" data-label="{{ __('Given to') }}">{{ $row->assignedStaff?->fullName() ?? __('Nobody yet') }}</td>
                                <td class="px-4 py-3" data-label="{{ __('Status') }}">
                                    <span class="t-overline px-2 py-1 whitespace-nowrap {{ $pill($row->status) }}">{{ $statuses[$row->status] ?? $row->status }}</span>
                                </td>
                                @if ($canEdit || $canRemove)
                                    <td class="px-6 py-3" data-cell="actions" x-on:click.stop>
                                        <div class="flex items-center justify-end">
                                            <x-row-actions :actions="[
                                                ['label' => __('Open'), 'click' => 'view('.$row->id.')'],
                                                ['label' => __('Edit'), 'click' => 'edit('.$row->id.')', 'can' => 'frontdesk.complaints:edit', 'active' => $editingId === $row->id],
                                                ['label' => __('Remove'), 'click' => 'confirmRemove('.$row->id.')', 'danger' => true, 'can' => 'frontdesk.complaints:delete'],
                                            ]" />
                                        </div>
                                    </td>
                                @endif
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

    @if ($editingId !== null && ($editingId === 0 ? $canAdd : ($canEdit && $editing)))
        @include('livewire.front-desk.complaints.form')
    @elseif ($viewing)
        @include('livewire.front-desk.complaints.view')
    @endif

    @if ($confirming && $canRemove)
        <div wire:key="complaint-remove-{{ $confirming->id }}">
            <x-confirm
                :title="__('Remove this complaint?')"
                :body="__('The complaint from :name will go from the list. Its history and files are kept, not erased.', ['name' => $confirming->complainant_name])"
                :confirm="__('Remove complaint')"
                action="remove"
                cancel="cancelRemove"
            />
        </div>
    @endif
</div>
