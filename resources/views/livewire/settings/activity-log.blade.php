{{--
 | Activity log (M22-06). Read-only by construction: the rows refuse update and
 | delete at the model, so there is no action on this screen that could change
 | history even if somebody added one.
 |
 | The table is wide, so it scrolls inside its own container with the time
 | column pinned — ADR-018's deliberate exception, not an exemption.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Activity log')"
        :subtitle="__('Every change, who made it, when, and on which screen. Nothing here can be edited or removed — that is the point of it.')"
    >
        <x-slot:actions>
            <span class="t-overline border border-line-soft bg-surface-tint px-3 py-2 text-copper-text">
                {{ trans_choice('{0}Nothing today|{1}1 action today|[2,*]:count actions today', $today, ['count' => number_format($today)]) }}
            </span>
        </x-slot:actions>
    </x-page-header>

    {{-- ------------------------------------------------------------ filters --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-wrap items-end gap-4">
            <div class="w-full sm:w-64">
                <x-form.field
                    name="search" :label="__('Search')" wire:model.live.debounce.400ms="search"
                    placeholder="{{ __('Name, record, screen…') }}"
                />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select
                    name="user" :label="__('Who')" wire:model.live="user"
                    :options="$people->pluck('name', 'id')->all()"
                    :placeholder="__('Anyone')"
                />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select
                    name="area" :label="__('What')" wire:model.live="area"
                    :options="$areas" :keyed="true"
                />
            </div>
            <div class="w-full sm:w-44">
                <x-form.date name="from" :label="__('From')" wire:model.live="from" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.date name="to" :label="__('To')" wire:model.live="to" />
            </div>
        </div>

        @if ($search || $user || $area !== 'all' || $from || $to)
            <div class="mt-5 border-t border-line-soft pt-4">
                <x-button wire:click="clearFilters" variant="ghost" size="sm">{{ __('Clear filters') }}</x-button>
            </div>
        @endif
    </x-card>

    {{-- --------------------------------------------------------------- rows --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        @if ($rows->isEmpty())
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ __('Nothing matches') }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ __('Try a wider date range, or clear the filters.') }}</p>
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="border-b border-line">
                            <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('When') }}</th>
                            <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Who') }}</th>
                            <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('What happened') }}</th>
                            <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Screen') }}</th>
                            <th class="px-6 py-3 t-overline text-right text-ink-muted">{{ __('Detail') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr class="border-b border-line-soft align-top" wire:key="log-{{ $row->id }}">
                                <td data-cell="identity" class="px-6 py-3 whitespace-nowrap">
                                    <span class="t-num block text-sm text-ink">{{ $row->created_at?->format('d M Y') }}</span>
                                    <span class="t-num block text-sm text-ink-muted">{{ $row->created_at?->format('H:i:s') }}</span>
                                </td>

                                <td data-label="{{ __('When') }}" class="px-4 py-3">
                                    <span class="block font-medium text-ink">{{ $row->user_name ?? __('System') }}</span>
                                    @if ($row->user_role)
                                        <span class="t-overline block text-ink-muted">{{ $row->user_role }}</span>
                                    @endif
                                </td>

                                <td data-label="{{ __('Who') }}" class="px-4 py-3">
                                    <span class="block text-ink">{{ $row->summary }}</span>
                                    <span class="t-num mt-0.5 block text-sm text-ink-muted">
                                        {{ $row->action }}@if ($row->subject_type) · {{ $row->subject_type }}#{{ $row->subject_id }}@endif
                                    </span>
                                </td>

                                <td data-label="{{ __('What happened') }}" class="px-4 py-3">
                                    <span class="block text-ink-soft">{{ $row->page ?? '—' }}</span>
                                    @if ($row->method)
                                        <span class="t-num block text-sm text-ink-muted">{{ $row->method }}</span>
                                    @endif
                                </td>

                                <td data-label="{{ __('Screen') }}" class="px-6 py-3 text-right whitespace-nowrap">
                                    @if ($row->changeCount())
                                        <x-button wire:click="toggle({{ $row->id }})" variant="ghost" size="sm" :active="$openId === $row->id">
                                            {{ trans_choice('{1}1 field|[2,*]:count fields', $row->changeCount(), ['count' => $row->changeCount()]) }}
                                        </x-button>
                                    @else
                                        <span class="t-num text-sm text-ink-muted">{{ $row->ip ?? '—' }}</span>
                                    @endif
                                </td>
                            </tr>

                            @if ($openId === $row->id && $row->changeCount())
                                <tr class="border-b border-line-soft bg-surface-alt" wire:key="diff-{{ $row->id }}">
                                    <td colspan="5" class="px-3 py-4">
                                        <p class="t-overline mb-3 text-ink-muted">
                                            {{ __('What moved') }}@if ($row->ip) · <span class="t-num normal-case">{{ $row->ip }}</span>@endif
                                        </p>
                                        <div class="flex flex-col gap-2">
                                            @foreach ($row->changed_fields as $field => $move)
                                                <div class="grid grid-cols-1 gap-1 border-b border-line-soft pb-2 sm:grid-cols-[minmax(0,12rem)_minmax(0,1fr)_minmax(0,1fr)] sm:gap-4">
                                                    <span class="t-overline text-ink-muted">{{ str_replace('_', ' ', $field) }}</span>
                                                    <span class="t-num text-sm text-ink-muted line-through">{{ $move['from'] ?? '—' }}</span>
                                                    <span class="t-num text-sm text-ink">{{ $move['to'] ?? '—' }}</span>
                                                </div>
                                            @endforeach
                                        </div>
                                        @if ($row->url)
                                            <p class="mt-3 text-sm break-all text-ink-muted">{{ $row->url }}</p>
                                        @endif
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- onEachSide(0) and a scroller: Laravel's default paginator lays
                 out every page link in a row, and a log with thirty pages of them
                 runs past 768px. The same is true of every paginated list in the
                 application; this narrows it here rather than pretending it is
                 solved everywhere. --}}
            <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">
                {{ $rows->onEachSide(0)->links() }}
            </div>
        @endif
    </x-card>
</div>
