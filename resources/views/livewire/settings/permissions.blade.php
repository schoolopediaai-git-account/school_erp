<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Permissions')"
        :subtitle="__('Choose a role, then tick the pages people with that role may open. It takes effect on their very next click: the page is refused and its sidebar entry disappears.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" :href="route('settings.roles')" wire:navigate>{{ __('Roles') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- Which role. Everything below is about this one. --}}
    <section class="u-hover-shadow flex flex-col gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:flex-row sm:items-end sm:gap-5 sm:p-5"
        aria-label="{{ __('Which role') }}">
        <div class="sm:max-w-sm sm:flex-1" wire:key="role-pick-{{ $roleId }}">
            <x-form.select
                name="roleId"
                :label="__('Role')"
                keyed
                wire:model.live="roleId"
                :options="$roles->mapWithKeys(fn ($r) => [$r->id => $r->name.' · '.trans_choice('{0}no logins|{1}1 login|[2,*]:count logins', $r->users_count, ['count' => $r->users_count])])->all()"
            />
        </div>

        @if ($role)
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2 sm:pb-2">
                <p class="flex items-baseline gap-2">
                    <span class="t-num text-heading-lg leading-7 text-ink">{{ $grantedCount }}<span class="text-ink-muted">/{{ $choosableCount }}</span></span>
                    <span class="text-sm text-ink-muted">{{ __('pages and actions') }}</span>
                </p>

                @if (! $editable)
                    <span class="t-overline bg-surface-tint px-2 py-1 text-copper-text">{{ __('Everything, always') }}</span>
                @elseif ($followsDefaults)
                    <span class="t-overline bg-surface-sunk px-2 py-1 text-ink-muted">{{ __('Shipped defaults') }}</span>
                @else
                    <span class="t-overline bg-amber-fill px-2 py-1 text-copper-text">{{ __('Changed by the school') }}</span>
                    <x-button variant="ghost" size="sm" wire:click="resetRole"
                        wire:confirm="{{ __('Put :role back to the defaults? Anything the school changed for it is undone.', ['role' => $role->name]) }}">
                        {{ __('Reset to defaults') }}
                    </x-button>
                @endif
            </div>
        @endif
    </section>

    @if ($role && ! $editable)
        <p class="border-l-[3px] border-l-copper bg-surface-tint px-4 py-4 text-body leading-6 text-ink-soft">
            {{ __('Super admin always has every page and every action, and that cannot be changed — so however the other roles are set, somebody can always get back in.') }}
        </p>
    @endif

    @if ($role)
        {{-- A group a card, in the sidebar's own order and under its own
             headings - so "Leave" is found here where it is found there. --}}
        <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
            @foreach ($catalogue as $heading => $rows)
                @php
                    $choosable = collect($rows)->reject(fn ($row) => $row['locked']);
                    $on = $choosable->filter(fn ($row) => in_array($row['ability'], $granted, true))->count();
                @endphp

                <section wire:key="group-{{ $loop->index }}-{{ $role->id }}-{{ $version }}"
                    class="u-hover-shadow flex flex-col self-start border border-line bg-surface-raised" aria-label="{{ $heading }}">
                    <header class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-4 py-3">
                        <h2 class="t-overline text-ink">
                            {{ $heading }}
                            <span class="t-num text-ink-muted">· {{ $on }}/{{ $choosable->count() }}</span>
                        </h2>

                        @if ($editable && $choosable->isNotEmpty())
                            <div class="flex items-center gap-4">
                                <button type="button" wire:click="setGroup(@js($heading), true)"
                                    class="t-label text-copper-text transition-colors hover:text-copper">{{ __('All') }}</button>
                                <button type="button" wire:click="setGroup(@js($heading), false)"
                                    class="t-label text-ink-muted transition-colors hover:text-ink">{{ __('None') }}</button>
                            </div>
                        @endif
                    </header>

                    <ul class="flex flex-col">
                        @foreach ($rows as $row)
                            @php
                                $has = in_array($row['ability'], $granted, true);
                                // Unticking this for your own role would take the
                                // page away mid-click, with no way back.
                                $selfLock = $ownRole && $has && $row['ability'] === \App\Services\PermissionService::MANAGE;
                                $disabled = ! $editable || $row['locked'] || $selfLock;
                            @endphp

                            <li class="border-b border-line-soft last:border-b-0">
                                <label @class([
                                    'u-row flex items-start gap-3 px-4 py-3',
                                    'cursor-pointer' => ! $disabled,
                                    'cursor-default' => $disabled,
                                ])>
                                    <input
                                        type="checkbox"
                                        class="mt-0.5 h-5 w-5 shrink-0 accent-copper disabled:opacity-60"
                                        @checked($has)
                                        @disabled($disabled)
                                        @unless ($disabled) wire:click="toggle(@js($row['ability']))" wire:loading.attr="disabled" @endunless
                                    />

                                    <span class="min-w-0 flex-1">
                                        <span class="flex flex-wrap items-center gap-2">
                                            <span class="text-body leading-6 {{ $has ? 'font-medium text-ink' : 'text-ink-soft' }}">{{ $row['label'] }}</span>
                                            @unless ($row['ready'])
                                                <span class="t-overline bg-surface-sunk px-1.5 py-0.5 text-ink-muted">{{ __('Soon') }}</span>
                                            @endunless
                                            @if ($row['locked'])
                                                <span class="t-overline bg-surface-sunk px-1.5 py-0.5 text-ink-muted">{{ __('Always') }}</span>
                                            @endif
                                            @if ($selfLock)
                                                <span class="t-overline bg-warning-fill px-1.5 py-0.5 text-warning">{{ __('Your own access') }}</span>
                                            @endif
                                        </span>

                                        @if ($selfLock)
                                            <span class="mt-0.5 block text-sm text-ink-muted">{{ __('You cannot untick this for your own role — you would lose this page. Another admin or the super admin can.') }}</span>
                                        @elseif ($row['hint'])
                                            <span class="mt-0.5 block text-sm text-ink-muted">{{ $row['hint'] }}</span>
                                        @endif
                                    </span>
                                </label>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        </div>
    @endif
</div>
