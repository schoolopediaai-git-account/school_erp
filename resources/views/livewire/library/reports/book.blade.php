{{-- Book history: pick a book (or scan one of its numbers) → who had it, copy by copy. --}}
@if (! $chosenBook)
    <x-card :lift="false" tone="raised" accent="copper" data-print-hide>
        <div class="max-w-xl">
            <x-form.field name="bookSearch" :label="__('Find a book')" wire:model.live.debounce.300ms="bookSearch" :helper="__('Title, author, ISBN or a book number — at least 2 letters')" autofocus />
        </div>

        <div wire:loading.delay wire:target="bookSearch" class="t-overline mt-4 text-ink-muted">{{ __('Searching…') }}</div>

        @if (mb_strlen(trim($bookSearch)) >= 2)
            @if ($bookMatches->isEmpty())
                <p class="mt-5 border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft" wire:loading.remove wire:target="bookSearch">
                    {{ __('No book in :library matches that.', ['library' => $library->name]) }}
                </p>
            @else
                <ul class="mt-5 flex flex-col border-t border-line-soft" wire:loading.remove wire:target="bookSearch" data-book-matches>
                    @foreach ($bookMatches as $match)
                        <li class="border-b border-line-soft" wire:key="bookmatch-{{ $match->id }}">
                            <button type="button" wire:click="pickBook({{ $match->id }})" class="flex w-full flex-wrap items-baseline justify-between gap-x-4 gap-y-1 px-2 py-3 text-left transition-colors hover:bg-surface-tint focus-visible:bg-surface-tint">
                                <span class="min-w-0">
                                    <span class="block font-medium text-ink">{{ $match->title }}</span>
                                    @if ($match->author)
                                        <span class="block text-sm text-ink-muted">{{ $match->author }}</span>
                                    @endif
                                </span>
                                <span class="t-num text-sm text-ink-soft">{{ trans_choice('{0}No copies|{1}1 copy|[2,*]:count copies', $match->copies_count, ['count' => $match->copies_count]) }}</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            @endif
        @else
            <p class="mt-5 text-body text-ink-muted">{{ __('Type a book name, or scan its book number, to see everyone who has had it.') }}</p>
        @endif
    </x-card>
@else
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        <x-print-header :title="__('Who had this book — :library', ['library' => $library->name])" />

        <div class="mb-5 flex flex-wrap items-end justify-between gap-4 border-b border-line-soft pb-4">
            <div class="min-w-0">
                <p class="text-lead text-ink" data-chosen-book>{{ $chosenBook->title }}</p>
                <p class="mt-1 text-sm text-ink-muted">
                    {{ $chosenBook->author ?: __('Author not given') }}
                    · {{ trans_choice('{0}never given out|{1}given out once|[2,*]given out :count times', $paged->total(), ['count' => $paged->total()]) }}
                    @if ($copy && isset($copyOptions[$copy])) · {{ __('Copy :no', ['no' => $copyOptions[$copy]]) }} @endif
                </p>
            </div>
            <div class="flex flex-wrap items-end gap-3" data-print-hide>
                @if (count($copyOptions) > 1)
                    <div class="w-56">
                        <x-form.select name="copy" :label="__('Copy')" wire:model.live="copy" :options="$copyOptions" :keyed="true" :placeholder="__('Every copy')" />
                    </div>
                @endif
                <x-button wire:click="clearBook" variant="ghost" size="sm">{{ __('Another book') }}</x-button>
            </div>
        </div>

        @if ($paged->isEmpty())
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ __('Nobody has taken this book yet') }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ __('Books given out on the Give / take back books page show here.') }}</p>
            </div>
        @else
            @include('livewire.library.reports._issues', ['without' => 'title'])
        @endif
    </x-card>
@endif
