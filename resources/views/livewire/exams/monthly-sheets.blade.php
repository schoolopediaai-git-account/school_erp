<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header :title="$heading['title']" :subtitle="$heading['subtitle']" />

    <x-card tone="raised" :lift="false" wire:key="monthly-{{ $kind }}">
        <div class="flex flex-col gap-6">
            {{-- Class, section and stream (when the class has one), then the month. --}}
            @php $span = $streamOptions !== [] ? 'sm:col-span-6 lg:col-span-3' : 'sm:col-span-6 lg:col-span-4'; @endphp
            <div class="grid grid-cols-1 gap-5 sm:grid-cols-12">
                <div class="{{ $span }}" wire:key="ms-class-{{ $classId }}">
                    <x-form.select name="classId" :label="__('Class')" keyed required wire:model.live="classId"
                        :placeholder="__('Pick a class')" :disabled="$classOptions === []" :options="$classOptions" />
                </div>
                <div class="{{ $span }}" wire:key="ms-section-{{ $classId }}-{{ $sectionId }}">
                    <x-form.select name="sectionId" :label="__('Section')" keyed required wire:model.live="sectionId"
                        :placeholder="$class ? __('Pick a section') : __('Pick a class first')" :disabled="! $class"
                        :options="$sectionOptions" />
                </div>
                @if ($streamOptions !== [])
                    <div class="{{ $span }}" wire:key="ms-stream-{{ $classId }}-{{ $sectionId }}-{{ $streamId }}">
                        <x-form.select name="streamId" :label="__('Stream')" keyed wire:model.live="streamId"
                            :placeholder="__('All streams')" :options="$streamOptions" />
                    </div>
                @endif
                <div class="{{ $span }}" wire:key="ms-month-{{ $month }}">
                    <x-form.select name="month" :label="__('Month')" keyed required wire:model.live="month" :options="$monthOptions" />
                </div>
            </div>

            {{-- The columns: none ticked prints them all. --}}
            <fieldset class="flex flex-col gap-2" wire:key="ms-cols-{{ $classId }}-{{ $sectionId }}">
                <legend class="t-overline mb-1 text-ink-muted">{{ $kind === 'academic' ? __('Subjects') : __('Activity areas') }}</legend>
                @if ($columnOptions === [])
                    <p class="text-sm text-ink-muted">
                        @if ($kind === 'activity')
                            {{ __('No activity area is switched on.') }}
                            @can('settings.lists')
                                <a href="{{ route('settings.lists') }}" wire:navigate class="t-label text-copper-text hover:text-copper">{{ __('Master lists') }} ›</a>
                            @endcan
                        @elseif (! $class)
                            {{ __('Pick a class first') }}
                        @else
                            {{ __(':class has no marked subject on its Exam subjects list for this session.', ['class' => $class->name]) }}
                        @endif
                    </p>
                @else
                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-4">
                        @foreach ($columnOptions as $id => $label)
                            @php $on = in_array($id, $picked, true); @endphp
                            <label wire:key="ms-col-{{ $id }}" @class(['flex cursor-pointer items-center gap-3 border px-3 py-2', 'border-copper bg-surface-tint' => $on, 'border-line' => ! $on])>
                                <input type="checkbox" class="h-4 w-4 shrink-0 accent-copper" @checked($on) wire:click="toggle({{ $id }})" />
                                <span class="text-body text-ink">{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                    <p class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">
                        {{ $kind === 'academic' ? __('None ticked: every subject.') : __('None ticked: every area.') }}
                    </p>
                @endif
            </fieldset>

            <div class="flex flex-col gap-3 border-t border-line pt-5 sm:flex-row sm:items-center sm:justify-between">
                <p class="text-sm text-ink-muted">{{ __('Opens in a new tab to look over: pick the paper, then Print, Download PDF or Download Excel.') }}</p>
                @if ($open)
                    <x-button :href="$open" target="_blank" rel="noopener" data-open-report>{{ __('Open print view') }} ↗</x-button>
                @else
                    <x-button disabled>{{ __('Open print view') }}</x-button>
                @endif
            </div>
        </div>
    </x-card>
</div>
