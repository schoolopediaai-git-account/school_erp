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
    <link href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600&family=Geist+Mono:wght@400;500&display=swap" rel="stylesheet">

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles

    {{-- Livewire builds both of its own URLs from a route's raw URI with the
         base path stripped off (FrontendAssets::js, HandleRequests::getUpdateUri
         both ask the URL generator for absolute:false). At the domain root that
         is fine. Served from a subfolder - insidedigit.com/school-erp - the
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
    @if ($textEdit)
        data-text-edit
        data-text-edit-url="{{ url('settings/content/__what__') }}"
        data-text-edit-labels="{{ json_encode([
            'heading' => __('Reword this'),
            'save' => __('Save'),
            'cancel' => __('Never mind'),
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
            class="flex-1 overflow-y-auto px-3 py-4"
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
            x-on:scroll.debounce.100ms="try { sessionStorage.setItem('sidebar-scroll', $el.scrollTop) } catch (e) {}"
        >
            @php
                /*
                 | The main menu lives in App\Support\Navigation\Menu, because
                 | Settings -> Permissions offers exactly the same list and
                 | a second copy would drift. Every entry names its ability.
                 */
                $sections = \App\Support\Navigation\Menu::sections();

                // An entry shows only to those its ability allows - the same
                // Gate the entry's route checks, so nobody is shown a door
                // they cannot open (Settings -> Permissions decides it).
                $sections = collect($sections)
                    ->map(fn (array $items) => array_values(array_filter($items, fn (array $item) => ! isset($item['ability'])
                        || ! \Illuminate\Support\Facades\Gate::has($item['ability'])
                        || \Illuminate\Support\Facades\Gate::allows($item['ability']))))
                    ->filter()
                    ->all();

                // Whether an entry is the screen being shown. An entry can list
                // the routes it covers ('active'); otherwise its own route, and
                // for an `.index` entry its create and edit screens as well
                // (students.index -> students.*). The breadcrumb asks the same.
                $isCurrent = function (array $item): bool {
                    if (! $item['route']) {
                        return false;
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

            @foreach ($sections as $heading => $items)
                <p class="t-overline px-3 pt-6 pb-3 text-ink-muted first:pt-0" x-show="! collapsed">{{ $heading }}</p>
                {{-- The rail keeps a rule where the heading was, so the groups
                     stay legible without their words. --}}
                <div class="mx-3 mt-6 mb-3 border-t border-line first:mt-0" x-show="collapsed" x-cloak></div>
                <ul class="flex flex-col">
                    @foreach ($items as $item)
                        <li>
                            @if ($item['ready'])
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
                {{-- The words on the screen, for the super admin only. --}}
                @livewire('text-edit-toggle')
                {{-- This person's light or dark. --}}
                @livewire('theme-toggle')
                {{-- What has happened that this person should know about. --}}
                @livewire('notification-bell')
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
                    <button
                        type="button"
                        @click="account = ! account"
                        class="t-label grid h-9 w-9 place-items-center border border-transparent bg-surface-sunk text-ink-muted transition-colors hover:text-ink"
                        :class="account ? 'border-line-strong text-ink' : ''"
                        :aria-expanded="account.toString()"
                        aria-haspopup="menu"
                        aria-label="{{ __('Account') }}"
                    >{{ str(auth()->user()?->name ?? '?')->substr(0, 1)->upper() }}</button>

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

                        <a
                            href="{{ route('notifications.index') }}"
                            wire:navigate
                            @click="account = false"
                            class="flex items-center justify-between gap-3 border-b border-line px-4 py-3 text-body text-ink transition-colors hover:bg-surface-tint"
                            role="menuitem"
                        >
                            {{ __('Notifications') }}
                            <x-nav-icon name="bell" class="h-4 w-4 text-ink-muted" />
                        </a>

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
        <main class="px-(--gutter) py-12" data-print-full>
            <div class="w-full">
                {{ $slot }}
            </div>
        </main>
    </div>
</div>

{{-- One "that saved" surface for every screen (x-toast). Individual views
     dispatch a `toast` event or flash session('status'); neither has to build
     its own banner, and none can forget to. --}}
<x-toast />

{{-- The filename is not fixed: Livewire registers livewire.js while
     app.debug is on and livewire.min.js when it is off (FrontendAssets::boot).
     Hardcoding the minified name 404s on a development machine and works in
     production, which is the worst way round to find out. --}}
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
