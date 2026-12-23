{{-- The school's own list: casual, sick, earned, without pay. Set once a year
     and rarely touched, so the editor folds out of the row being changed. --}}
{{-- One white card: the note and the add button, the new-kind editor when
     open, then the kinds running to the card's edges. --}}
<x-card tone="raised" accent="copper" aria-label="{{ __('Kinds of leave') }}" data-guide="leave-types">
    <div class="flex flex-wrap items-center justify-between gap-3 pb-6">
        <p class="text-sm text-ink-muted">{{ __('A kind with no yearly limit is leave without pay: as much as is approved, nothing to run out of.') }}</p>
        @can('leave.manage:add')
            <x-button wire:click="newType" :active="$typeId === 0" data-guide="leave-type-add">{{ __('Add a kind') }}</x-button>
        @endcan
    </div>

    @if ($typeId === 0 && Gate::allows('leave.manage:add'))
        <div class="-mx-6">
            @include('livewire.staff.partials.leave-type-form')
        </div>
    @endif

    {{-- The editor above carries its own bottom rule, so the list only draws
         one when the editor is closed. --}}
    <ol @class(['-mx-6 -mb-6 flex flex-col', 'border-t border-line-soft' => $typeId !== 0 || Gate::denies('leave.manage:add')])>
        @forelse ($types as $type)
            <li wire:key="type-{{ $type->id }}" class="flex flex-col border-b border-line-soft last:border-b-0">
                <div class="u-row flex flex-col gap-3 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                    <div class="min-w-0">
                        <p class="text-body font-medium {{ $type->is_active ? 'text-ink' : 'text-ink-muted' }}">
                            {{ $type->name }}
                            <span class="t-num text-ink-muted">({{ $type->code }})</span>
                            @unless ($type->is_active)
                                <span class="t-label ml-2 bg-surface-sunk px-2 py-0.5 text-ink-muted">{{ __('Not given') }}</span>
                            @endunless
                        </p>
                        <p class="text-sm text-ink-muted">
                            {{ $type->isUnlimited()
                                ? __('No yearly limit')
                                : __(':days a year', ['days' => rtrim(rtrim(number_format((float) $type->days_per_year, 1), '0'), '.')]) }}
                            · {{ $type->is_paid ? __('paid') : __('without pay') }}
                            · {{ $type->half_day_allowed ? __('half day allowed') : __('whole days only') }}
                            @if ($type->carries_forward) · {{ __('carries forward') }} @endif
                            @if ($type->document_after_days)
                                · {{ __('papers after :days days', ['days' => $type->document_after_days]) }}
                            @endif
                        </p>
                        @if ($type->note)
                            <p class="mt-1 text-sm text-ink-soft">{{ $type->note }}</p>
                        @endif
                    </div>

                    @if (Gate::any(['leave.manage:edit', 'leave.manage:delete']))
                        <div class="flex flex-wrap gap-3 sm:shrink-0">
                            @can('leave.manage:edit')
                                <x-button size="sm" variant="ghost" wire:click="editType({{ $type->id }})" :active="$typeId === $type->id" data-guide="leave-type-edit">
                                    {{ $typeId === $type->id ? __('Close') : __('Edit') }}
                                </x-button>
                            @endcan
                            @can('leave.manage:delete')
                                <x-button size="sm" variant="ghost-danger" wire:click="deleteType({{ $type->id }})" data-guide="leave-type-remove"
                                    wire:confirm="{{ __('Remove :name?', ['name' => $type->name]) }}">
                                    {{ __('Remove') }}
                                </x-button>
                            @endcan
                        </div>
                    @endif
                </div>

                @if ($typeId === $type->id && Gate::allows('leave.manage:edit'))
                    @include('livewire.staff.partials.leave-type-form')
                @endif
            </li>
        @empty
            <li class="px-6 py-10 text-center text-body text-ink-muted">
                {{ Gate::allows('leave.manage:add')
                    ? __('No kinds of leave yet. Add casual, sick and earned leave to begin.')
                    : __('No kinds of leave yet.') }}
            </li>
        @endforelse
    </ol>
</x-card>
