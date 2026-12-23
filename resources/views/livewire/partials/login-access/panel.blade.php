{{--
    Everything on a Login access page once the person has a login: the sign-in
    tab (block, where from, password, remove), their pages, and where they are
    signed in. Shared by staff and parents (Livewire\Concerns\ManagesLogin).

    Needs: $user, $tab, $isSelf, $isSuperAdmin, $blockedBy, $firstName,
    $detailsView (the email/role card, which differs), $removeHint,
    $catalogue, $effective, $overrides, $signIns - and the ManagesLogin
    properties ($resetting, $blocking).
--}}
@if ($tab === 'sign-in')
    @if ($user->isBlocked())
        <div class="flex flex-col gap-4 border-l-[3px] border-l-error bg-error-fill px-6 py-4 sm:flex-row sm:items-center sm:justify-between" role="status">
            <div class="flex flex-col gap-1">
                <p class="t-overline text-error">{{ __('Blocked :when', ['when' => $user->blocked_at->translatedFormat('j M Y, H:i')]) }}</p>
                <p class="text-body leading-6 text-ink">
                    {{ $user->blocked_reason ?: __('No reason was given.') }}
                </p>
                @if ($blockedBy)
                    <p class="text-sm text-ink-muted">{{ __('By :name', ['name' => $blockedBy->staff?->fullName() ?: $blockedBy->name]) }}</p>
                @endif
            </div>
            <x-button wire:click="unblock" wire:loading.attr="disabled" class="shrink-0" data-guide="unblock">{{ __('Unblock') }}</x-button>
        </div>
    @endif

    @include($detailsView)

    <x-card :title="__('Where they can sign in from')" tone="raised" accent="amber" :lift="false" data-guide="channels">
        <form wire:submit="saveChannels" class="flex flex-col gap-5">
            <x-form.checkbox name="webAccess" :label="__('School ERP')"
                :helper="$isSelf ? __('Your own login - you are using the School ERP now, so it stays on.') : __('The School ERP, from any computer or phone browser.')"
                wire:model="webAccess" :disabled="$isSelf" />
            <x-form.checkbox name="appAccess" :label="__('Phone app')"
                :helper="__('The school app on their phone.')"
                wire:model="appAccess" />
            <p class="text-sm leading-5 text-ink-muted">{{ __('Turning one off signs them out there at once.') }}</p>
            <div>
                <x-button type="submit" variant="ghost" wire:loading.attr="disabled" wire:target="saveChannels">{{ __('Save') }}</x-button>
            </div>
        </form>
    </x-card>

    <x-card :title="__('Password')" tone="raised" accent="amber" :lift="false" data-guide="password">
        @if ($resetting)
            <form wire:submit="resetPassword" class="flex flex-col gap-6">
                <div class="flex items-end gap-3">
                    <x-form.field name="newPassword" :label="__('New password')" required autocomplete="new-password"
                        :helper="__('At least 8 characters. They are signed out of the phone app and use this from now on.')"
                        wire:model="newPassword" />
                    <x-button variant="ghost" size="sm" wire:click="suggest" class="mb-7 shrink-0">{{ __('Suggest') }}</x-button>
                </div>
                <div class="flex flex-wrap gap-3">
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="resetPassword">{{ __('Set password') }}</x-button>
                    <x-button variant="ghost" wire:click="$set('resetting', false)">{{ __('Cancel') }}</x-button>
                </div>
            </form>
        @else
            <p class="-mt-2 mb-5 text-body leading-6 text-ink-soft">
                {{ __('Nobody can read a password back, the office included. If :name has forgotten it, set a new one.', ['name' => $firstName]) }}
            </p>
            <x-button variant="ghost" wire:click="openReset">{{ __('Reset password') }}</x-button>
        @endif
    </x-card>

    @unless ($isSelf || $isSuperAdmin || $user->isBlocked())
        <x-card :title="__('Block login')" tone="raised" accent="stone" :lift="false" data-guide="block">
            @if ($blocking)
                <form wire:submit="block" class="flex flex-col gap-6">
                    <x-form.field name="blockReason" :label="__('Reason')" :helper="__('Optional. Shown here to whoever looks later - not to them.')" wire:model="blockReason" />
                    <div class="flex flex-wrap gap-3">
                        <x-button type="submit" variant="danger" wire:loading.attr="disabled" wire:target="block">{{ __('Block now') }}</x-button>
                        <x-button variant="ghost" wire:click="$set('blocking', false)">{{ __('Cancel') }}</x-button>
                    </div>
                </form>
            @else
                <p class="-mt-2 mb-5 text-body leading-6 text-ink-soft">
                    {{ __('Stops this login everywhere - School ERP and phone app - until you unblock it. Nothing is deleted: a suspension, a notice period, a lost phone.') }}
                </p>
                <x-button variant="ghost-danger" wire:click="$set('blocking', true)">{{ __('Block login') }}</x-button>
            @endif
        </x-card>
    @endunless

    @unless ($isSelf)
        <x-card :title="__('Remove login')" tone="raised" accent="stone" :lift="false" data-guide="remove">
            <p class="-mt-2 mb-5 text-body leading-6 text-ink-soft">
                {{ $removeHint }}
            </p>
            <x-button variant="ghost-danger" wire:click="$set('confirmingRevoke', true)">{{ __('Remove login') }}</x-button>
        </x-card>
    @endunless

@elseif ($tab === 'pages')
    <div class="flex flex-col gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-5 sm:flex-row sm:items-center sm:justify-between" data-guide="pages-intro">
        <p class="text-body leading-6 text-ink-soft">
            @if ($isSuperAdmin)
                {{ __('Super admin always has every page and every action.') }}
            @elseif ($isSelf)
                {{ __('This is your own login. Another admin or the super admin can change your pages.') }}
            @else
                {{ __('A tick is what :name can open now. Their role, :role, decides it until you change a box here, and that change is for this one person only.', ['name' => $firstName, 'role' => $user->role?->name ?? __('none')]) }}
            @endif
        </p>

        @if (count($overrides) > 0 && ! $isSelf)
            <x-button variant="ghost" size="sm" class="shrink-0" data-guide="back-to-role" wire:click="resetAbilities"
                wire:confirm="{{ __('Undo every change made for :name? They get exactly what their role gives.', ['name' => $firstName]) }}">
                {{ __('Back to role') }}
            </x-button>
        @endif
    </div>

    {{-- Where: the School ERP (website) or the mobile app, as on Settings ->
         Permissions. The same ticks, listed the way each one is laid out. --}}
    <div class="flex flex-col gap-2" data-guide="pages-where">
        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2" role="tablist" aria-label="{{ __('Where') }}">
            @foreach (['web' => [__('School ERP'), __('The website, on a computer or a phone’s browser.')], 'app' => [__('Mobile app'), $appTitle]] as $key => [$name, $about])
                <button type="button" role="tab" wire:click="showPagesFor('{{ $key }}')"
                    aria-selected="{{ $pagesFor === $key ? 'true' : 'false' }}"
                    @class([
                        'flex flex-col items-start gap-0.5 border px-4 py-3 text-left transition-colors duration-200',
                        'border-copper border-l-[3px] bg-surface-tint' => $pagesFor === $key,
                        'border-line bg-surface-raised hover:border-copper' => $pagesFor !== $key,
                    ])>
                    <span class="text-body font-medium text-ink">{{ $name }}</span>
                    <span class="text-sm leading-5 text-ink-muted">{{ $about }}</span>
                </button>
            @endforeach
        </div>
        <p class="text-sm leading-5 text-ink-muted">
            @if ($pagesFor === 'app')
                {{ $user->role?->isForParents()
                    ? __('Listed the way a parent’s app is laid out: the bar at the bottom, the tiles on Home, Smart class and the cards on Home.')
                    : __('Listed the way the staff’s app is laid out: the bar at the bottom, the tiles on Home and the More list, Smart class, Chat and the cards on Home. A screen marked “Soon” is not on the app yet.') }}
            @endif
            {{ __('Many ticks work in both places: ticking one on one side ticks it on the other.') }}
        </p>
    </div>

    {{-- An accordion, as on Settings -> Permissions: a group a panel, in the
         sidebar's order. Which panels are open lives on this wrapper, so a tick
         (a re-render) never snaps one shut, and is remembered in this browser. --}}
    @php
        // "Dashboard · fees" and its siblings are boxes of one panel.
        $panels = [];
        foreach ($catalogue as $heading => $groupRows) {
            [$panelName, $sub] = str_contains($heading, ' · ') ? explode(' · ', $heading, 2) : [$heading, null];
            $panels[$panelName][] = ['sub' => $sub, 'rows' => $groupRows];
        }
        $countOf = function (array $rowsOf) use ($effective) {
            $choosable = collect($rowsOf)->reject(fn ($row) => $row['locked']);

            return [$choosable->filter(fn ($row) => in_array($row['ability'], $effective, true))->count(), $choosable->count()];
        };
    @endphp

    <div class="flex flex-col gap-3" data-guide="pages-grid" wire:key="pages-half-{{ $pagesFor }}"
        x-data="{
            key: @js('login-pages.open.'.$pagesFor),
            open: [],
            init() { try { this.open = JSON.parse(localStorage.getItem(this.key) || '[]') } catch (e) { this.open = [] } },
            all: @js(array_keys($panels)),
            isOpen(h) { return this.open.includes(h) },
            toggle(h) { this.open = this.isOpen(h) ? this.open.filter(x => x !== h) : [...this.open, h]; this.save() },
            setAll(on) { this.open = on ? [...this.all] : []; this.save() },
            save() { try { localStorage.setItem(this.key, JSON.stringify(this.open)) } catch (e) {} },
        }">
        <div class="flex items-center justify-end gap-4">
            <button type="button" x-on:click="setAll(true)" class="t-label text-copper-text transition-colors hover:text-copper">{{ __('Open all') }}</button>
            <button type="button" x-on:click="setAll(false)" class="t-label text-ink-muted transition-colors hover:text-ink">{{ __('Close all') }}</button>
        </div>

        @foreach ($panels as $heading => $groups)
            @php
                [$on, $total] = $countOf(collect($groups)->flatMap(fn ($g) => $g['rows'])->all());
                $panel = 'pages-'.$pagesFor.'-'.$loop->index;
            @endphp

            <section wire:key="pages-{{ $pagesFor }}-{{ $loop->index }}" class="u-hover-shadow flex flex-col border border-line bg-surface-raised" aria-label="{{ $heading }}"
                :class="isOpen(@js($heading)) && 'border-l-[3px] border-l-copper'">
                <header class="flex items-center gap-3 px-4 py-3">
                    <button type="button" x-on:click="toggle(@js($heading))"
                        class="flex min-w-0 flex-1 items-center gap-3 text-left"
                        aria-controls="{{ $panel }}" :aria-expanded="isOpen(@js($heading)).toString()">
                        <svg class="h-4 w-4 shrink-0 text-ink-muted transition-transform duration-200" :class="isOpen(@js($heading)) && 'rotate-90'"
                            viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.17 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd"/></svg>
                        <h2 class="t-overline min-w-0 truncate text-ink">{{ $heading }}</h2>
                        <span @class([
                            't-num ml-auto shrink-0 px-2 py-0.5 text-sm',
                            'bg-surface-tint text-copper-text' => $total > 0 && $on === $total,
                            'bg-amber-fill text-copper-text' => $on > 0 && $on < $total,
                            'bg-surface-sunk text-ink-muted' => $on === 0,
                        ])>{{ $on }}/{{ $total }}</span>
                    </button>
                </header>

                <div id="{{ $panel }}" x-show="isOpen(@js($heading))" x-cloak x-collapse class="border-t border-line">
                @foreach ($groups as $box)
                @if ($box['sub'] !== null)
                    @php [$boxOn, $boxTotal] = $countOf($box['rows']); @endphp
                    <div class="border-b border-line-soft bg-surface-sunk px-4 py-2">
                        <h3 class="t-overline text-ink-soft">
                            {{ $box['sub'] }} <span class="t-num text-ink-muted">· {{ $boxOn }}/{{ $boxTotal }}</span>
                        </h3>
                    </div>
                @endif

                <ul class="flex flex-col">
                    @foreach ($box['rows'] as $row)
                        @php
                            $has = in_array($row['ability'], $effective, true);
                            $override = $overrides[$row['ability']] ?? null;
                            $disabled = $isSuperAdmin || $isSelf || $row['locked'];
                            $inside = $row['inside'] ?? null;
                        @endphp

                        <li class="border-b border-line-soft last:border-b-0" wire:key="ability-{{ $pagesFor }}-{{ $row['ability'] }}">
                            <label @class(['u-row flex items-start gap-3 py-3 pr-4', 'pl-4' => ! $inside, 'pl-12' => $inside, 'cursor-pointer' => ! $disabled, 'cursor-default' => $disabled])>
                                <input
                                    type="checkbox"
                                    class="mt-0.5 h-5 w-5 shrink-0 accent-copper disabled:opacity-60"
                                    @checked($has)
                                    @disabled($disabled)
                                    @unless ($disabled) wire:click="setAbility(@js($row['ability']), {{ $has ? 'false' : 'true' }})" wire:loading.attr="disabled" @endunless
                                />

                                <span class="min-w-0 flex-1">
                                    <span class="flex flex-wrap items-center gap-2">
                                        <span class="text-body leading-6 {{ $has ? 'font-medium text-ink' : 'text-ink-soft' }}">{{ $row['label'] }}</span>
                                        @if ($inside)
                                            <span class="t-overline text-ink-muted">{{ __('Inside :page', ['page' => $inside]) }}</span>
                                        @endif
                                        @unless ($row['ready'])
                                            <span class="t-overline bg-surface-sunk px-1.5 py-0.5 text-ink-muted">{{ __('Soon') }}</span>
                                        @endunless
                                        @if ($row['locked'])
                                            <span class="t-overline bg-surface-sunk px-1.5 py-0.5 text-ink-muted">{{ __('Always') }}</span>
                                        @elseif ($override === true)
                                            <span class="t-overline bg-success-fill px-1.5 py-0.5 text-success">{{ __('Added for them') }}</span>
                                        @elseif ($override === false)
                                            <span class="t-overline bg-warning-fill px-1.5 py-0.5 text-warning">{{ __('Taken away') }}</span>
                                        @endif
                                    </span>
                                    @if ($row['hint'])
                                        <span class="mt-0.5 block text-sm text-ink-muted">{{ $row['hint'] }}</span>
                                    @endif
                                </span>
                            </label>
                            {{-- What the page lets them change, for this person. --}}
                            @if ($row['actions'] !== [])
                                <div @class(['-mt-1 mb-3 flex flex-wrap gap-2 pr-4', 'ml-12' => ! $inside, 'ml-20' => $inside]) role="group" aria-label="{{ __('What :page lets them change', ['page' => $row['label']]) }}">
                                    @foreach ($row['actions'] as $action)
                                        @php
                                            $can = in_array($action['ability'], $effective, true);
                                            $actionOverride = $overrides[$action['ability']] ?? null;
                                            $actionDisabled = $isSuperAdmin || $isSelf || ! $has;
                                        @endphp
                                        <label wire:key="action-{{ $pagesFor }}-{{ $action['ability'] }}" @class([
                                            't-label flex items-center gap-2 border px-2.5 py-1 text-sm transition-colors duration-200',
                                            'border-copper bg-surface-tint text-ink' => $can,
                                            'border-line text-ink-muted' => ! $can,
                                            'cursor-pointer hover:border-copper' => ! $actionDisabled,
                                            'cursor-default opacity-60' => $actionDisabled,
                                        ])>
                                            <input type="checkbox" class="h-4 w-4 accent-copper"
                                                @checked($can) @disabled($actionDisabled)
                                                @unless ($actionDisabled) wire:click="setAbility(@js($action['ability']), {{ $can ? 'false' : 'true' }})" wire:loading.attr="disabled" @endunless />
                                            {{ $action['label'] }}
                                            @if ($actionOverride === true)
                                                <span class="text-success" title="{{ __('Added for them') }}">+</span>
                                            @elseif ($actionOverride === false)
                                                <span class="text-warning" title="{{ __('Taken away') }}">−</span>
                                            @endif
                                        </label>
                                    @endforeach
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
                @endforeach
                </div>
            </section>
        @endforeach
    </div>

@elseif ($tab === 'sessions')
    <x-card :title="__('Signed in now')" tone="raised" :lift="false" data-guide="signed-in">
        @if ($signIns->count() > 0)
            <x-slot:action>
                <x-button variant="ghost-danger" size="sm" data-guide="sign-out-everywhere" wire:click="signOutEverywhere"
                    wire:confirm="{{ $isSelf ? __('Sign yourself out on every other browser and phone? This browser stays signed in.') : __('Sign :name out on every browser and phone? They can sign in again with their password.', ['name' => $firstName]) }}">
                    {{ __('Sign out everywhere') }}
                </x-button>
            </x-slot:action>
        @endif

        @if ($signIns->isEmpty())
            <p class="-mt-2 pb-2 text-body leading-6 text-ink-soft">
                {{ __(':name is not signed in anywhere right now.', ['name' => $firstName]) }}
            </p>
        @else
            <ul class="-mx-6 flex flex-col" data-guide="sign-in-list">
                @foreach ($signIns as $signIn)
                    <li wire:key="signin-{{ $signIn['kind'] }}-{{ $signIn['id'] }}" class="flex items-start gap-4 border-t border-line-soft px-6 py-4 first:border-t-0">
                        <span class="mt-0.5 grid h-9 w-9 shrink-0 place-items-center bg-surface-sunk text-ink-muted" aria-hidden="true">
                            <x-nav-icon :name="$signIn['kind'] === 'app' ? 'key' : 'dashboard'" class="h-4 w-4" />
                        </span>

                        <div class="flex min-w-0 flex-1 flex-col gap-1">
                            <p class="flex flex-wrap items-center gap-2 text-body leading-6 text-ink">
                                {{ $signIn['device'] }}
                                <span class="t-overline bg-surface-sunk px-1.5 py-0.5 text-ink-muted">{{ $signIn['kind'] === 'app' ? __('Phone app') : __('School ERP') }}</span>
                                @if ($signIn['current'])
                                    <span class="t-overline bg-success-fill px-1.5 py-0.5 text-success">{{ __('This browser') }}</span>
                                @endif
                            </p>
                            <p class="flex flex-wrap gap-x-3 text-sm text-ink-muted">
                                <span>{{ $signIn['last_seen'] ? __('Last used :when', ['when' => $signIn['last_seen']->diffForHumans()]) : __('Not used yet') }}</span>
                                @if ($signIn['since'])
                                    <span>{{ __('Signed in :date', ['date' => $signIn['since']->translatedFormat('j M Y')]) }}</span>
                                @endif
                                @if ($signIn['where'])
                                    <span class="t-num">{{ $signIn['where'] }}</span>
                                @endif
                            </p>
                        </div>

                        @unless ($signIn['current'])
                            {{-- {{ }}, not @js: a component's attributes do not run directives. --}}
                            <x-button variant="ghost" size="sm" class="shrink-0"
                                wire:click="endSignIn({{ Js::from($signIn['kind']) }}, {{ Js::from($signIn['id']) }})"
                                wire:confirm="{{ $signIn['kind'] === 'app'
                                    ? __('Sign :name out of the phone app on :device? They can sign in again with their password.', ['name' => $firstName, 'device' => $signIn['device']])
                                    : __('Sign :name out of :device? The page they have open goes to the sign-in page at once. They can sign in again with their password.', ['name' => $firstName, 'device' => $signIn['device']]) }}"
                                data-confirm-title="{{ __('Sign out') }}" data-confirm-label="{{ __('Sign out') }}" data-confirm-danger>{{ __('Sign out') }}</x-button>
                        @endunless
                    </li>
                @endforeach
            </ul>
        @endif
    </x-card>
@endif
