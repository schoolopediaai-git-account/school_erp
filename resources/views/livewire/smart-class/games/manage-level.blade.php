{{--
 | One place on Manage Games - a general book itself, a whole chapter or a
 | topic: its name, how many games, its Upload button, then its games.
 |
 | Each game row: cover (or a tile with the first letter), name, who can play
 | it and the file, the On/Off switch, Preview, a menu (Edit, Replace file,
 | Move up/down) and Remove - red, a button of its own, asked in the app's
 | own box. Below 640 px the buttons drop under the name.
 |
 | $heading     the place's name
 | $sub         "2 games" (and any note)
 | $games       its games, in order
 | $upload      the wire:click that opens the Upload drawer for it
 | $uploadDusk  a dusk hook for that button
--}}
@use('App\Livewire\SmartClass\Games\Manage')

<div class="flex flex-col">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3">
        <div class="min-w-0 flex-1">
            <p class="t-overline break-words text-ink-muted">{{ $heading }}</p>
            <p class="t-num text-sm text-ink-muted">{{ $sub }}</p>
        </div>
        <x-button size="sm" variant="copper" wire:click="{{ $upload }}" wire:loading.attr="disabled" wire:target="startUpload" dusk="{{ $uploadDusk }}">{{ __('Upload game') }}</x-button>
    </div>

    @if ($games->isEmpty())
        <p class="border-t border-line-soft px-4 py-3 text-sm text-ink-muted">{{ __('No game here yet.') }}</p>
    @else
        <ul class="flex flex-col" role="list">
            @foreach ($games as $game)
                @php
                    $about = collect([
                        __('For :who', ['who' => implode(', ', Manage::playersOf($game))]),
                        trans_choice('{1}1 file|[2,*]:count files', (int) $game->file_count, ['count' => (int) $game->file_count]),
                        \App\Services\Chat\ChatFiles::sizeLabel((int) $game->file_size),
                        __('Uploaded by :name on :date', ['name' => $uploaders[$game->uploaded_by] ?? __('Unknown'), 'date' => $game->created_at?->format('d/m/Y')]),
                    ])->implode(' · ');
                    $words = preg_split('/\s+/', trim($game->title)) ?: [];
                    $initials = mb_strtoupper(collect($words)->take(2)->map(fn ($w) => mb_substr($w, 0, 1))->implode(''));
                @endphp
                <li wire:key="game-{{ $game->id }}" dusk="game-{{ $game->id }}"
                    class="flex flex-col gap-3 border-t border-line-soft px-4 py-3 transition-colors duration-150 hover:bg-surface-sunk sm:flex-row sm:items-center">
                    <div class="flex min-w-0 flex-1 items-center gap-3">
                        @if ($game->cover_path)
                            <img src="{{ route('smartclass.games.manage.cover', ['game' => $game->id, 'v' => $game->updated_at?->getTimestamp()]) }}" alt="" loading="lazy"
                                class="size-12 shrink-0 border border-line object-cover">
                        @else
                            <span class="t-label flex size-12 shrink-0 items-center justify-center bg-copper text-sm text-ink-invert" aria-hidden="true">{{ $initials !== '' ? $initials : 'G' }}</span>
                        @endif
                        <div class="flex min-w-0 flex-col">
                            <span class="text-body font-medium break-words text-ink">{{ $game->title }}</span>
                            <span class="t-num text-sm break-words text-ink-muted">{{ $about }}</span>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 sm:shrink-0 sm:flex-nowrap">
                        {{-- On / Off: the word always beside the switch, never colour alone. --}}
                        <button type="button" role="switch" aria-checked="{{ $game->is_active ? 'true' : 'false' }}"
                            wire:click="toggleActive({{ $game->id }})" wire:loading.attr="disabled" wire:target="toggleActive({{ $game->id }})"
                            aria-label="{{ __('Show “:title” to players', ['title' => $game->title]) }}"
                            class="flex h-9 items-center gap-2 px-1" dusk="toggle-game-{{ $game->id }}">
                            <span @class([
                                'relative inline-flex h-5 w-9 shrink-0 items-center border transition-colors duration-150',
                                'border-copper bg-copper' => $game->is_active,
                                'border-line-strong bg-surface-sunk' => ! $game->is_active,
                            ]) aria-hidden="true">
                                <span @class([
                                    'absolute top-0.5 size-3.5 transition-[left] duration-150',
                                    'left-[1.125rem] bg-surface' => $game->is_active,
                                    'left-0.5 bg-ink-muted' => ! $game->is_active,
                                ])></span>
                            </span>
                            <span @class(['t-label w-8 text-left text-sm', 'text-success' => $game->is_active, 'text-ink-muted' => ! $game->is_active])>{{ $game->is_active ? __('On') : __('Off') }}</span>
                        </button>

                        <x-button size="sm" variant="ghost" wire:click="preview({{ $game->id }})" dusk="preview-game-{{ $game->id }}">{{ __('Preview') }}</x-button>

                        <x-row-actions menu :label="__('More for :name', ['name' => $game->title])" dusk="menu-game-{{ $game->id }}" :actions="[
                            ['label' => __('Edit'), 'click' => 'editGame('.$game->id.')', 'dusk' => 'edit-game-'.$game->id],
                            ['label' => __('Replace file'), 'click' => 'startReplace('.$game->id.')', 'dusk' => 'replace-game-'.$game->id],
                            $loop->first ? null : ['label' => __('Move up'), 'click' => 'moveGame('.$game->id.', -1)', 'dusk' => 'up-game-'.$game->id],
                            $loop->last ? null : ['label' => __('Move down'), 'click' => 'moveGame('.$game->id.', 1)', 'dusk' => 'down-game-'.$game->id],
                        ]" />

                        <x-button size="sm" variant="ghost-danger" wire:click="removeGame({{ $game->id }})"
                            wire:confirm="{{ __('Remove the game “:title”? Players will no longer see it in the app. Its scores stay in the Game report.', ['title' => $game->title]) }}"
                            data-confirm-danger data-confirm-label="{{ __('Remove') }}" dusk="remove-game-{{ $game->id }}">{{ __('Remove') }}</x-button>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
</div>
