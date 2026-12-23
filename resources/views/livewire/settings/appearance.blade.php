<div
    class="flex flex-col gap-6 sm:gap-10"
    {{-- The choice is painted onto <html> as it is made, and the saved look
         put back if the page is left unsaved. --}}
    x-data="{
        saved: @js($saved),
        apply(brand, sizes, weights) {
            const root = document.documentElement;
            root.dataset.brand = brand;
            Object.entries(sizes || {}).forEach(([key, px]) => {
                const value = parseInt(px, 10);
                if (value > 0) root.style.setProperty('--fs-' + key, value + 'px');
            });
            {{-- Bold is there only while it is on: app.css makes a kind of
                 text bold only when its --fw-* is set. --}}
            Object.entries(weights || {}).forEach(([key, bold]) => {
                if (bold) root.style.setProperty('--fw-' + key, '{{ \App\Services\AppearanceService::BOLD }}');
                else root.style.removeProperty('--fw-' + key);
            });
        },
        get dirty() {
            return this.$wire.brand !== this.saved.brand
                || Object.keys(this.saved.sizes).some((key) => String(this.$wire.sizes[key]) !== String(this.saved.sizes[key]))
                || Object.keys(this.saved.weights).some((key) => Boolean(this.$wire.weights[key]) !== Boolean(this.saved.weights[key]));
        },
        destroy() {
            this.apply(this.saved.brand, this.saved.sizes, this.saved.weights);
        },
    }"
    x-effect="apply($wire.brand, $wire.sizes, $wire.weights)"
    x-on:appearance-saved.window="saved = $event.detail.saved; if ($event.detail.mode) document.documentElement.dataset.mode = $event.detail.mode"
>
    <x-page-header
        :title="__('Theme & fonts')"
        :subtitle="__('Your own colours, text sizes and bold. Nobody else’s screen changes.')"
    />

    {{-- ------------------------------------------------------------ theme --}}
    <section class="flex flex-col gap-4" aria-labelledby="theme-heading">
        <div>
            <h2 id="theme-heading" class="t-title">{{ __('Colour theme') }}</h2>
            <p class="text-body text-ink-soft">{{ __('The colour of buttons, the menu, highlights and charts.') }}</p>
        </div>

        <div class="grid grid-cols-1 gap-4 md:grid-cols-3" role="radiogroup" aria-labelledby="theme-heading">
            @foreach ($brands as $key => $theme)
                @php $on = $brand === $key; @endphp
                {{-- Each card wears its own theme, so the three can be compared
                     side by side whatever is chosen. --}}
                <button type="button" role="radio" aria-checked="{{ $on ? 'true' : 'false' }}"
                    wire:click="$set('brand', '{{ $key }}')" wire:key="theme-{{ $key }}"
                    data-brand="{{ $key }}"
                    @class([
                        'u-lift flex flex-col gap-4 border-2 bg-surface-raised p-4 text-left transition-colors',
                        'border-copper' => $on,
                        'border-line hover:border-line-strong' => ! $on,
                    ])>
                    <span class="flex h-28 overflow-hidden border border-line" aria-hidden="true">
                        <span class="flex w-[34%] flex-col gap-2 bg-surface-alt p-2.5">
                            <span class="h-2 w-3/4 bg-line"></span>
                            <span class="h-4 border-l-[3px] border-l-amber bg-copper"></span>
                            <span class="h-2 w-2/3 bg-line"></span>
                            <span class="h-2 w-1/2 bg-line"></span>
                        </span>
                        <span class="flex flex-1 flex-col gap-2 bg-surface p-2.5">
                            <span class="h-1 w-full" style="background-image: linear-gradient(90deg, var(--color-amber), var(--color-copper));"></span>
                            <span class="flex gap-1.5">
                                <span class="h-8 flex-1 border-t-2 border-t-copper bg-surface-tint"></span>
                                <span class="h-8 flex-1 border-t-2 border-t-amber bg-amber-fill"></span>
                            </span>
                            <span class="mt-auto flex items-center gap-1.5">
                                <span class="h-5 w-14 bg-copper"></span>
                                <span class="h-5 w-10 border border-line-strong"></span>
                            </span>
                        </span>
                    </span>

                    <span class="flex flex-col gap-1">
                        <span class="flex items-center justify-between gap-2">
                            <span class="text-heading font-medium text-ink">{{ $theme['label'] }}</span>
                            @if ($on)
                                <span class="t-label bg-copper px-2 py-0.5 text-ink-invert">{{ __('Chosen') }}</span>
                            @endif
                        </span>
                        <span class="text-sm text-ink-soft">{{ $theme['note'] }}</span>
                    </span>
                </button>
            @endforeach
        </div>
        @error('brand')
            <p class="text-sm text-error" role="alert">{{ $message }}</p>
        @enderror

        <p class="flex flex-wrap items-center gap-x-2 border-l-[3px] border-l-copper bg-surface-tint px-4 py-3 text-body text-ink-soft">
            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" class="h-5 w-5 shrink-0 text-copper-text" aria-hidden="true"><path d="M15.5 12.5A6.5 6.5 0 0 1 7.5 4.5a6.5 6.5 0 1 0 8 8z"/></svg>
            {{ __('Light or dark is the moon button in the top bar. Like everything on this page, it is yours alone and follows you to any device.') }}
        </p>
    </section>

    {{-- ------------------------------------------------------------ sizes --}}
    <section class="flex flex-col gap-4" aria-labelledby="fonts-heading">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h2 id="fonts-heading" class="t-title">{{ __('Font sizes') }}</h2>
                <p class="text-body text-ink-soft">{{ __('Each kind of text on its own. Move a slider or tick Bold and every page changes as you go, the menu included.') }}</p>
            </div>
            <x-button size="sm" variant="ghost" wire:click="defaults">{{ __('Default sizes & bold') }}</x-button>
        </div>

        <div class="grid grid-cols-1 gap-5 xl:gap-x-(--gutter) xl:grid-cols-[minmax(0,1fr)_22rem] xl:items-start">
            <div class="u-hover-shadow flex flex-col border-t-[3px] border-t-ink bg-surface-raised">
                @foreach ($roles as $key => $role)
                    <div wire:key="size-{{ $key }}"
                        class="grid grid-cols-1 gap-3 border-b border-line-soft px-4 py-4 last:border-b-0 sm:grid-cols-[minmax(0,14rem)_minmax(0,1fr)_auto] sm:items-center sm:gap-5">
                        <div class="min-w-0">
                            <p class="text-body font-medium text-ink">{{ $role['label'] }}</p>
                            <p class="flex flex-wrap items-center gap-1.5 pt-1">
                                @foreach ($role['tags'] as $tag)
                                    <code class="t-num border border-line bg-surface-sunk px-1.5 text-sm text-ink-soft">{{ $tag }}</code>
                                @endforeach
                            </p>
                            <p class="pt-1 text-sm text-ink-muted">{{ $role['where'] }}</p>
                        </div>

                        <div class="flex min-w-0 flex-col gap-2">
                            <input type="range" min="{{ $role['min'] }}" max="{{ $role['max'] }}" step="1"
                                wire:model="sizes.{{ $key }}" class="w-full accent-copper"
                                aria-label="{{ __(':label size', ['label' => $role['label']]) }}" />
                            <p class="truncate text-ink" style="font-size: var(--fs-{{ $key }}); font-weight: var(--fw-{{ $key }}, {{ $role['weight'] }}); line-height: 1.3;">{{ $role['sample'] }}</p>
                        </div>

                        <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
                            <span class="flex items-center gap-2">
                                <input type="number" min="{{ $role['min'] }}" max="{{ $role['max'] }}" inputmode="numeric"
                                    wire:model="sizes.{{ $key }}"
                                    aria-label="{{ __(':label size in pixels', ['label' => $role['label']]) }}"
                                    @class(['u-input t-num w-16 py-1 text-center', 'border-error' => $errors->has("sizes.$key")]) />
                                <span class="text-sm text-ink-muted">px</span>
                            </span>
                            {{-- Bold for this kind of text alone; off is its weight as built. --}}
                            <span class="block w-auto">
                                <x-form.checkbox name="weights.{{ $key }}" :label="__('Bold')"
                                    wire:model="weights.{{ $key }}"
                                    aria-label="{{ __(':label bold', ['label' => $role['label']]) }}" />
                            </span>
                        </div>

                        <p class="text-sm text-ink-muted sm:col-span-3">
                            {{ __(':min – :max px · normally :default', ['min' => $role['min'], 'max' => $role['max'], 'default' => $role['default']]) }}
                        </p>

                        @error("sizes.$key")
                            <p class="text-sm text-error sm:col-span-3" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                @endforeach
                @error('weights')
                    <p class="px-4 pb-4 text-sm text-error" role="alert">{{ $message }}</p>
                @enderror
            </div>

            {{-- The roles together, as a page would put them. --}}
            <aside class="flex flex-col gap-4 border border-line bg-surface p-5 xl:sticky xl:top-[calc(var(--navbar-height)+1.5rem)]" aria-label="{{ __('Preview') }}">
                <p class="t-overline text-ink-muted">{{ __('Preview') }}</p>
                <p class="t-display">{{ __('Marks entry') }}</p>
                <p class="text-lead text-ink-soft">{{ __('Pick a subject and type the marks.') }}</p>
                <p class="t-title">{{ __('Class VIII · English') }}</p>
                <p class="text-heading font-medium text-ink">{{ __('Half Yearly') }}</p>
                <label class="flex flex-col gap-1">
                    <span class="t-overline text-ink-muted">{{ __('Student') }}</span>
                    <input class="u-input" value="Aarav Sharma" readonly />
                </label>
                <table class="w-full text-body">
                    <thead>
                        <tr>
                            <th class="t-overline py-2 text-left font-medium text-ink-muted">{{ __('Name') }}</th>
                            <th class="t-overline py-2 text-right font-medium text-ink-muted">{{ __('Marks') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="border-t border-line-soft"><td class="py-2 text-ink">Bela Rao</td><td class="t-num py-2 text-right text-ink">72.5</td></tr>
                        <tr class="border-t border-line-soft"><td class="py-2 text-ink">Chirag Das</td><td class="t-num py-2 text-right text-ink">AB</td></tr>
                    </tbody>
                </table>
                <p class="t-figure leading-none font-medium text-ink">87%</p>
                <p class="text-sm text-ink-muted">{{ __('Saved at 10:42 · 28 of 40 done') }}</p>
                <div class="flex flex-wrap items-center gap-2">
                    <x-button size="sm">{{ __('Submit') }}</x-button>
                    <span class="t-label bg-success-fill px-2 py-1 text-success">{{ __('Submitted') }}</span>
                </div>
            </aside>
        </div>
    </section>

    {{-- ------------------------------------------------------- everyone --}}
    @if ($forEveryone)
        <x-card :lift="false" :title="__('For everyone')" tone="raised" accent="amber">
            <div class="flex flex-col gap-5">
                <p class="text-body text-ink-soft">
                    {{ __('Give everyone this look, with the light or dark picked here. It replaces their own choice; they can change it again later.') }}
                </p>

                <div class="flex flex-col gap-2">
                    <x-form.radio-group
                        name="everyoneMode"
                        :label="__('Light or dark for everyone')"
                        :options="['light' => __('Light'), 'dark' => __('Dark')]"
                        wire:model="everyoneMode"
                    />
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <x-button
                        variant="ghost"
                        wire:click="applyToEveryone"
                        wire:loading.attr="disabled"
                        wire:target="applyToEveryone"
                        wire:confirm="{{ trans_choice('This changes the look of :count person to the theme, text sizes, bold and light or dark on this page, replacing what they chose. Apply to everyone?|This changes the look of all :count people to the theme, text sizes, bold and light or dark on this page, replacing what each of them chose. Apply to everyone?', $people, ['count' => $people]) }}"
                    >
                        <span wire:loading.remove wire:target="applyToEveryone">{{ __('Apply to everyone') }}</span>
                        <span wire:loading wire:target="applyToEveryone">{{ __('Applying…') }}</span>
                    </x-button>
                    <span class="text-sm text-ink-muted">{{ trans_choice(':count person has a login.|:count people have a login.', $people, ['count' => $people]) }}</span>
                </div>
            </div>
        </x-card>
    @endif

    {{-- ------------------------------------------------------------- save --}}
    <div class="sticky bottom-0 z-20 flex flex-wrap items-center justify-between gap-3 border border-line bg-surface-raised px-4 py-3 sm:px-5"
        style="padding-bottom: max(0.75rem, env(safe-area-inset-bottom));">
        <p class="text-body text-ink-soft">
            <span x-show="dirty" x-cloak><span class="font-medium text-warning">{{ __('Not saved yet') }}</span> — {{ __('press Save to keep them.') }}</span>
            <span x-show="! dirty" class="text-ink-muted">{{ __('Everything here is saved.') }}</span>
        </p>
        <div class="flex flex-wrap items-center gap-3">
            <x-button variant="ghost" wire:click="discard" x-show="dirty" x-cloak>{{ __('Undo changes') }}</x-button>
            <x-button wire:click="save" wire:loading.attr="disabled">{{ __('Save') }}</x-button>
        </div>
    </div>
</div>
