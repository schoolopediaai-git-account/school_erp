<div class="flex flex-col gap-8">
    @php
        $canAdd = Gate::allows('settings.rooms:add');
        $canEdit = Gate::allows('settings.rooms:edit');
        $canDelete = Gate::allows('settings.rooms:delete');
        // A room opens into the panel to be changed or removed; somebody who
        // can do neither only reads the tiles, and without Add there is no
        // panel until a room is open - the tiles take the width.
        $canOpen = $canEdit || $canDelete;
        $showPanel = $editingId ? $canOpen : $canAdd;
    @endphp
    <x-page-header
        :title="__('Rooms')"
        :subtitle="__('Classrooms, labs, the library and the grounds. A subject that needs a lab or the ground gets one free; each section\'s own room is set on Timetable setup.')"
    />

    <div @class(['grid grid-cols-1 gap-10 lg:gap-x-(--gutter)', 'lg:grid-cols-[minmax(0,1fr)_22rem]' => $showPanel])>
        <section class="flex flex-col gap-5" aria-label="{{ __('Rooms') }}">
            {{-- Filter by kind: one row of chips, wrapping on a phone. --}}
            <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Kind') }}">
                <x-button variant="ghost" size="sm" :active="$kind === ''" wire:click="$set('kind', '')">{{ __('All') }} · {{ $total }}</x-button>
                @foreach ($kinds as $code => $kindLabel)
                    @if ($counts->get($code))
                        <x-button variant="ghost" size="sm" :active="$kind === $code" wire:click="$set('kind', '{{ $code }}')">{{ $kindLabel }} · {{ $counts->get($code) }}</x-button>
                    @endif
                @endforeach
            </div>

            @if ($rooms->isEmpty())
                <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
                    <p class="t-overline text-ink-muted">{{ __('No rooms yet') }}</p>
                    @if ($canAdd)
                        <p class="text-body leading-6 text-ink-soft">{{ __('Add the classrooms first, then the labs, the library and the ground.') }}</p>
                    @endif
                </div>
            @else
                <ul class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    @foreach ($rooms as $room)
                        <li wire:key="room-{{ $room->id }}">
                            <{{ $canOpen ? 'button' : 'div' }}
                                @if ($canOpen) type="button" wire:click="edit({{ $room->id }})" @endif
                                @class([
                                    'flex w-full items-start gap-3 border border-l-[3px] bg-surface-raised p-4 text-left',
                                    'u-lift u-sheen u-sheen-light' => $canOpen,
                                    'border-line border-l-copper' => $editingId !== $room->id,
                                    'border-copper border-l-copper bg-surface-tint' => $editingId === $room->id,
                                ])
                            >
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center bg-amber-fill text-copper-text" aria-hidden="true">
                                    <x-nav-icon :name="match ($room->looksLike()) { 'GROUND' => 'check', 'LIBRARY' => 'register', 'COMPUTER_LAB' => 'accounts', 'SCIENCE_LAB' => 'subjects', default => 'rooms' }" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-body font-medium text-ink">{{ $room->name }}</span>
                                    <span class="block text-sm text-ink-muted">{{ $room->kindLabel() }}@if ($room->capacity) · {{ trans_choice('{1}1 seat|[2,*]:count seats', $room->capacity, ['count' => $room->capacity]) }}@endif</span>
                                    @if ($homeOf->has($room->id))
                                        <span class="t-overline mt-1.5 inline-block bg-surface-sunk px-1.5 py-0.5 text-sm text-ink-soft">{{ __('Home of :section', ['section' => $homeOf[$room->id]]) }}</span>
                                    @elseif ($room->isClassroom())
                                        <span class="t-overline mt-1.5 inline-block bg-warning-fill px-1.5 py-0.5 text-sm text-warning">{{ __('No section yet') }}</span>
                                    @endif
                                </span>
                            </{{ $canOpen ? 'button' : 'div' }}>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        {{-- On a phone the form comes first. --}}
        @if ($showPanel)
            <x-card :lift="false" :title="$editingId ? ($canEdit ? __('Edit room') : __('Remove room')) : __('Add a room')" tone="raised" accent="amber" class="order-first lg:sticky lg:top-24 lg:order-last lg:self-start">
                <p class="-mt-2 mb-6 border-b border-line-soft pb-4 text-sm leading-6 text-ink-muted">{{ $editingId ? ($canEdit ? __('Change its name, kind or seats.') : __('It comes off the list of rooms the timetable can use.')) : __('A number or a name: Room 204, Physics lab, Main ground.') }}</p>

                @php $canSave = $editingId ? $canEdit : $canAdd; @endphp
                <form wire:submit="save" class="flex flex-col gap-6">
                    {{-- Open to be removed, not changed: the fields are shown, not editable. --}}
                    <fieldset @disabled(! $canSave) class="contents">
                        <x-form.field name="form.name" :label="__('Name')" :placeholder="__('Room 204')" required wire:model="form.name" />
                        <x-form.select lookup="room_kind" name="form.kind" :label="__('Kind')" :options="$kinds" keyed wire:model="form.kind" :disabled="! $canSave" />
                        <x-form.field name="form.capacity" type="number" :label="__('Seats')" :helper="__('Optional. Leave blank for the ground.')" wire:model="form.capacity" />
                    </fieldset>

                    <div class="flex flex-wrap gap-3">
                        @if ($canSave)
                            <x-button type="submit" wire:loading.attr="disabled">{{ $editingId ? __('Save room') : __('Add room') }}</x-button>
                        @endif
                        @if ($editingId)
                            <x-button variant="ghost" wire:click="cancel">{{ __('Cancel') }}</x-button>
                            @if ($canDelete)
                                <x-button variant="ghost-danger" wire:click="$set('confirmingDelete', {{ $editingId }})">{{ __('Remove') }}</x-button>
                            @endif
                        @endif
                    </div>
                </form>
            </x-card>
        @endif
    </div>

    @if ($confirmDelete)
        <x-confirm
            :title="__('Remove :name?', ['name' => $confirmDelete->name])"
            :body="__('It comes off the list of rooms the timetable can use.')"
            :confirm="__('Remove room')"
            action="delete"
            cancel="$set('confirmingDelete', null)"
        />
    @endif
</div>
