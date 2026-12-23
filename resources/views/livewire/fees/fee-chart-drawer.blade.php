{{--
 | "+ New fee chart" and "Change <chart>" (FeeChartDrawer): a chart's name
 | and the classes on it. Every class is listed with where it is now; a
 | refusal is shown here in the services' own words. A class on this chart
 | as an extra chart (2026-11-01) is listed without a tick: the ticks are
 | each class's first (main) chart.
--}}
<div class="contents">
    @if ($open)
        @php
            $locked = $closed || ! $canSave;
        @endphp
        <x-drawer wire:key="fee-chart-drawer" close="close" :label="$chartId ? __('Fee chart') : __('New fee chart')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ $chartId ? __('Fee chart') : __('New fee chart') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium break-words text-ink" dusk="chart-drawer-title">{{ $chartId ? $chart?->name : __('A separate chart for some classes') }}</h2>
                <p class="pt-2 text-sm text-ink-soft">
                    {{ __('Each fee chart has its own classes and looks just like the first one, like one chart for small classes and one for big classes. The ticks here are each class\'s first chart. To put a class on a second chart too, use Add class on that chart.') }}
                </p>
            </x-slot:header>

            @if ($closed)
                <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-soft">{{ __('This session is closed, so its fee charts cannot change.') }}</p>
            @endif

            @if ($refusal)
                <div class="mb-6 max-w-3xl border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert" dusk="chart-refusal">{{ $refusal }}</div>
            @endif

            <fieldset @disabled($locked) class="flex max-w-3xl flex-col gap-8">
                <legend class="sr-only">{{ __('Fee chart') }}</legend>

                <div class="sm:max-w-md">
                    <x-form.field name="name" :label="__('Name')" :placeholder="__('e.g. Junior classes')" wire:model.blur="name" :helper="__('Shown on the button above the chart.')" required maxlength="60" dusk="chart-name" autofocus />
                </div>

                <div class="flex flex-col gap-3">
                    <p class="t-label text-sm text-ink-soft">{{ __('Classes on this chart') }}</p>
                    @if ($classes === [])
                        <p class="text-body text-ink-muted">{{ __('There are no classes yet. Add them on Classes, then come back.') }}</p>
                    @else
                        <ul class="grid grid-cols-1 gap-x-8 border-t border-line-soft sm:grid-cols-2" dusk="chart-classes">
                            @foreach ($classes as $class)
                                <li class="border-b border-line-soft py-2.5" wire:key="chart-class-{{ $class['id'] }}">
                                    @if ($class['extra'])
                                        {{-- On this chart as an extra chart: not this drawer's to move. --}}
                                        <div class="flex items-start gap-3 text-body leading-6 text-ink" dusk="chart-extra-{{ $class['id'] }}">
                                            <span class="mt-1 h-4 w-4 shrink-0 text-center text-ink-muted" aria-hidden="true">–</span>
                                            <span class="min-w-0">
                                                <span class="block">{{ $class['name'] }}</span>
                                                <span class="block text-sm text-ink-muted">{{ $class['where'] }}</span>
                                            </span>
                                        </div>
                                    @else
                                        <label class="flex items-start gap-3 text-body leading-6 text-ink">
                                            <input type="checkbox" value="{{ $class['id'] }}" wire:model.live="picked" class="mt-1 h-4 w-4 shrink-0 accent-copper" dusk="chart-class-{{ $class['id'] }}" />
                                            <span class="min-w-0">
                                                <span class="block">{{ $class['name'] }}</span>
                                                @if ($class['where'])
                                                    <span class="block text-sm text-ink-muted">{{ $class['where'] }}</span>
                                                @endif
                                            </span>
                                        </label>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                        <p class="text-sm text-ink-muted">{{ __('A class ticked from another chart moves here with its fees. A class not on any chart yet is added to this one.') }}</p>
                    @endif
                </div>

                @if ($leaving !== [])
                    {{-- Unticked from this chart: they must land on another one. --}}
                    <div class="flex flex-col gap-3 border-l-[3px] border-l-copper bg-surface-tint px-4 py-3" dusk="chart-leaving">
                        <p class="text-body text-ink-soft">
                            {{ trans_choice('{1}:list is taken off this chart.|[2,*]:list are taken off this chart.', count($leaving), ['list' => implode(', ', $leaving)]) }}
                            @if (count($others) === 1)
                                {{ __('It goes to :chart.', ['chart' => reset($others)]) }}
                            @endif
                        </p>
                        @if (count($others) > 1)
                            <div class="sm:max-w-sm">
                                <x-form.select name="goesTo" :label="__('Move to')" :options="$others" :keyed="true" :placeholder="__('Pick a chart')" wire:model="goesTo" required dusk="chart-goes-to" />
                            </div>
                        @endif
                    </div>
                @endif
            </fieldset>

            <x-slot:footer>
                <div class="flex w-full flex-wrap items-center justify-between gap-3">
                    <div class="flex flex-wrap gap-3">
                        @unless ($locked)
                            <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save" dusk="chart-save-drawer">
                                <span wire:loading.remove wire:target="save">{{ $chartId ? __('Save') : __('Make the chart') }}</span>
                                <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                            </x-button>
                        @endunless
                        <x-button variant="ghost" x-on:click="shut()" dusk="chart-cancel">{{ $locked ? __('Close') : __('Cancel') }}</x-button>
                    </div>
                    @if ($canDelete && ! $closed)
                        <x-button variant="ghost-danger" wire:click="askDelete" dusk="chart-delete">{{ __('Delete chart') }}</x-button>
                    @endif
                </div>
            </x-slot:footer>
        </x-drawer>

        @if ($confirmingDelete && $chart)
            <x-confirm
                :title="__('Delete :chart?', ['chart' => $chart->name])"
                :body="__('The :chart button goes. No fees or bills change. A chart that still has classes, or fee heads shown only on it, cannot be deleted - move them to another chart first.', ['chart' => $chart->name])"
                :confirm="__('Delete chart')"
                action="delete"
                cancel="cancelDelete"
            />
        @endif
    @endif
</div>
