{{--
 | Students -> Student change log (owner, 2026-12-08). Read-only: every row
 | is the activity log's, which refuses update and delete. Same look as
 | Settings -> Activity log; the table scrolls inside its own box with the
 | time column pinned.
--}}
<div class="grid grid-cols-1 gap-8 lg:grid-cols-12">
    <div class="lg:col-span-12">
        <x-page-header
            :title="__('Student change log')"
            :subtitle="__('Every change to a student or their parents: what changed, who changed it, when, and on which page.')"
        />
    </div>

    {{-- ------------------------------------------------------------ filters --}}
    <div class="lg:col-span-12">
        <x-card :lift="false" tone="raised" accent="copper">
            <div class="flex flex-wrap items-end gap-4">
                <div class="w-full sm:w-64">
                    <x-form.field
                        name="search" :label="__('Search')" wire:model.live.debounce.400ms="search"
                        placeholder="{{ __('Student, adm. no, parent, user') }}"
                    />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.date name="from" :label="__('From')" wire:model.live="from" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.date name="to" :label="__('To')" wire:model.live="to" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.select name="class" :label="__('Class')" :options="$classes" keyed
                        :placeholder="__('All classes')" wire:model.live="class" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.select name="section" :label="__('Section')" :options="$sections" keyed
                        :placeholder="$class ? __('All sections') : __('Pick a class first')" :disabled="! $class"
                        wire:model.live="section" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.select name="record" :label="__('Record')" :options="$records" keyed
                        :placeholder="__('All')" wire:model.live="record" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.select name="user" :label="__('Done by')" :options="$people" keyed
                        :placeholder="__('Anyone')" wire:model.live="user" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.select name="screen" :label="__('Page')" :options="$screens" keyed
                        :placeholder="__('All pages')" wire:model.live="screen" />
                </div>
            </div>

            <div class="mt-5 flex flex-wrap items-center gap-4 border-t border-line-soft pt-4">
                <p class="t-overline text-ink-muted" wire:loading.remove>
                    {{ trans_choice('{0}No changes|{1}1 change|[2,*]:count changes', $rows->total(), ['count' => number_format($rows->total())]) }}
                </p>
                <p class="t-overline text-ink-muted" wire:loading>{{ __('Searching…') }}</p>
                @if ($this->hasFilters())
                    <x-button wire:click="clearFilters" variant="ghost" size="sm">{{ __('Clear filters') }}</x-button>
                @endif
                {{-- Rows a page: the common list control, beside the count as on
                     every other list - not one of the filters. --}}
                <div class="w-32 sm:ml-auto">
                    <x-rows-per-page :options="$pageSizes" />
                </div>
            </div>
        </x-card>
    </div>

    {{-- --------------------------------------------------------------- rows --}}
    <div class="min-w-0 lg:col-span-12">
        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
            @if ($rows->isEmpty())
                <div class="px-2 py-12 text-center" dusk="change-log-empty">
                    <p class="text-lead text-ink">{{ __('No changes found') }}</p>
                    <p class="mt-1 text-body text-ink-muted">
                        {{ $this->hasFilters()
                            ? __('Try a wider date range, or clear the filters.')
                            : __('When somebody changes a student or a parent in this session, it shows here.') }}
                    </p>
                </div>
            @else
                <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                    <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin="1">
                        <thead>
                            <tr class="border-b border-line">
                                <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Date & time') }}</th>
                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Student') }}</th>
                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Record') }}</th>
                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('What changed') }}</th>
                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Done by') }}</th>
                                <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Page') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                @php
                                    $about = $students[$row->id] ?? collect();
                                    $fields = $service->fieldList($row);
                                    $count = $row->action === \App\Models\ActivityLog::UPDATED || $row->action === \App\Models\ActivityLog::DELETED
                                        ? $service->visibleCount($row) : 0;
                                @endphp
                                <tr class="border-b border-line-soft align-top" wire:key="change-{{ $row->id }}" data-change-row>
                                    <td data-cell="identity" class="px-6 py-3 whitespace-nowrap">
                                        <span class="t-num block text-sm text-ink">{{ $row->created_at?->format('d/m/Y') }}</span>
                                        <span class="t-num block text-sm text-ink-muted">{{ $row->created_at?->format('h:i A') }}</span>
                                    </td>

                                    <td data-label="{{ __('Student') }}" class="px-4 py-3">
                                        @forelse ($about as $student)
                                            <span class="block text-ink">
                                                {{ $student->fullName() }} <x-rte-badge :student="$student" class="ml-1" />
                                            </span>
                                            <span class="t-num mb-1 block text-sm text-ink-muted">
                                                {{ $student->admission_no }}@if ($student->change_log_class) · {{ $student->change_log_class }}@endif
                                                @if ($student->trashed()) · {{ __('Removed') }}@endif
                                            </span>
                                        @empty
                                            <span class="block text-ink-soft">{{ $row->subject_label ?? '—' }}</span>
                                        @endforelse
                                    </td>

                                    <td data-label="{{ __('Record') }}" class="px-4 py-3 text-ink-soft">
                                        {{ $service->recordLabel($row) }}
                                    </td>

                                    <td data-label="{{ __('What changed') }}" class="px-4 py-3">
                                        <span class="t-overline block text-copper-text">{{ $service->actionLabel($row) }}</span>
                                        @if ($row->action === \App\Models\ActivityLog::UPDATED && $fields !== '')
                                            <span class="block text-sm text-ink">{{ $fields }}</span>
                                        @elseif ($row->action !== \App\Models\ActivityLog::UPDATED)
                                            <span class="block text-sm text-ink-muted">{{ $row->summary }}</span>
                                        @endif
                                        @if ($count)
                                            <x-button wire:click="toggle({{ $row->id }})" data-change-open variant="ghost" size="sm" :active="$openId === $row->id" class="mt-2">
                                                {{ $openId === $row->id ? __('Hide') : __('See old and new') }}
                                            </x-button>
                                        @endif
                                    </td>

                                    <td data-label="{{ __('Done by') }}" class="px-4 py-3">
                                        <span class="block font-medium text-ink">{{ $row->user_name ?? __('System') }}</span>
                                        @if ($row->user_role)
                                            <span class="t-overline block text-ink-muted">{{ $row->user_role }}</span>
                                        @endif
                                    </td>

                                    <td data-label="{{ __('Page') }}" class="px-6 py-3 text-ink-soft">
                                        {{ $service->screenLabel($row) }}
                                    </td>

                                </tr>

                                @if ($openId === $row->id && $count)
                                    <tr class="border-b border-line-soft bg-surface-alt" wire:key="change-detail-{{ $row->id }}" data-change-detail>
                                        <td colspan="6" class="px-3 py-4 sm:px-6">
                                            <div class="hidden gap-4 border-b border-line pb-2 sm:grid sm:grid-cols-[minmax(0,12rem)_minmax(0,1fr)_minmax(0,1fr)]">
                                                <span class="t-overline text-ink-muted">{{ __('Field') }}</span>
                                                <span class="t-overline text-ink-muted">{{ __('Old value') }}</span>
                                                <span class="t-overline text-ink-muted">{{ __('New value') }}</span>
                                            </div>
                                            <div class="flex flex-col">
                                                @foreach ($service->changes($row) as $change)
                                                    <div class="grid grid-cols-1 gap-1 border-b border-line-soft py-2 sm:grid-cols-[minmax(0,12rem)_minmax(0,1fr)_minmax(0,1fr)] sm:gap-4">
                                                        <span class="t-overline text-ink-muted">{{ $change['field'] }}</span>
                                                        <span class="text-sm break-words text-ink-muted"><span class="t-overline sm:hidden">{{ __('Old') }}: </span>{{ $change['from'] }}</span>
                                                        <span class="text-sm break-words text-ink"><span class="t-overline text-ink-muted sm:hidden">{{ __('New') }}: </span>{{ $change['to'] }}</span>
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

                <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">
                    {{ $rows->onEachSide(0)->links() }}
                </div>
            @endif
        </x-card>
    </div>
</div>
