<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Permissions')"
        :subtitle="__('Pick a role, then tick what people with that role can open and do. A change works from their next click: a page that is taken away is refused, and it leaves their menu.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" :href="route('settings.roles')" wire:navigate>{{ __('Roles') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- 12 columns: the role and the School ERP / Mobile app switch on the
         left (4), the list of ticks on the right (8). Stacked below lg. --}}
    <div class="grid grid-cols-1 gap-5 lg:grid-cols-12 lg:gap-x-(--gutter)">
        <aside class="flex flex-col gap-4 lg:sticky lg:top-4 lg:col-span-4 lg:self-start">
            {{-- Which role. Everything on the right is about this one. --}}
            <section class="u-hover-shadow flex flex-col gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:p-5"
                aria-label="{{ __('Which role') }}">
                <div wire:key="role-pick-{{ $roleId }}">
                    <x-form.select
                        name="roleId"
                        :label="__('Role')"
                        keyed
                        wire:model.live="roleId"
                        :options="$roles->mapWithKeys(fn ($r) => [$r->id => $r->name.' · '.trans_choice('{0}no logins|{1}1 login|[2,*]:count logins', $r->users_count, ['count' => $r->users_count])])->all()"
                    />
                </div>

                @if ($role)
                    <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                        <p class="flex items-baseline gap-2">
                            <span class="t-num text-heading-lg leading-7 text-ink">{{ $grantedCount }}<span class="text-ink-muted">/{{ $choosableCount }}</span></span>
                            <span class="text-sm text-ink-muted">{{ __('pages and actions ticked') }}</span>
                        </p>

                        @if (! $roleEditable)
                            <span class="t-overline bg-surface-tint px-2 py-1 text-copper-text">{{ __('Everything, always') }}</span>
                        @elseif ($followsDefaults)
                            <span class="t-overline bg-surface-sunk px-2 py-1 text-ink-muted">{{ __('As it came') }}</span>
                        @else
                            <span class="t-overline bg-amber-fill px-2 py-1 text-copper-text">{{ __('Changed by the school') }}</span>
                        @endif
                    </div>

                    @if ($roleEditable && ! $followsDefaults && $editable)
                        <div>
                            <x-button variant="ghost" size="sm" wire:click="resetRole"
                                wire:confirm="{{ __('Put :role back the way it came? Everything the school changed for it is undone.', ['role' => $role->name]) }}">
                                {{ __('Put back as it came') }}
                            </x-button>
                        </div>
                    @endif
                @endif
            </section>

            @if ($role)
                {{-- Where: the School ERP (website) or the mobile app. The same
                     ticks, listed the way each one is laid out. --}}
                <section class="flex flex-col gap-2" aria-label="{{ __('Where') }}">
                    <p class="t-overline text-ink-muted">{{ __('Where') }}</p>
                    <div class="grid grid-cols-2 gap-2 lg:grid-cols-1" role="tablist">
                        @foreach (['web' => [__('School ERP'), __('The website, on a computer or a phone’s browser.')], 'app' => [__('Mobile app'), $appTitle]] as $key => [$name, $about])
                            <button type="button" role="tab" wire:click="showHalf('{{ $key }}')"
                                aria-selected="{{ $for === $key ? 'true' : 'false' }}"
                                @class([
                                    'flex flex-col items-start gap-0.5 border px-4 py-3 text-left transition-colors duration-200',
                                    'border-copper border-l-[3px] bg-surface-tint' => $for === $key,
                                    'border-line bg-surface-raised hover:border-copper' => $for !== $key,
                                ])>
                                <span class="text-body font-medium text-ink">{{ $name }}</span>
                                <span class="text-sm leading-5 text-ink-muted">{{ $about }}</span>
                            </button>
                        @endforeach
                    </div>
                    <p class="text-sm leading-5 text-ink-muted">
                        {{ __('Many ticks work in both places: “Timetable” opens the Timetable page on the School ERP and the Timetable tab on the app. Ticking it on one side ticks it on the other.') }}
                    </p>
                </section>
            @endif

            @if ($role && ! $roleEditable)
                <p class="border-l-[3px] border-l-copper bg-surface-tint px-4 py-4 text-body leading-6 text-ink-soft">
                    {{ __('Super admin always has every page and every action, and this cannot be changed. So however the other roles are set, somebody can always get back in.') }}
                </p>
            @elseif ($role && ! $editable)
                <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-4 text-body leading-6 text-ink-soft">
                    {{ __('You can see what each role can open, but you cannot change it.') }}
                </p>
            @endif
        </aside>

        <div class="flex min-w-0 flex-col gap-3 lg:col-span-8">
        @if ($role)
            @if ($for === 'app')
                <div class="border-l-[3px] border-l-copper bg-surface-tint px-4 py-3">
                    <p class="t-overline text-copper-text">{{ $appTitle }}</p>
                    <p class="mt-1 text-sm leading-5 text-ink-soft">
                        {{ $role->isForParents()
                            ? __('Listed the way a parent’s app is laid out: the bar at the bottom, the tiles on Home, Smart class and the cards on Home. Every screen shows only the parent’s own children.')
                            : __('Listed the way the staff’s app is laid out: the bar at the bottom, the tiles on Home and the More list, Smart class, Chat and the cards on Home. A screen marked “Soon” is not on the app yet.') }}
                    </p>
                </div>
            @endif

            {{-- An accordion: a group a panel, in the sidebar's own order and under
                 its own headings - so "Leave" is found here where it is found there.
                 Which panels are open lives on this wrapper, not on the panels: a
                 tick re-renders the panels (wire:key carries $version), and the
                 accordion must not snap shut under the person's finger. It is also
                 remembered in this browser, so a return visit opens where they were. --}}
            @php
                // "Dashboard · fees" and its siblings are boxes of one panel: one
                // accordion row, "Dashboard", with each box as a sub-heading
                // inside. Every other group is a panel of its own.
                $panels = [];
                foreach ($catalogue as $heading => $groupRows) {
                    [$panelName, $sub] = str_contains($heading, ' · ') ? explode(' · ', $heading, 2) : [$heading, null];
                    $panels[$panelName][] = ['group' => $heading, 'sub' => $sub, 'rows' => $groupRows];
                }
                $countOf = function (array $rowsOf) use ($granted) {
                    $choosable = collect($rowsOf)->reject(fn ($row) => $row['locked']);

                    return [$choosable->filter(fn ($row) => in_array($row['ability'], $granted, true))->count(), $choosable->count()];
                };
            @endphp

            <div class="flex flex-col gap-3" wire:key="half-{{ $for }}"
                x-data="{
                    key: @js('permissions.open.'.$for),
                    open: [],
                    all: @js(array_keys($panels)),
                    init() { try { this.open = JSON.parse(localStorage.getItem(this.key) || '[]') } catch (e) { this.open = [] } },
                    isOpen(h) { return this.open.includes(h) },
                    toggle(h) { this.open = this.isOpen(h) ? this.open.filter(x => x !== h) : [...this.open, h]; this.save() },
                    setAll(on) { this.open = on ? [...this.all] : []; this.save() },
                    save() { try { localStorage.setItem(this.key, JSON.stringify(this.open)) } catch (e) {} },
                }">
                <div class="flex items-center justify-end gap-4">
                    <button type="button" x-on:click="setAll(true)" class="t-label text-copper-text transition-colors hover:text-copper">{{ __('Open all') }}</button>
                    <button type="button" x-on:click="setAll(false)" class="t-label text-ink-muted transition-colors hover:text-ink">{{ __('Close all') }}</button>
                </div>

                @forelse ($panels as $heading => $groups)
                    @php
                        // Pages ticked, of pages - the Add/Edit/Delete under them
                        // are counted in the total on the left.
                        [$on, $total] = $countOf(collect($groups)->flatMap(fn ($g) => $g['rows'])->all());
                        $panel = 'perm-'.$for.'-'.$loop->index;
                        // One box: its own All/None. Several: every box at once.
                        $allCall = count($groups) > 1 ? 'setPanel' : 'setGroup';
                        $allArg = count($groups) > 1 ? $heading : $groups[0]['group'];
                    @endphp

                    <section wire:key="group-{{ $for }}-{{ $loop->index }}-{{ $role->id }}-{{ $version }}"
                        class="u-hover-shadow flex flex-col border border-line bg-surface-raised" aria-label="{{ $heading }}"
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

                            @if ($editable && $total > 0)
                                <div class="hidden shrink-0 items-center gap-4 sm:flex">
                                    <button type="button" wire:click="{{ $allCall }}(@js($allArg), true)"
                                        class="t-label text-copper-text transition-colors hover:text-copper">{{ __('All') }}</button>
                                    <button type="button" wire:click="{{ $allCall }}(@js($allArg), false)"
                                        class="t-label text-ink-muted transition-colors hover:text-ink">{{ __('None') }}</button>
                                </div>
                            @endif
                        </header>

                        <div id="{{ $panel }}" x-show="isOpen(@js($heading))" x-cloak x-collapse class="border-t border-line">
                        @if ($editable && $total > 0)
                            {{-- On a phone the header has no room: the same two buttons, inside. --}}
                            <div class="flex items-center gap-4 border-b border-line-soft px-4 py-2 sm:hidden">
                                <button type="button" wire:click="{{ $allCall }}(@js($allArg), true)"
                                    class="t-label text-copper-text transition-colors hover:text-copper">{{ __('All') }}</button>
                                <button type="button" wire:click="{{ $allCall }}(@js($allArg), false)"
                                    class="t-label text-ink-muted transition-colors hover:text-ink">{{ __('None') }}</button>
                            </div>
                        @endif

                        @foreach ($groups as $box)
                        @php
                            $rows = $box['rows'];
                            [$boxOn, $boxTotal] = $countOf($rows);
                        @endphp
                        @if ($box['sub'] !== null)
                            <div class="flex items-center gap-3 border-b border-line-soft bg-surface-sunk px-4 py-2">
                                <h3 class="t-overline min-w-0 flex-1 text-ink-soft">
                                    {{ $box['sub'] }} <span class="t-num text-ink-muted">· {{ $boxOn }}/{{ $boxTotal }}</span>
                                </h3>
                                @if ($editable && $boxTotal > 0)
                                    <button type="button" wire:click="setGroup(@js($box['group']), true)"
                                        class="t-label shrink-0 text-copper-text transition-colors hover:text-copper">{{ __('All') }}</button>
                                    <button type="button" wire:click="setGroup(@js($box['group']), false)"
                                        class="t-label shrink-0 text-ink-muted transition-colors hover:text-ink">{{ __('None') }}</button>
                                @endif
                            </div>
                        @endif

                        <ul class="flex flex-col">
                            @foreach ($rows as $row)
                                @php
                                    $has = in_array($row['ability'], $granted, true);
                                    // Unticking this for your own role would take the
                                    // page away mid-click, with no way back.
                                    $selfLock = $ownRole && $has && $row['ability'] === \App\Services\PermissionService::MANAGE;
                                    $disabled = ! $editable || $row['locked'] || $selfLock;
                                    $inside = $row['inside'] ?? null;
                                @endphp

                                <li @class(['flex flex-col gap-2 border-b border-line-soft py-3 pr-4 last:border-b-0', 'pl-4' => ! $inside, 'pl-12' => $inside])
                                    wire:key="row-{{ $for }}-{{ $row['ability'] }}">
                                    <label @class([
                                        'flex items-start gap-3',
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
                                                @if ($inside)
                                                    <span class="t-overline text-ink-muted">{{ __('Inside :page', ['page' => $inside]) }}</span>
                                                @elseif ($row['actions'] !== [])
                                                    <span class="t-overline text-ink-muted">{{ __('Open') }}</span>
                                                @endif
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
                                                <span class="mt-0.5 block text-sm text-ink-muted">{{ __('You cannot untick this for your own role, or you would lose this page. Another admin or the super admin can.') }}</span>
                                            @elseif ($row['hint'])
                                                <span class="mt-0.5 block text-sm text-ink-muted">{{ $row['hint'] }}</span>
                                            @endif
                                        </span>
                                    </label>

                                    {{-- What the page lets them change. Only the ones it has, and
                                         only once they can open the page at all. --}}
                                    @if ($row['actions'] !== [])
                                        <div class="ml-8 flex flex-wrap gap-2" role="group" aria-label="{{ __('What :page lets them change', ['page' => $row['label']]) }}">
                                            @foreach ($row['actions'] as $action)
                                                @php
                                                    $can = in_array($action['ability'], $granted, true);
                                                    // Your own role's right to change permissions, like the page itself.
                                                    $actionDisabled = ! $editable || ! $has
                                                        || ($ownRole && $can && $action['ability'] === \App\Services\PermissionService::MANAGE_EDIT);
                                                @endphp
                                                <label wire:key="action-{{ $for }}-{{ $action['ability'] }}" @class([
                                                    't-label flex items-center gap-2 border px-2.5 py-1 text-sm transition-colors duration-200',
                                                    'border-copper bg-surface-tint text-ink' => $can,
                                                    'border-line text-ink-muted' => ! $can,
                                                    'cursor-pointer hover:border-copper' => ! $actionDisabled,
                                                    'cursor-default opacity-60' => $actionDisabled,
                                                ])>
                                                    <input
                                                        type="checkbox"
                                                        class="h-4 w-4 accent-copper"
                                                        @checked($can)
                                                        @disabled($actionDisabled)
                                                        @unless ($actionDisabled) wire:click="toggle(@js($action['ability']))" wire:loading.attr="disabled" @endunless
                                                    />
                                                    {{ $action['label'] }}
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
                @empty
                    <p class="border border-line bg-surface-raised px-4 py-6 text-center text-body text-ink-muted">{{ __('Nothing for this role here.') }}</p>
                @endforelse
            </div>
        @endif
        </div>
    </div>
</div>
