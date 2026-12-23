{{-- The search, the filters and the visits (VisitorBook). --}}
<x-card tone="raised" accent="copper" :lift="false">
    <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 lg:flex-row lg:items-end lg:gap-6" data-guide="visitor-filters">
        <div class="lg:max-w-xs lg:flex-1">
            <x-form.field name="search" :label="__('Search')" :placeholder="__('Name or mobile')" wire:model.live.debounce.300ms="search" />
        </div>

        <div @class(['grid grid-cols-1 gap-4 sm:gap-6', 'sm:grid-cols-2' => $tab === 'all'])>
            @if ($tab === 'all')
                <x-form.date name="date" :value="$date" :label="__('Date')" range="past" wire:model.live="date" />
            @endif
            <x-form.select name="purpose" :label="__('Why they came')" :options="$purposes" keyed :placeholder="__('All')" class="lg:w-48" wire:model.live="purpose" />
        </div>

        <div class="flex items-center gap-4 lg:ml-auto lg:pb-1">
            <p class="t-overline text-ink-muted" wire:loading.remove wire:target="search,date,purpose,showTab">
                {{ trans_choice('{0}No visits|{1}1 visit|[2,*]:count visits', $rows->total(), ['count' => $rows->total()]) }}
            </p>
            <p class="t-overline text-ink-muted" wire:loading wire:target="search,date,purpose,showTab">{{ __('Searching…') }}</p>
            @if ($this->hasFilters())
                <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
            @endif
        </div>
    </div>

    @if ($rows->isEmpty())
        <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10" dusk="visitor-empty">
            <p class="t-overline text-ink-muted">
                {{ $tab === 'inside' ? __('Nobody inside') : __('No visits') }}
            </p>
            <p class="text-body leading-6 text-ink-soft">
                @if ($this->hasFilters())
                    {{ __('Nothing matches these filters. Clear them to see every visit.') }}
                @elseif ($tab === 'inside')
                    {{ __('Every visitor who came today has been marked out.') }}
                @elseif ($canAdd)
                    {{ __('No visitor yet. Press Visitor in when someone comes.') }}
                @else
                    {{ __('No visitor yet.') }}
                @endif
            </p>
            @if ($this->hasFilters())
                <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
            @endif
        </div>
    @else
        <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $rows->hasPages()])>
            <table class="w-full min-w-[66rem] border-collapse text-body" data-stack data-pin="1">
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Visitor') }}</th>
                        <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('People') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Mobile') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Visitor type') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Why they came') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('To meet') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('In') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Out') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Time inside') }}</th>
                        <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        @php
                            $isAdmission = in_array($row->purpose_id, $admissionPurposes, true);
                            $isToday = $row->visited_on->toDateString() === $today;
                        @endphp
                        <tr wire:key="visitor-{{ $row->id }}" class="u-row border-b border-line-soft last:border-0" dusk="visitor-row-{{ $row->id }}">
                            <td class="px-6 py-3" data-cell="identity">
                                <span class="flex items-center gap-3">
                                    @if ($row->hasPhoto())
                                        <a href="{{ $row->photoUrl() }}" target="_blank" class="shrink-0" aria-label="{{ __('Photo of :name', ['name' => $row->name]) }}">
                                            <img src="{{ $row->photoUrl() }}" alt="" class="h-10 w-10 border border-line object-cover" loading="lazy">
                                        </a>
                                    @endif
                                    <span class="min-w-0">
                                        @if ($canEdit)
                                            <button type="button" wire:click="edit({{ $row->id }})" class="text-left font-medium text-ink transition-colors hover:text-copper-text">{{ $row->name }}</button>
                                        @else
                                            <span class="font-medium text-ink">{{ $row->name }}</span>
                                        @endif
                                        @if ($row->note)
                                            <span class="block max-w-xs truncate text-sm text-ink-muted">{{ $row->note }}</span>
                                        @endif
                                    </span>
                                </span>
                            </td>
                            <td class="t-num px-4 py-3 text-right text-ink" data-label="{{ __('People') }}">{{ $row->people_count }}</td>
                            <td class="t-num px-4 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Mobile') }}">
                                @if ($row->mobile)
                                    <a href="tel:+91{{ $row->mobile }}" class="hover:text-copper-text">+91 {{ $row->mobile }}</a>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="px-4 py-3 text-ink" data-label="{{ __('Visitor type') }}">{{ $row->visitorType?->name ?? '—' }}</td>
                            <td class="px-4 py-3 text-ink" data-label="{{ __('Why they came') }}">
                                {{ $row->purpose?->name ?? '—' }}
                                @if ($isAdmission && $canEnquire)
                                    <a href="{{ route('admissions.enquiries', ['visitor' => $row->id]) }}" wire:navigate class="t-label block pt-1 text-sm text-copper-text hover:text-copper" dusk="visitor-enquiry-{{ $row->id }}">{{ __('Make an enquiry') }}</a>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-ink" data-label="{{ __('To meet') }}">
                                {{ $row->meetStaff?->fullName() ?? '—' }}
                                @if ($row->student)
                                    <span class="block text-sm text-ink-muted">{{ __('Child: :name', ['name' => $row->student->fullName()]) }} <x-rte-badge :student="$row->student" /></span>
                                @endif
                            </td>
                            <td class="t-num px-4 py-3 whitespace-nowrap text-ink" data-label="{{ __('In') }}">
                                {{ $row->inLabel() }}
                                @unless ($isToday)
                                    <span class="block text-sm text-ink-muted">{{ $row->visited_on->format('d/m/Y') }}</span>
                                @endunless
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap" data-label="{{ __('Out') }}" @if ($loop->first && $row->isInside()) data-guide="visitor-out" @endif>
                                @if (! $row->isInside())
                                    <span class="t-num text-ink">{{ $row->outLabel() }}</span>
                                @elseif ($isToday && $canEdit)
                                    <x-button size="sm" wire:click="markOut({{ $row->id }})" wire:loading.attr="disabled" wire:target="markOut({{ $row->id }})" dusk="visitor-out-{{ $row->id }}">
                                        <span wire:loading.remove wire:target="markOut({{ $row->id }})">{{ __('Mark out') }}</span>
                                        <span wire:loading wire:target="markOut({{ $row->id }})">{{ __('Saving…') }}</span>
                                    </x-button>
                                @elseif ($isToday)
                                    <span class="t-overline bg-warning-fill px-2 py-1 text-warning">{{ __('Inside') }}</span>
                                @else
                                    <span class="t-overline bg-surface-sunk px-2 py-1 text-ink-muted">{{ __('Not marked out') }}</span>
                                @endif
                            </td>
                            <td class="t-num px-4 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Time inside') }}">
                                @if ($row->out_at)
                                    {{ $row->durationLabel() }}
                                @elseif ($isToday)
                                    {{ __(':time so far', ['time' => $row->durationLabel()]) }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="px-6 py-3" data-cell="actions">
                                <div class="flex items-center justify-end">
                                    <x-row-actions :actions="[
                                        ['label' => __('Edit'), 'click' => 'edit('.$row->id.')', 'can' => 'frontdesk.visitors:edit'],
                                        $isAdmission && $canEnquire ? ['label' => __('Make an enquiry'), 'href' => route('admissions.enquiries', ['visitor' => $row->id])] : null,
                                        ['label' => __('Remove'), 'click' => 'confirmRemove('.$row->id.')', 'danger' => true, 'can' => 'frontdesk.visitors:delete'],
                                    ]" />
                                </div>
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
