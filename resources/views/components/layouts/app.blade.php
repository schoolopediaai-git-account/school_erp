<!DOCTYPE html>
@php
    // Theme & fonts (AppearanceService): this person's own theme, text sizes
    // and light or dark - on <html>, so the first paint is right.
    $appearance = app(\App\Services\AppearanceService::class);
    $appearanceSizes = $appearance->cssVariables(auth()->user());
@endphp
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-brand="{{ $appearance->current(auth()->user())['brand'] }}" data-mode="{{ $appearance->modeFor(auth()->user()) }}"@if ($appearanceSizes) style="{{ $appearanceSizes }}"@endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? config('app.name') }} &middot; {{ config('app.name') }}</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Noto+Sans:ital,wght@0,400;0,500;0,600;0,700;1,400&family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">

    {{-- What a picture that cannot load shows instead (resources/js/image-fallback.js). --}}
    <meta name="image-placeholder" content="{{ asset('images/placeholder-image.svg') }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles

    {{-- Livewire builds both of its own URLs from a route's raw URI with the
         base path stripped off (FrontendAssets::js, HandleRequests::getUpdateUri
         both ask the URL generator for absolute:false). At the domain root that
         is fine. Served from a subfolder - schoolopedia.ai.in/school-erp - the
         browser resolves "/livewire/..." against the domain root instead, gets
         a 404, and nothing on the page works: no Livewire, no Alpine, and every
         x-cloak element stays hidden. That is what took the sidebar off the live
         dashboard while the CSS loaded perfectly.

         Livewire looks its update endpoint up as
         document.querySelector('[data-update-uri]') - the first such element in
         the document - so this meta, sitting in the head above Livewire's own
         script tag, is what it finds. url() knows where the app actually lives.

         Both lines are no-ops at the domain root: url() returns exactly what
         Livewire would have produced on its own. --}}
    <meta name="livewire-update-uri" data-update-uri="{{ url('livewire/update') }}">
</head>
@php
    // Editing the wording in place (M22-08): super admin only, and only while
    // the pencil in the top bar is on. Collecting starts here, so everything
    // the page says below is noted.
    $textEdit = auth()->user()?->isSuperAdmin() && session(App\Livewire\TextEditToggle::SESSION_KEY);

    if ($textEdit) {
        app(App\Support\Content\UiTextStore::class)->collect();
    }
@endphp

<body
    class="min-h-dvh"
    data-session-check="{{ route('session.check') }}"
    data-login-url="{{ route('login') }}"
    @if ($textEdit)
        data-text-edit
        data-text-edit-url="{{ url('settings/content/__what__') }}"
        data-text-edit-labels="{{ json_encode([
            'heading' => __('Reword this'),
            'save' => __('Save'),
            'cancel' => __('Cancel'),
            'undo' => __('Use the original'),
            'refused' => __('Only the super admin may change the wording.'),
            'failed' => __('That could not be saved.'),
        ], JSON_UNESCAPED_UNICODE) }}"
    @endif
>
{{--
    App shell. One sidebar decision for the whole app (ADR-018): a drawer below
    lg, a fixed sidebar at lg and above. Alpine owns only the open/closed and
    collapsed state - local UI behaviour, so it never touches the server.

    `collapsed` is persisted per browser rather than per user: it is a viewing
    preference, not data, and a round trip to remember it would be silly. The
    width lives in one CSS variable, so the aside and the content offset both
    follow from a single binding instead of two classes that can disagree.
--}}
<div
    x-data="{ nav: false, collapsed: $persist(false).as('erp-sidebar-collapsed') }"
    :style="collapsed ? '--sidebar-width: 6rem' : ''"
    @keydown.escape.window="nav = false"
>

    {{-- Scrim - drawer only, below lg --}}
    <div
        x-cloak
        x-show="nav"
        x-transition.opacity
        @click="nav = false"
        class="fixed inset-0 z-30 lg:hidden"
        style="background-color: var(--overlay-scrim);"
        aria-hidden="true"
    ></div>

    <aside
        data-print-hide
        x-cloak
        :class="nav ? 'translate-x-0' : '-translate-x-full'"
        class="fixed inset-y-0 left-0 z-40 flex w-(--sidebar-width) flex-col border-r border-line bg-surface-alt transition-transform duration-200 lg:translate-x-0"
    >
        {{-- The crest gets 80px. At 28px a school badge is a smudge, and this
             is the one place the school sees its own identity all day. --}}
        <div class="relative flex flex-col items-center gap-3 border-b border-line px-4 py-5">
            <a href="{{ route('dashboard') }}" wire:navigate class="flex max-w-full flex-col items-center gap-3" :class="collapsed && 'mark-compact'">
                {{-- Rendered once. Two copies behind x-show would put a hidden
                     crest in the DOM ahead of the real one. Framed like the
                     sign-in screen's; smaller on the collapsed rail. --}}
                <x-school-mark size="lg" framed :show-name="false" />

                <span x-show="! collapsed" class="line-clamp-2 text-center text-body leading-tight font-medium text-ink">
                    {{ app(App\Support\Context\SchoolContext::class)->school()?->name ?? config('app.name') }}
                </span>
            </a>

            {{-- Collapse lives here, at the head of the thing it collapses, so
                 the control sits on the edge it moves. Desktop only: on a phone
                 the sidebar is a drawer, and collapsing it would be a second way
                 to hide the same thing. When the rail is narrow there is no
                 corner to spare, so it drops below the crest instead. --}}
            <button
                type="button"
                @click="collapsed = ! collapsed"
                :class="collapsed ? 'static mt-1' : 'absolute top-3 right-3'"
                class="hidden h-8 w-8 place-items-center border border-line text-ink-muted transition-colors hover:bg-surface-sunk hover:text-ink lg:grid"
                :aria-label="collapsed ? @js(__('Expand sidebar')) : @js(__('Collapse sidebar'))"
                :title="collapsed ? @js(__('Expand sidebar')) : @js(__('Collapse sidebar'))"
                :aria-expanded="(! collapsed).toString()"
            >
                <x-nav-icon name="drawer" class="h-4 w-4" />
            </button>

            <button
                type="button"
                @click="nav = false"
                class="t-label absolute top-3 right-3 text-ink-muted lg:hidden"
                aria-label="{{ __('Close navigation') }}"
            >&times;</button>
        </div>

        {{-- Every wire:navigate click draws the sidebar again, which put its
             scroll back at the top: pick an entry low in the menu and it
             vanished from view (owner, 2026-09-14). The scroll is remembered
             for the tab and put back, and if the page's own entry is still out
             of sight - a bookmark, a link from elsewhere - it is brought to the
             middle, so the menu always shows where you are. --}}
        <nav
            class="flex-1 overflow-y-auto px-3 py-4 capitalize"
            aria-label="{{ __('Main') }}"
            {{-- A frame later: the aside is still x-cloak (display none) while
                 this runs, and a hidden box ignores scrollTop. --}}
            x-init="requestAnimationFrame(() => {
                try { const top = sessionStorage.getItem('sidebar-scroll'); if (top !== null) $el.scrollTop = Number(top) } catch (e) {}
                const here = $el.querySelector('[aria-current=page]');
                if (here) {
                    const item = here.getBoundingClientRect(), box = $el.getBoundingClientRect();
                    if (item.top < box.top || item.bottom > box.bottom) {
                        $el.scrollTop += item.top - box.top - (box.height - item.height) / 2;
                    }
                }
            })"
            x-on:scroll.debounce.100ms="(() => { try { sessionStorage.setItem('sidebar-scroll', $el.scrollTop) } catch (e) {} })()"
        >
            @php
                /*
                 | The main menu lives in App\Support\Navigation\Menu, because
                 | Settings -> Permissions offers exactly the same list and
                 | a second copy would drift. Every entry names its ability.
                 */
                // In the school's own order within each group (Settings -> Menu order).
                $sections = \App\Support\Navigation\MenuOrder::apply(\App\Support\Navigation\Menu::sections());

                // An entry shows only to those its ability allows - the same
                // Gate the entry's route checks, so nobody is shown a door
                // they cannot open (Settings -> Permissions decides it).
                // A page marked 'sidebar' => false is reached from another page;
                // one marked 'unless' => X (or [X, Y]) hides from whoever holds one.
                // A dropdown keeps only the pages under it this person may open
                // (a page names its own ability, else the dropdown's), and shows
                // while one is left - the Accounts dropdowns gather pages of
                // several abilities.
                $allowed = fn (?string $ability) => $ability === null
                    || ! \Illuminate\Support\Facades\Gate::has($ability)
                    || \Illuminate\Support\Facades\Gate::allows($ability);
                // System shows to super admin and whoever holds one of its own
                // pages - not for Bank accounts alone, which is under Accounts.
                if (! \App\Support\Access\Abilities::seesSystem(auth()->user())) {
                    unset($sections[__('System')]);
                }

                $sections = collect($sections)
                    ->map(fn (array $items) => array_values(array_filter(array_map(function (array $item) use ($allowed) {
                        if (! ($item['sidebar'] ?? true)
                            || (isset($item['unless']) && \Illuminate\Support\Facades\Gate::any((array) $item['unless']))) {
                            return null;
                        }

                        if (empty($item['children'])) {
                            // A library member's own page: not for anybody else.
                            return $allowed($item['ability'] ?? null)
                                && (empty($item['library_member']) || app(\App\Services\Library\LibraryMembershipService::class)->userIsMember(auth()->user()))
                                    ? $item : null;
                        }

                        // A kid may be a dropdown of its own (Exam reports ->
                        // Consolidated): kept while one of its pages is allowed,
                        // and it opens the first of those on the collapsed rail.
                        $item['children'] = array_values(array_filter(array_map(function (array $kid) use ($allowed, $item) {
                            if (empty($kid['children'])) {
                                return $allowed($kid['ability'] ?? $item['ability'] ?? null) ? $kid : null;
                            }

                            $kid['children'] = array_values(array_filter($kid['children'],
                                fn (array $grand) => $allowed($grand['ability'] ?? $kid['ability'] ?? $item['ability'] ?? null)));

                            return $kid['children'] ? [...$kid, 'route' => $kid['children'][0]['route']] : null;
                        }, $item['children'])));

                        return $item['children'] ? $item : null;
                    }, $items))))
                    ->filter()
                    ->all();

                // Which page of a dropdown is being shown. Pages can share a
                // route and differ by the address (?kind=income, ?report=cash):
                // the one whose 'params' all match wins, else the one with none
                // - unless a page in another dropdown matched (Petty cash under
                // Expenses, Cash closing under Accounts reports: one route).
                $paramsMatch = fn (array $kid) => request()->routeIs($kid['route'])
                    && ($kid['params'] ?? []) !== []
                    && collect($kid['params'])->every(fn ($value, $key) => (string) request()->query($key) === (string) $value);
                $anyParamsMatch = collect($sections)->flatten(1)->pluck('children')->filter()->flatten(1)->contains($paramsMatch);
                $currentKid = function (array $kids) use ($paramsMatch, $anyParamsMatch, &$currentKid): ?int {
                    $plain = null;

                    foreach ($kids as $i => $kid) {
                        // A dropdown inside: current when one of its pages is.
                        if (! empty($kid['children'])) {
                            if ($currentKid($kid['children']) !== null) {
                                return $i;
                            }

                            continue;
                        }

                        if ($paramsMatch($kid)) {
                            return $i;
                        }

                        if (($kid['params'] ?? []) === [] && request()->routeIs($kid['route'])) {
                            $plain ??= $i;
                        }
                    }

                    return $anyParamsMatch ? null : $plain;
                };

                // Whether an entry is the screen being shown. An entry can list
                // the routes it covers ('active'); otherwise its own route, and
                // for an `.index` entry its create and edit screens as well
                // (students.index -> students.*). The breadcrumb asks the same.
                $isCurrent = function (array $item) use ($currentKid): bool {
                    if (! $item['route']) {
                        return false;
                    }

                    if (! empty($item['children']) && ! isset($item['active'])) {
                        return $currentKid($item['children']) !== null;
                    }

                    $patterns = $item['active'] ?? array_filter([
                        $item['route'],
                        \Illuminate\Support\Str::endsWith($item['route'], '.index')
                            ? \Illuminate\Support\Str::beforeLast($item['route'], '.index').'.*'
                            : null,
                    ]);

                    return request()->routeIs(...$patterns);
                };
            @endphp

            @php
                // Only the group holding the page being shown starts open
                // (owner, 2026-10-09); opening another closes it. The rail
                // shows every icon - it has no headings to fold under.
                $openGroup = collect($sections)->search(fn (array $items) => collect($items)->contains(
                    fn (array $item) => $isCurrent($item)));
            @endphp

            <div x-data="{ group: @js($openGroup === false ? null : $openGroup) }">
            @foreach ($sections as $heading => $items)
                @php $groupOpen = $heading === $openGroup; @endphp
                {{-- Dark brown and bold, so a group reads apart from its
                     entries at a glance. --}}
                <button type="button"
                    x-show="! collapsed"
                    x-on:click="group = group === @js($heading) ? null : @js($heading)"
                    :aria-expanded="(group === @js($heading)).toString()"
                    @class([
                        't-overline flex w-full items-center gap-2 px-3 py-2 text-left font-semibold text-copper-text transition-colors hover:text-copper',
                        'mt-4' => ! $loop->first,
                    ])>
                    <span class="flex-1">{{ $heading }}</span>
                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75"
                        class="h-4 w-4 shrink-0 transition-transform duration-200" :class="group === @js($heading) && 'rotate-180'" aria-hidden="true">
                        <path d="M5 8l5 5 5-5" />
                    </svg>
                </button>
                {{-- The rail keeps a rule where the heading was, so the groups
                     stay legible without their words. --}}
                <div @class(['mx-3 mb-3 border-t border-line', 'mt-6' => ! $loop->first]) x-show="collapsed" x-cloak></div>
                <ul class="flex flex-col pt-1" x-show="collapsed || group === @js($heading)" @unless ($groupOpen) x-cloak @endunless>
                    @foreach ($items as $item)
                        <li>
                            @if (! empty($item['children']))
                                {{-- A dropdown (Exam reports): its pages under it,
                                     open while one of them is shown. On the rail,
                                     the icon goes straight to the first page. --}}
                                @php
                                    $kids = $item['children'];
                                    $here = $isCurrent($item);
                                    $kidAt = $currentKid($kids);
                                @endphp
                                <div x-data="{ open: @js($here) }">
                                    <button type="button"
                                        x-on:click="collapsed ? Livewire.navigate(@js(route($kids[0]['route'], $kids[0]['params'] ?? []))) : (open = ! open)"
                                        :aria-expanded="(open && ! collapsed).toString()"
                                        :title="collapsed ? @js($item['label']) : false"
                                        :class="collapsed ? 'justify-center px-0' : 'gap-3 px-3'"
                                        @class([
                                            'u-sheen flex w-full items-center border-l-[3px] py-2.5 text-left t-nav capitalize transition-colors duration-200',
                                            'border-l-amber bg-copper font-medium text-ink-invert hover:bg-copper-deep' => $here,
                                            'u-sheen-light border-l-transparent text-ink-soft hover:bg-surface-tint hover:text-ink' => ! $here,
                                        ])>
                                        <x-nav-icon :name="$item['icon']" />
                                        <span x-show="! collapsed" class="flex-1">{{ $item['label'] }}</span>
                                        <svg x-show="! collapsed" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75"
                                            class="h-4 w-4 shrink-0 transition-transform duration-200" :class="open && 'rotate-180'" aria-hidden="true">
                                            <path d="M5 8l5 5 5-5" />
                                        </svg>
                                    </button>
                                    <ul x-show="open && ! collapsed" x-cloak class="ml-8 flex flex-col border-l border-line py-1">
                                        @foreach ($kids as $kid)
                                            @php $kidHere = $kidAt === $loop->index; @endphp
                                            @if (! empty($kid['children']))
                                                {{-- A dropdown inside the dropdown (Exam reports ->
                                                     Consolidated), open while one of its pages is shown. --}}
                                                @php $grandAt = $currentKid($kid['children']); @endphp
                                                <li x-data="{ open: @js($kidHere) }">
                                                    <button type="button" x-on:click="open = ! open" :aria-expanded="open.toString()"
                                                        @class([
                                                            'flex w-full items-center gap-2 border-l-[3px] -ml-px py-2 pr-3 pl-4 text-left text-sm capitalize transition-colors duration-200',
                                                            'border-l-transparent font-medium text-copper-text hover:bg-surface-tint' => $kidHere,
                                                            'border-l-transparent text-ink-soft hover:bg-surface-tint hover:text-ink' => ! $kidHere,
                                                        ])>
                                                        <span class="flex-1">{{ $kid['label'] }}</span>
                                                        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75"
                                                            class="h-4 w-4 shrink-0 transition-transform duration-200" :class="open && 'rotate-180'" aria-hidden="true">
                                                            <path d="M5 8l5 5 5-5" />
                                                        </svg>
                                                    </button>
                                                    <ul x-show="open" x-cloak class="ml-4 flex flex-col border-l border-line py-1">
                                                        @foreach ($kid['children'] as $grand)
                                                            @php $grandHere = $grandAt === $loop->index; @endphp
                                                            <li>
                                                                <a href="{{ route($grand['route'], $grand['params'] ?? []) }}" wire:navigate
                                                                    @if ($grandHere) aria-current="page" @endif
                                                                    @class([
                                                                        'block border-l-[3px] -ml-px py-2 pr-3 pl-4 text-sm transition-colors duration-200',
                                                                        'border-l-copper bg-surface-tint font-medium text-copper-text' => $grandHere,
                                                                        'border-l-transparent text-ink-soft hover:bg-surface-tint hover:text-ink' => ! $grandHere,
                                                                    ])>{{ $grand['label'] }}</a>
                                                            </li>
                                                        @endforeach
                                                    </ul>
                                                </li>
                                                @continue
                                            @endif
                                            <li>
                                                <a href="{{ route($kid['route'], $kid['params'] ?? []) }}" wire:navigate
                                                    @if ($kidHere) aria-current="page" @endif
                                                    @class([
                                                        'block border-l-[3px] -ml-px py-2 pr-3 pl-4 text-sm transition-colors duration-200',
                                                        'border-l-copper bg-surface-tint font-medium text-copper-text' => $kidHere,
                                                        'border-l-transparent text-ink-soft hover:bg-surface-tint hover:text-ink' => ! $kidHere,
                                                    ])>{{ $kid['label'] }}</a>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @elseif ($item['ready'])
                                <a
                                    href="{{ route($item['route']) }}"
                                    wire:navigate
                                    @if ($isCurrent($item)) aria-current="page" @endif
                                    {{-- Only the rail needs a tooltip: with the
                                         label right there it just repeats itself. --}}
                                    :title="collapsed ? @js($item['label']) : false"
                                    :class="collapsed ? 'justify-center px-0' : 'gap-3 px-3'"
                                    {{-- The current page wears the primary button's
                                         copper, with an amber edge; the rest warm
                                         up on hover. Both get the same light sweep
                                         as a button (u-sheen). --}}
                                    @class([
                                        'u-sheen flex items-center border-l-[3px] py-2.5 t-nav transition-colors duration-200',
                                        'border-l-amber bg-copper font-medium text-ink-invert hover:bg-copper-deep' => $isCurrent($item),
                                        'u-sheen-light border-l-transparent text-ink-soft hover:bg-surface-tint hover:text-ink' => ! $isCurrent($item),
                                    ])
                                >
                                    <x-nav-icon :name="$item['icon']" />
                                    <span x-show="! collapsed">{{ $item['label'] }}</span>
                                    {{-- Games / Quiz: still a link, with a "Coming soon"
                                         badge while the person has nothing to open
                                         (smart-class-elibrary-plan.md 11.0). --}}
                                    @if (isset($item['coming_soon']) && app(\App\Support\SmartClass\SmartClassModules::class)->isComingSoon(auth()->user(), $item['coming_soon']))
                                        <span x-show="! collapsed" data-coming-soon="{{ $item['coming_soon'] }}" @class([
                                            't-overline ml-auto shrink-0 px-1 text-xs leading-5 tracking-normal whitespace-nowrap',
                                            'bg-amber-fill text-copper-text' => ! $isCurrent($item),
                                            'border border-ink-invert text-ink-invert' => $isCurrent($item),
                                        ])>{{ __('Coming soon') }}</span>
                                    @endif
                                </a>
                            @else
                                <span
                                    :class="collapsed ? 'justify-center px-0' : 'gap-3 px-3'"
                                    class="flex items-center border-l-[3px] border-l-transparent py-2.5 t-nav text-ink-muted"
                                    :title="collapsed ? @js($item['label'].' - '.__('Not built yet')) : @js(__('Not built yet'))"
                                >
                                    <x-nav-icon :name="$item['icon']" class="h-5 w-5 shrink-0 opacity-60" />
                                    <span x-show="! collapsed" class="flex-1">{{ $item['label'] }}</span>
                                    <span x-show="! collapsed" class="t-overline text-line-strong">{{ __('Soon') }}</span>
                                </span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endforeach
            </div>
        </nav>

    </aside>

    <div class="lg:pl-(--sidebar-width)" data-print-full>
        {{-- The one sanctioned shadow in the system: it lifts the sticky header
             off content scrolling underneath. Nothing else casts one. --}}
        <header
            data-print-hide
            class="sticky top-0 z-20 flex h-(--navbar-height) items-center gap-4 border-b border-line bg-surface px-(--gutter)"
            style="box-shadow: var(--shadow-navbar);"
        >
            {{-- An icon below lg, not the word: at 360 the bar has to hold the
                 school's identity, the session and the account as well, and
                 "MENU" costs 40px that the school's name needs more. --}}
            <button
                type="button"
                @click="nav = true"
                class="grid h-9 w-9 shrink-0 place-items-center border border-line-strong text-ink lg:hidden"
                aria-label="{{ __('Open navigation') }}"
            >
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="square" class="h-5 w-5" aria-hidden="true">
                    <path d="M3 5.5h14M3 10h14M3 14.5h14"/>
                </svg>
            </button>

            {{-- The school, on a phone. Below lg the sidebar is a closed drawer,
                 so this bar was the only thing on screen and it showed nothing
                 of whose school this is. --}}
            <a href="{{ route('dashboard') }}" wire:navigate class="flex min-w-0 items-center gap-2 lg:hidden">
                <x-school-mark size="sm" :show-name="false" />
                <span class="truncate text-body leading-tight font-medium text-ink">
                    {{ app(App\Support\Context\SchoolContext::class)->school()?->name ?? config('app.name') }}
                </span>
            </a>

            @php
                // Named after the nav entry for this screen, so no page has to
                // remember to set it.
                $crumb = collect($sections)->flatten(1)->first($isCurrent);
            @endphp
            <p class="t-overline hidden truncate text-ink-muted lg:block">{{ $breadcrumb ?? $crumb['label'] ?? __('Dashboard') }}</p>

            <div class="ml-auto flex items-center gap-3">
                {{-- Session picker. Switching moves this user's view only. --}}
                @livewire('session-switcher')
                <span class="t-overline hidden text-ink-muted lg:inline">{{ now()->format('d M Y') }}</span>
                {{-- From lg up these sit in the bar; below lg the bar keeps only the
                     session and the account, and they are rows of the account menu
                     (owner, 2026-10-05) - the chatbot then floats bottom right. --}}
                <div class="hidden items-center gap-3 lg:flex">
                    {{-- The words on the screen, for the super admin only. --}}
                    @livewire('text-edit-toggle', key('text-edit-bar'))
                    {{-- This person's light or dark. --}}
                    @livewire('theme-toggle', key('theme-bar'))
                    {{-- The school assistant's button: livewire:chatbot.chat-drawer
                         teleports it here, so its logic stays in the component. --}}
                    <div id="topbar-chatbot" class="contents"></div>
                    {{-- What has happened that this person should know about. --}}
                    @livewire('notification-bell')
                </div>
                {{-- Staff chat (staff-chat-plan.md 2 item 2): at every width, for
                     staff with chat.use. The count is unread messages in chats
                     that are not muted; the bell's check and the Chat page's
                     poll keep it current (a `chat-unread` event). --}}
                @can('chat.use')
                    @php
                        try {
                            $chatUnread = app(\App\Services\Chat\ChatFeed::class)->badgeCount((int) auth()->id());
                        } catch (\Throwable $e) {
                            // The chat database out of reach must not take every page down with it.
                            report($e);
                            $chatUnread = 0;
                        }
                    @endphp
                    <a
                        href="{{ route('chat.index') }}"
                        wire:navigate
                        x-data="{ count: {{ $chatUnread }} }"
                        x-on:chat-unread.window="count = $event.detail.count"
                        class="relative grid h-9 w-9 shrink-0 place-items-center border border-transparent bg-surface-sunk text-ink-muted transition-colors hover:text-ink"
                        x-bind:aria-label="count ? @js(__('Chat')).concat(' — ', count, ' ', @js(__('unread'))) : @js(__('Chat'))"
                        aria-label="{{ __('Chat') }}"
                        title="{{ __('Chat') }}"
                        data-topbar-chat
                    >
                        <x-nav-icon name="chat" class="h-5 w-5" />
                        <span
                            x-cloak
                            x-show="count > 0"
                            x-text="count > 9 ? '9+' : count"
                            class="t-num absolute -top-2 -right-2 grid h-5 min-w-5 place-items-center rounded-full bg-success px-1 text-sm leading-none font-medium text-ink-invert"
                            data-topbar-chat-count
                        ></span>
                    </a>
                @endcan
                {{-- Account menu. Sign out is a rare, destructive-feeling action,
                     so it sits one deliberate click away under the person it acts
                     on, rather than as a permanent button in the nav.

                     `click.outside` is bound on the wrapper, not the panel: on the
                     panel it would also fire for the trigger, closing the menu in
                     the same click that opened it. --}}
                <div
                    class="relative"
                    x-data="{ account: false }"
                    @click.outside="account = false"
                    @keydown.escape.window="account = false"
                >
                    {{-- Their own photograph when they have one (My profile), the
                         first letter of their name otherwise - and again if the
                         photograph's file cannot be loaded. --}}
                    @php
                        $accountPhoto = auth()->user() ? app(\App\Services\AccountProfileService::class)->photoUrl(auth()->user()) : null;
                        $accountInitial = str(auth()->user()?->name ?? '?')->substr(0, 1)->upper();
                    @endphp
                    <button
                        type="button"
                        @click="account = ! account"
                        class="t-label grid h-9 w-9 place-items-center overflow-hidden border border-transparent bg-surface-sunk text-ink-muted transition-colors hover:text-ink"
                        style="border-radius: var(--radius-avatar);"
                        :class="account ? 'border-line-strong text-ink' : ''"
                        :aria-expanded="account.toString()"
                        aria-haspopup="menu"
                        aria-label="{{ __('Account') }}"
                        data-account-avatar
                    >
                        @if ($accountPhoto)
                            <img src="{{ $accountPhoto }}" alt="" class="h-full w-full object-cover" data-person-photo onerror="this.hidden = true; this.nextElementSibling.hidden = false">
                            <span hidden>{{ $accountInitial }}</span>
                        @else
                            {{ $accountInitial }}
                        @endif
                    </button>

                    <div
                        x-cloak
                        x-show="account"
                        x-transition.opacity.duration.100ms
                        class="absolute top-full right-0 z-30 mt-2 w-64 border border-line bg-surface"
                        style="box-shadow: var(--shadow-navbar);"
                        role="menu"
                    >
                        <div class="border-b border-line px-4 py-3">
                            <p class="t-overline text-ink-muted">{{ __('Signed in as') }}</p>
                            <p class="truncate pt-1 text-body font-medium text-ink">{{ auth()->user()?->name }}</p>
                            <p class="truncate text-sm text-ink-muted">{{ auth()->user()?->email }}</p>
                        </div>

                        {{-- Their own name, mobile, photo and password (My profile). --}}
                        <a
                            href="{{ route('profile') }}"
                            wire:navigate
                            @click="account = false"
                            class="flex items-center justify-between gap-3 border-b border-line px-4 py-3 text-body text-ink transition-colors hover:bg-surface-tint"
                            role="menuitem"
                            data-account-profile
                        >
                            {{ __('My profile') }}
                        </a>

                        @php $unreadNotices = auth()->user()?->unreadNotifications()->count() ?? 0; @endphp
                        <a
                            href="{{ route('notifications.index') }}"
                            wire:navigate
                            @click="account = false"
                            class="flex items-center justify-between gap-3 border-b border-line px-4 py-3 text-body text-ink transition-colors hover:bg-surface-tint"
                            role="menuitem"
                        >
                            {{ __('Notifications') }}
                            <span class="flex items-center gap-2">
                                {{-- Below lg the bell is not in the bar: the count shows here. --}}
                                @if ($unreadNotices)
                                    <span class="t-num grid h-5 min-w-5 place-items-center bg-copper px-1 text-sm leading-none font-medium text-ink-invert lg:hidden">{{ $unreadNotices > 9 ? '9+' : $unreadNotices }}</span>
                                @endif
                                <x-nav-icon name="bell" class="h-4 w-4 text-ink-muted" />
                            </span>
                        </a>

                        {{-- Below lg: the bar's other buttons, as rows here. --}}
                        <div class="lg:hidden">
                            @livewire('theme-toggle', ['menu' => true], key('theme-menu'))
                            @livewire('text-edit-toggle', ['menu' => true], key('text-edit-menu'))
                        </div>

                        <form method="POST" action="{{ route('logout') }}" class="p-2">
                            @csrf
                            <x-button type="submit" variant="ghost" size="sm" block>{{ __('Sign out') }}</x-button>
                        </form>
                    </div>
                </div>
            </div>
        </header>

        {{-- Full width at every size, like the header and sidebar around it.
             No max-width cap: on a wide monitor a centred 1280px column left
             bands of empty paper either side of the tables. --}}
        {{-- The licence is ending (insidedigit/erp-licence, from warn_from): told to
             whoever looks after the school's details, on every page, so it
             is not news on the day everything stops. Not printed. --}}
        @php $licence = app(\Insidedigit\ErpLicence\License::class); @endphp
        @if ($licence->current()->isWarning() && \Illuminate\Support\Facades\Gate::allows('settings.school'))
            @php $licenceEnds = $licence->current(); @endphp
            <div class="border-b border-line bg-warning-fill px-(--gutter) py-2.5 text-sm leading-6 text-warning print:hidden" role="status" data-licence-banner>
                <span class="t-label mr-2">{{ __('Licence') }}</span>
                {{ trans_choice('{0}Your licence ends on :date — today is the last day. :contact.|{1}Your licence ends on :date — 1 day left. :contact.|[2,*]Your licence ends on :date — :count days left. :contact.', $licenceEnds->daysLeft() ?? 0, [
                    'date' => $licenceEnds->validUntil?->format('j M Y'),
                    'count' => $licenceEnds->daysLeft(),
                    'contact' => $licence->contactLine(),
                ]) }}
                @can('settings.licence')
                    <a href="{{ route('settings.licence') }}" wire:navigate class="ml-1 underline">{{ __('Details') }}</a>
                @endcan
            </div>
        @endif

        <main class="px-(--gutter) py-12" data-print-full>
            <div class="w-full">
                {{-- Accounts (multi-company plan §6): the open company's chip on
                     every Accounts page, and a refusal in place of the page for
                     somebody who may open none of the companies. --}}
                @if (request()->routeIs('accounts.*') && ! request()->routeIs('accounts.companies'))
                    @if (\App\Support\Accounts\CompanyAccess::refused())
                        <div class="flex flex-col gap-6" role="alert" dusk="company-refused">
                            <x-page-header :title="__('No accounts company for you')" />
                            <p class="max-w-2xl border-l-[3px] border-l-error bg-surface-sunk px-4 py-3 text-body leading-6 text-ink-soft">
                                {{ \App\Support\Accounts\CompanyAccess::message() }}
                            </p>
                        </div>
                    @else
                        @livewire('accounts.company-switcher', key('company-switcher'))
                        {{ $slot }}
                    @endif
                @else
                    {{ $slot }}
                @endif
            </div>
        </main>
    </div>
</div>

{{-- One "that saved" surface for every screen (x-toast). Individual views
     dispatch a `toast` event or flash session('status'); neither has to build
     its own banner, and none can forget to. --}}
<x-toast />
{{-- Every wire:confirm and "leave without saving?" asks here, never the browser's own box. --}}
<x-confirm-dialog />

{{-- The school assistant: the round Help button and its chat, on every page.
     It draws nothing for somebody who may not use it (ChatbotService::canUse). --}}
@auth
    <livewire:chatbot.chat-drawer />
@endauth

{{-- "+ Add to …" under a list dropdown opens this, on any page; only for
     somebody who may add to the school's lists. --}}
@can('settings.lists:add')
    <livewire:settings.quick-lookup />
@endcan

{{-- The filename is not fixed: Livewire registers livewire.js while
     app.debug is on and livewire.min.js when it is off (FrontendAssets::boot).
     Hardcoding the minified name 404s on a development machine and works in
     production, which is the worst way round to find out. --}}
{{-- Words our scripts say on their own (resources/js/words.js). --}}
<x-script-words />
@livewireScripts(['url' => url(config('app.debug') ? 'livewire/livewire.js' : 'livewire/livewire.min.js')])

@if ($textEdit)
    {{-- Every string this page said, and what the code called it. Written
         here, at the end, because that is when the page has finished saying
         them. Strings with :placeholders are left out: they are not on the
         page as the code wrote them, so nothing could match them. --}}
    <script type="application/json" id="ui-text-map">@json(app(App\Support\Content\UiTextStore::class)->onThisPage())</script>

    <div class="fixed inset-x-0 bottom-0 z-40 border-t border-copper bg-surface-tint px-(--gutter) py-3" data-text-edit-skip>
        <p class="text-body text-ink-soft">
            {{ __('Editing the wording. Click any heading, label or sentence to change it.') }}
            <a href="{{ route('settings.content') }}" class="t-label ml-2 text-copper-text underline underline-offset-4" wire:navigate>{{ __('See every string') }}</a>
        </p>
    </div>
@endif
</body>
</html>
