<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Report card designs')"
        :subtitle="__('What a report card prints, and in what order. Drag the blocks, switch them on or off, open one to change it — the preview shows the card as it will print.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" :href="route('exams.results')" wire:navigate>‹ {{ __('Results') }}</x-button>
            <x-button wire:click="create">{{ __('New design') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- The school's designs. --}}
    <div class="flex flex-wrap gap-2" role="tablist" aria-label="{{ __('Designs') }}">
        @foreach ($templates as $t)
            <button type="button" role="tab" wire:key="design-{{ $t->id }}" aria-selected="{{ $t->id === $templateId ? 'true' : 'false' }}"
                wire:click="load({{ $t->id }})"
                @if ($dirty && $t->id !== $templateId) wire:confirm="{{ __('Leave this design without saving your changes?') }}" data-confirm-label="{{ __('Leave') }}" data-confirm-danger @endif
                @class([
                    't-label flex h-11 items-center gap-2 border px-4 transition-colors',
                    'border-copper bg-copper text-ink-invert' => $t->id === $templateId,
                    'border-line-strong text-ink-muted hover:bg-surface-tint hover:text-ink' => $t->id !== $templateId,
                ])>
                {{ $t->name }}
                @if ($t->is_default)
                    <span class="text-xs opacity-80">· {{ __('default') }}</span>
                @endif
            </button>
        @endforeach
    </div>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,27rem)_minmax(0,1fr)] xl:items-start">
        {{-- ================================================== the design --}}
        <div class="flex flex-col gap-5">
            <x-card :lift="false" tone="raised" accent="amber" :title="__('Design')">
                <x-slot:action>
                    <x-row-actions :actions="[
                        $current && ! $current->is_default ? ['label' => __('Make it the default'), 'click' => 'makeDefault'] : null,
                        ['label' => __('Make a copy'), 'click' => 'duplicate'],
                        ['label' => __('Remove'), 'click' => '$set(\'confirmingDelete\', '.$templateId.')', 'danger' => true],
                    ]" />
                </x-slot:action>

                <div class="flex flex-col gap-3">
                    <x-form.field name="name" wire:model.live.debounce.600ms="name" :label="__('Name')" :helper="__('Primary, Middle, Board classes')" />
                    <p class="text-sm text-ink-muted">
                        @if ($current?->is_default)
                            {{ __('The default: every result without a design of its own prints in it.') }}
                        @endif
                        {{ trans_choice('{0}No result uses it by name yet.|{1}One result uses it.|[2,*]:count results use it.', $current?->result_setups_count ?? 0, ['count' => $current?->result_setups_count ?? 0]) }}
                        {{ __('Choose a result’s design on Results, when setting it up.') }}
                    </p>
                </div>
            </x-card>

            <x-card :lift="false" tone="raised" :title="__('Blocks')">
                <div class="flex flex-col gap-3">
                    <p class="-mt-2 text-sm leading-6 text-ink-muted">{{ __('Top to bottom, as they print. Drag by ⋮⋮ or use the arrows; tap a name to change what it shows.') }}</p>

                    <ol class="flex flex-col gap-2" x-data="{ dragging: null, over: null }">
                        @foreach ($layout as $i => $block)
                            <li wire:key="block-{{ $templateId }}-{{ $block['type'] }}"
                                draggable="true"
                                x-on:dragstart="dragging = {{ $i }}; $event.dataTransfer.effectAllowed = 'move'"
                                x-on:dragover.prevent="over = {{ $i }}"
                                x-on:dragleave="over = over === {{ $i }} ? null : over"
                                x-on:drop.prevent="if (dragging !== null && dragging !== {{ $i }}) $wire.move(dragging, {{ $i }}); dragging = null; over = null"
                                x-on:dragend="dragging = null; over = null"
                                :class="{ 'border-copper': over === {{ $i }} && dragging !== {{ $i }}, 'opacity-50': dragging === {{ $i }} }"
                                class="border border-line bg-surface-raised transition-colors">
                                <div class="flex items-center gap-1 px-2 py-1.5">
                                    <span class="cursor-grab px-1 text-ink-muted select-none" aria-hidden="true">⋮⋮</span>
                                    <button type="button" wire:click="openSettings('{{ $block['type'] }}')"
                                        aria-expanded="{{ $openBlock === $block['type'] ? 'true' : 'false' }}"
                                        @class(['flex min-h-10 min-w-0 flex-1 items-center gap-2 text-left text-body', 'text-ink' => $block['on'], 'text-ink-muted line-through decoration-line-strong' => ! $block['on']])>
                                        <span class="truncate">{{ $blockLabels[$block['type']] }}</span>
                                        <span class="text-xs text-ink-muted" aria-hidden="true">{{ $openBlock === $block['type'] ? '▴' : '▾' }}</span>
                                    </button>
                                    <button type="button" wire:click="move({{ $i }}, {{ $i - 1 }})" @disabled($i === 0)
                                        class="flex h-9 w-9 items-center justify-center text-ink-muted transition-colors hover:text-copper disabled:opacity-30"
                                        aria-label="{{ __('Move :block up', ['block' => $blockLabels[$block['type']]]) }}">↑</button>
                                    <button type="button" wire:click="move({{ $i }}, {{ $i + 1 }})" @disabled($i === count($layout) - 1)
                                        class="flex h-9 w-9 items-center justify-center text-ink-muted transition-colors hover:text-copper disabled:opacity-30"
                                        aria-label="{{ __('Move :block down', ['block' => $blockLabels[$block['type']]]) }}">↓</button>
                                    <label class="flex h-9 cursor-pointer items-center gap-2 pl-2">
                                        <span class="sr-only">{{ __('Print :block', ['block' => $blockLabels[$block['type']]]) }}</span>
                                        <input type="checkbox" @checked($block['on']) wire:click="toggle({{ $i }})" class="h-4 w-4 accent-copper" />
                                    </label>
                                </div>
                                @if ($openBlock === $block['type'])
                                    <div class="border-t border-line-soft px-3 py-4">
                                        @include('livewire.exams.partials.design-block', ['i' => $i, 'block' => $block])
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                </div>
            </x-card>

            <x-card :lift="false" tone="raised" :title="__('Page')">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="flex flex-col gap-1">
                        <label for="accent" class="t-overline text-ink-muted">{{ __('Colour of the headings') }}</label>
                        <span class="flex items-center gap-3">
                            <input id="accent" type="color" wire:model.live.debounce.400ms="settings.accent" class="h-10 w-14 cursor-pointer border border-line bg-transparent" />
                            <span class="t-num text-sm text-ink-muted">{{ $settings['accent'] }}</span>
                        </span>
                    </div>
                    <x-form.select name="settings.font" wire:model.live="settings.font" keyed :label="__('Text size')" :options="$fonts" />
                    <x-form.select name="settings.paper" wire:model.live="settings.paper" keyed :label="__('Paper')" :options="$papers" />
                    <x-form.select name="settings.orientation" wire:model.live="settings.orientation" keyed :label="__('Way up')" :options="$orientations" />
                    <div class="sm:col-span-2">
                        <x-form.field name="settings.watermark" wire:model.live.debounce.600ms="settings.watermark" :label="__('Watermark')"
                            :helper="__('Faint words across the page — the school’s name, or ORIGINAL. Leave empty for none.')" />
                    </div>
                </div>
            </x-card>

            {{-- Pinned while the column scrolls, so Save is always to hand. --}}
            <div class="sticky bottom-0 z-20 flex flex-wrap items-center justify-between gap-3 border border-line bg-surface-raised px-4 py-3"
                style="padding-bottom: max(0.75rem, env(safe-area-inset-bottom));">
                <p class="text-sm {{ $dirty ? 'text-warning' : 'text-ink-muted' }}">
                    {{ $dirty ? __('Not saved yet — the preview shows your changes.') : __('Saved') }}
                </p>
                <span class="flex gap-2">
                    @if ($dirty)
                        <x-button variant="ghost" size="sm" wire:click="discard">{{ __('Undo changes') }}</x-button>
                    @endif
                    <x-button size="sm" wire:click="save" wire:loading.attr="disabled" wire:target="save" :disabled="! $dirty">{{ __('Save design') }}</x-button>
                </span>
            </div>
        </div>

        {{-- ================================================== the preview --}}
        <section class="flex flex-col gap-3 xl:sticky xl:top-24" aria-label="{{ __('Preview') }}">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="t-overline text-ink-muted">{{ __('Preview') }}</p>
                @if ($pdfUrl)
                    <x-button variant="ghost" size="sm" :href="$pdfUrl" target="_blank">{{ __('Open as PDF') }} ↗</x-button>
                @endif
            </div>
            @if ($previewUrl)
                <iframe src="{{ $previewUrl }}" title="{{ __('Report card preview') }}"
                    class="h-[75vh] min-h-[28rem] w-full border border-line bg-surface-sunk"></iframe>
            @endif
            <p class="text-sm text-ink-muted">{{ __('Shows the school’s latest result, or a sample card until there is one. The PDF is exactly what prints.') }}</p>
        </section>
    </div>

    @if ($confirmingDelete)
        <x-confirm
            :title="__('Remove :name?', ['name' => $current?->name])"
            :body="__('Results that use it print in the default design instead. Its signatures are removed with it.')"
            :confirm="__('Remove')"
            action="delete"
            cancel="$set('confirmingDelete', null)"
        />
    @endif
</div>
