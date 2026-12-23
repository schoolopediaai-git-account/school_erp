{{--
 | Settings -> Server check (App\Livewire\Settings\ServerCheck): this
 | request's time split into database and PHP/Laravel, then
 | OPcache, Laravel caches, PHP, environment and database, each line OK,
 | Warning or Info with what to do. Read-only.
--}}
@php
    $fmt = fn (float $ms) => $checks->ms($ms);
    $dbShare = $request['total'] > 0 ? min(100, (int) round($request['db'] / $request['total'] * 100)) : 0;
    $stateLabel = ['ok' => __('OK'), 'warn' => __('Warning'), 'info' => __('Info')];
    $stateClass = ['ok' => 'text-success', 'warn' => 'text-warning', 'info' => 'text-ink-muted'];
@endphp
<div class="flex flex-col gap-6">
    <x-page-header
        :title="__('Server check')"
        :subtitle="__('Why pages are slow on this server: PHP, OPcache, Laravel’s caches and the database, read from here because the host has no shell. Nothing is changed.')"
    >
        <x-slot:actions>
            <x-button variant="copper" wire:click="recheck" wire:loading.attr="disabled" wire:target="recheck" dusk="server-recheck">
                <span wire:loading.remove wire:target="recheck">{{ __('Check again') }}</span>
                <span wire:loading wire:target="recheck">{{ __('Checking…') }}</span>
            </x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- The verdict first: what to fix, biggest first. --}}
    <div @class(['flex flex-col gap-1 border border-line border-l-4 bg-surface-raised px-4 py-3', 'border-l-success' => $warnings === 0, 'border-l-warning' => $warnings > 0]) role="status" dusk="server-verdict">
        @if (! $opcacheOn)
            <p class="font-medium text-ink">{{ __('OPcache is off - this is most likely why pages are slow.') }}</p>
            <p class="text-ink-soft">{{ __('Without OPcache PHP reads and compiles every Laravel file on every page. Ask the host to turn OPcache on in Select PHP Version → Options.') }}</p>
        @elseif ($warnings > 0)
            <p class="font-medium text-ink">{{ trans_choice('{1}1 thing to fix - see the Warning line below.|[2,*]:count things to fix - see the Warning lines below.', $warnings, ['count' => $warnings]) }}</p>
        @else
            <p class="font-medium text-ink">{{ __('Nothing to fix found on this server.') }}</p>
        @endif
    </div>

    {{-- This request --}}
    <section class="flex flex-col gap-4" aria-labelledby="server-request" dusk="server-request">
        <h2 id="server-request" class="text-lg leading-7 font-medium text-ink">{{ __('This request') }}</h2>
        <div class="grid grid-cols-1 gap-6 sm:grid-cols-3 lg:grid-cols-12 lg:gap-x-(--gutter)">
            <x-stat class="lg:col-span-4" :index="0" accent="ink" :label="__('Total time')" :value="$fmt($request['total'])" :meta="__('From the request’s start until these figures were taken')" :note="__('How long this page took to build on the server.')" />
            <x-stat class="lg:col-span-4" :index="1" accent="copper" :label="__('Database')" :value="$fmt($request['db'])" :progress="$dbShare"
                :meta="__(':pct% of the time - every query of this request', ['pct' => $dbShare])" :note="__('Time spent waiting for the database.')" />
            <x-stat class="lg:col-span-4" :index="2" accent="amber" :label="__('PHP and Laravel')" :value="$fmt($request['php'])" :progress="100 - $dbShare"
                :meta="__(':pct% of the time - loading and running the code', ['pct' => 100 - $dbShare])" :note="__('Time spent running the ERP’s own code.')" />
        </div>
        <p class="text-sm text-ink-muted">{{ __('If the database is a small part of the total, the time goes to PHP and Laravel: OPcache and the caches below are what fix it. Check again measures a fresh request.') }}</p>
    </section>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-12 lg:items-start lg:gap-x-(--gutter)">
        @foreach ($sections as $key => $section)
            <section wire:key="server-{{ $key }}" class="flex flex-col border border-line bg-surface-raised lg:col-span-6" aria-labelledby="server-{{ $key }}-title" dusk="server-{{ $key }}">
                <h2 id="server-{{ $key }}-title" class="border-b border-line px-4 py-3 text-lg leading-7 font-medium text-ink">{{ $section['title'] }}</h2>
                <ul role="list">
                    @foreach ($section['lines'] as $line)
                        <li class="flex flex-col gap-1 border-b border-line-soft px-4 py-3 last:border-b-0 sm:flex-row sm:items-start sm:gap-4">
                            <span @class(['t-label w-20 shrink-0 text-sm', $stateClass[$line['state']]])>{{ $stateLabel[$line['state']] }}</span>
                            <span class="min-w-0 flex-1">
                                <span class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                                    <span class="font-medium text-ink">{{ $line['label'] }}</span>
                                    <span class="t-num min-w-0 break-words text-ink-soft">{{ $line['value'] }}</span>
                                </span>
                                @if ($line['fix'])
                                    <span class="mt-1 block text-sm break-words text-ink-muted">{{ $line['fix'] }}</span>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    </div>
</div>
