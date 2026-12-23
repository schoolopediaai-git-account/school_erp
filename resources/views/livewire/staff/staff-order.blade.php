{{--
 | Staff -> Staff order (owner, 2026-12-07).
 |
 | Two cards side by side: departments in order, designations in order. A
 | row moves by dragging its handle or by typing its number (Enter or leaving
 | the box saves). The Staff directory lists staff by department, then by
 | designation, in these orders, then by name.
--}}
@php
    $cards = [
        'department' => [
            'title' => __('Department order'),
            'hint' => __('Staff directory shows staff department by department, in this order.'),
            'empty' => __('There are no departments yet. Add them on Settings → Lists.'),
            'guide' => 'departments',
        ],
        'designation' => [
            'title' => __('Designation order'),
            'hint' => __('Inside each department, staff are shown designation by designation, in this order.'),
            'empty' => __('There are no designations yet. Add them on Settings → Lists.'),
            'guide' => 'designations',
        ],
    ];
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Staff order')"
        :subtitle="__('Put departments and designations in order. The Staff directory lists staff in this order.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @can('staff.view')
                <x-button variant="ghost" href="{{ route('staff.index') }}" wire:navigate data-guide="staff">{{ __('Staff directory') }}</x-button>
            @endcan
        </x-slot:actions>
    </x-page-header>

    <x-guide id="staff-order" :steps="$guide" />

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-12">
        @foreach ($cards as $type => $card)
            @php $rows = $lists[$type]; @endphp

            <x-card tone="raised" accent="copper" :lift="false" :title="$card['title']" class="lg:col-span-6" data-guide="{{ $card['guide'] }}">
                @if ($canEdit && count($rows) > 1)
                    <x-slot:action>
                        <x-button size="sm" variant="ghost" wire:click="resetOrder('{{ $type }}')" dusk="reset-{{ $type }}">
                            {{ __('Reset to list order') }}
                        </x-button>
                    </x-slot:action>
                @endif

                <p class="mb-4 text-sm text-ink-muted">
                    {{ $card['hint'] }}
                    @if ($canEdit && count($rows) > 1)
                        <span class="block">{{ __('Drag a row by its handle, or type its number, to change the order.') }}</span>
                    @endif
                </p>

                @if ($rows === [])
                    <p class="text-body text-ink-muted">{{ $card['empty'] }}</p>
                @else
                    <table class="w-full text-left">
                        <thead>
                            <tr class="border-b border-line">
                                <th class="t-overline w-40 py-3 pr-3 font-medium text-ink-muted">{{ __('Order') }}</th>
                                <th class="t-overline py-3 pl-3 font-medium text-ink-muted">{{ $type === 'department' ? __('Department') : __('Designation') }}</th>
                            </tr>
                        </thead>
                        {{-- Drag a row by its handle: the rows, in their new order, go to reorder(). --}}
                        <tbody x-data="{
                            dragId: null,
                            overId: null,
                            start(e, id) {
                                this.dragId = id;
                                e.dataTransfer.effectAllowed = 'move';
                                e.dataTransfer.setData('text/plain', String(id));
                            },
                            over(e, id) {
                                if (this.dragId === null) return;
                                e.preventDefault();
                                e.dataTransfer.dropEffect = 'move';
                                this.overId = id;
                            },
                            drop(e, id) {
                                e.preventDefault();
                                const moved = this.dragId;
                                this.end();
                                if (moved === null || moved === id) return;
                                const ids = [...$el.querySelectorAll('[data-drag-id]')].map((row) => Number(row.dataset.dragId));
                                const from = ids.indexOf(moved);
                                const target = ids.indexOf(id);
                                ids.splice(from, 1);
                                ids.splice(ids.indexOf(id) + (from < target ? 1 : 0), 0, moved);
                                $wire.reorder('{{ $type }}', ids);
                            },
                            end() {
                                this.dragId = null;
                                this.overId = null;
                                $el.querySelectorAll('[data-drag-id]').forEach((row) => row.draggable = false);
                            },
                        }">
                            @foreach ($rows as $row)
                                @php
                                    $id = $row['id'];
                                    $problem = $errors->first("numbers.{$type}.{$id}");
                                @endphp
                                <tr wire:key="{{ $type }}-{{ $id }}" class="border-b border-line-soft last:border-0"
                                    @if ($canEdit)
                                        data-drag-id="{{ $id }}"
                                        x-on:dragstart="start($event, {{ $id }})"
                                        x-on:dragover="over($event, {{ $id }})"
                                        x-on:dragleave="overId === {{ $id }} && (overId = null)"
                                        x-on:drop="drop($event, {{ $id }})"
                                        x-on:dragend="end()"
                                        x-bind:class="{ 'opacity-50': dragId === {{ $id }}, 'bg-surface-tint ring-2 ring-inset ring-copper': overId === {{ $id }} && dragId !== {{ $id }} }"
                                    @endif>
                                    <td class="py-2 pr-3 align-top">
                                        @if ($canEdit)
                                            <div class="flex items-center gap-2">
                                                {{-- The handle: pressing it lets the row be dragged. --}}
                                                <button type="button"
                                                    class="flex h-9 w-6 shrink-0 cursor-grab items-center justify-center text-ink-muted hover:text-copper active:cursor-grabbing"
                                                    x-on:mousedown="$el.closest('tr').draggable = true"
                                                    x-on:mouseup="$el.closest('tr').draggable = false"
                                                    title="{{ __('Drag to move') }}"
                                                    aria-label="{{ __('Drag to move :name', ['name' => $row['name']]) }}">
                                                    <svg viewBox="0 0 10 16" class="h-4 w-2.5" fill="currentColor" aria-hidden="true">
                                                        <circle cx="2" cy="2" r="1.5" /><circle cx="8" cy="2" r="1.5" />
                                                        <circle cx="2" cy="8" r="1.5" /><circle cx="8" cy="8" r="1.5" />
                                                        <circle cx="2" cy="14" r="1.5" /><circle cx="8" cy="14" r="1.5" />
                                                    </svg>
                                                </button>
                                                <input type="number" min="1" max="{{ count($rows) }}" inputmode="numeric"
                                                    wire:model="numbers.{{ $type }}.{{ $id }}"
                                                    wire:change="saveNumber('{{ $type }}', {{ $id }})"
                                                    x-on:keydown.enter.prevent="$event.target.blur()"
                                                    aria-label="{{ __('Order of :name', ['name' => $row['name']]) }}"
                                                    dusk="number-{{ $type }}-{{ $row['code'] }}"
                                                    @class(['u-input w-20 py-1.5 text-body', 'border-error' => $problem]) />
                                            </div>
                                        @else
                                            <span class="t-num text-ink">{{ $row['number'] }}</span>
                                        @endif
                                    </td>
                                    <td class="py-2 pl-3 align-middle">
                                        <span class="font-medium text-ink">{{ $row['name'] }}</span>
                                        @if ($problem)
                                            <span class="mt-1 block text-sm leading-5 text-error" role="alert">{{ $problem }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </x-card>
        @endforeach
    </div>
</div>
