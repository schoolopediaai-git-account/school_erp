{{-- The school's layouts, a card each; then the samples to start from. --}}
<div class="flex flex-col gap-8">
    @if ($layouts->isEmpty())
        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10">
            <p class="text-body text-ink">{{ __('No layout yet, so no report card can print.') }}</p>
            <p class="text-sm text-ink-muted">
                {{ __('Make one for each kind of card the school prints — say Classes I to V, VI to VIII, and IX to XII. Scan a blank card, or use the PDF the press made.') }}
                @if ($samples !== [])
                    {{ __('Or start from a sample below and move its values to fit.') }}
                @endif
            </p>
            <x-button size="sm" wire:click="newLayout">{{ __('New layout') }}</x-button>
        </div>
    @else
        <div class="grid grid-cols-1 gap-5 md:grid-cols-2 2xl:grid-cols-3">
            @foreach ($layouts as $l)
                @php
                    $pages = (array) $l->pages;
                    $placed = count((array) $l->fields);
                @endphp
                <x-card :title="$l->name" tone="raised" :lift="false" wire:key="layout-{{ $l->id }}">
                    <div class="flex flex-col gap-4">
                        {{-- The pages as they were uploaded, small. --}}
                        <div class="flex gap-3 overflow-x-auto pb-1">
                            @forelse ($pages as $i => $p)
                                <button type="button" wire:click="open({{ $l->id }})" wire:key="thumb-{{ $l->id }}-{{ $i }}"
                                    class="shrink-0 border border-line bg-surface-sunk transition-colors hover:border-copper"
                                    aria-label="{{ __('Open page :n of :name', ['n' => $i + 1, 'name' => $l->name]) }}">
                                    <img src="{{ route('exams.report.layouts.page', ['layout' => $l->id, 'page' => $i]) }}?v={{ substr(md5((string) ($p['path'] ?? '')), 0, 8) }}"
                                        alt="" loading="lazy" class="block h-36 w-auto max-w-none" />
                                </button>
                            @empty
                                <div class="flex h-36 w-full items-center justify-center border border-dashed border-line bg-surface-sunk px-4 text-center text-sm text-ink-muted">
                                    {{ __('No pages yet — open it to upload the card.') }}
                                </div>
                            @endforelse
                        </div>

                        <p class="text-sm text-ink-muted">
                            <span class="t-num">{{ $l->paper }}</span> · {{ $orientations[$l->orientation] ?? $l->orientation }}
                            · {{ trans_choice('{0}no page|{1}1 page|[2,*]:count pages', count($pages), ['count' => count($pages)]) }}
                            · {{ trans_choice('{0}no value placed yet|{1}1 value placed|[2,*]:count values placed', $placed, ['count' => $placed]) }}
                        </p>

                        @php $range = $rangeLabel($l->classes); @endphp
                        <div class="flex flex-wrap gap-1.5">
                            @if ($range && $l->classes->count() > 1)
                                <span class="border border-line bg-surface-sunk px-2 py-0.5 text-sm text-ink" data-range>{{ $range }}</span>
                            @else
                            @forelse ($l->classes as $c)
                                <span class="border border-line bg-surface-sunk px-2 py-0.5 text-sm text-ink-soft" wire:key="chip-{{ $l->id }}-{{ $c->id }}">{{ $c->name }}</span>
                            @empty
                                <span class="border-l-[3px] border-l-warning bg-warning-fill px-3 py-1 text-sm text-ink">{{ __('No class — nothing prints from it.') }}</span>
                            @endforelse
                            @endif
                        </div>

                        <div class="flex flex-wrap gap-2 border-t border-line-soft pt-4">
                            <x-button size="sm" wire:click="open({{ $l->id }})">{{ __('Edit') }}</x-button>
                            @if (! empty($l->pages))
                                <x-button size="sm" variant="ghost" :href="route('exams.report.layouts.preview', $l->id)" target="_blank"
                                    title="{{ __('Filled with a made-up student') }}" data-preview>{{ __('Preview') }}</x-button>
                            @endif
                            <x-button size="sm" variant="ghost" wire:click="openTest({{ $l->id }})">{{ __('Test print') }}</x-button>
                            <x-button size="sm" variant="ghost" wire:click="editDetails({{ $l->id }})">{{ __('Details') }}</x-button>
                            <x-button size="sm" variant="ghost-danger" class="sm:ml-auto" wire:click="$set('confirmingDelete', {{ $l->id }})">{{ __('Remove') }}</x-button>
                        </div>
                    </div>
                </x-card>
            @endforeach
        </div>
    @endif

    @if ($samples !== [])
        <section class="flex flex-col gap-4" aria-labelledby="samples-heading">
            <div class="flex flex-col gap-1 border-t border-line pt-5">
                <h2 id="samples-heading" class="t-title text-xl">{{ __('Start from a sample') }}</h2>
                <p class="text-sm text-ink-muted">{{ __('A card other schools print, with its values already placed. Install it for your classes, then upload your own card over its pages and move what does not fit.') }}</p>
            </div>
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2 2xl:grid-cols-3">
                @foreach ($samples as $key => $sample)
                    <div class="flex flex-col gap-3 border border-line-soft bg-surface-raised p-5" wire:key="sample-{{ $key }}">
                        <p class="font-medium text-ink">{{ $sample['name'] ?? $key }}</p>
                        <p class="text-sm text-ink-muted">
                            <span class="t-num">{{ $sample['paper'] ?? 'A4' }}</span> · {{ $orientations[$sample['orientation'] ?? 'portrait'] ?? '' }}
                            · {{ trans_choice('{1}1 page|[2,*]:count pages', max(1, count((array) ($sample['pages'] ?? []))), ['count' => count((array) ($sample['pages'] ?? []))]) }}
                            @if (! empty($sample['classes']))
                                · {{ __('for :classes', ['classes' => implode(', ', (array) $sample['classes'])]) }}
                            @endif
                        </p>
                        <div class="flex flex-wrap gap-2">
                            {{-- See it filled with a made-up student before installing it. --}}
                            <x-button size="sm" variant="ghost" :href="route('exams.report.layouts.sample-preview', $key)" target="_blank" data-sample-preview>{{ __('Preview') }}</x-button>
                            <x-button size="sm" variant="ghost" wire:click="startSample('{{ $key }}')">{{ __('Use this sample') }}</x-button>
                        </div>
                    </div>
                @endforeach
            </div>
        </section>
    @endif
</div>
