{{--
 | The open accounts company, at the top of every Accounts page (multi-company
 | plan §6). Nothing at all while the user has only one company to open.
--}}
<div
    @if ($shows)
        x-data
        x-on:keydown.window="if ($event.altKey && $event.key === 'F3') { $event.preventDefault(); $wire.show() }"
    @endif
>
    @if ($shows)
        <div class="mb-8 flex flex-wrap items-center gap-3">
            <button type="button" wire:click="show" wire:loading.attr="disabled" wire:target="show"
                class="u-btn inline-flex max-w-full min-h-11 items-center gap-3 border border-copper bg-copper px-4 py-2 text-left text-ink-invert hover:bg-copper-deep"
                aria-haspopup="dialog" dusk="company-chip"
                title="{{ __('Change company (Alt+F3)') }}">
                <span class="t-label shrink-0 opacity-80">{{ __('Company') }}</span>
                <span class="truncate text-lg leading-6 font-medium">{{ $current->displayName() }}</span>
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-4 shrink-0" aria-hidden="true"><path d="M5 8l5 5 5-5" /></svg>
            </button>
            <span class="t-overline hidden text-ink-muted sm:inline">{{ __('Alt+F3 to change') }}</span>
        </div>

        @if ($open)
            <x-confirm
                :title="__('Open which company’s books?')"
                :body="__('Every Accounts page then shows that company. Only your own view changes.')"
                cancel="hide"
                center
                dusk="company-picker"
            >
                <ul class="mt-5 flex flex-col border-t border-line" x-data x-init="$nextTick(() => $el.querySelector('[aria-current]')?.focus())">
                    @foreach ($companies as $company)
                        @php $here = $company->id === $current->id; @endphp
                        <li wire:key="pick-{{ $company->id }}" class="border-b border-line">
                            <button type="button" wire:click="switchTo({{ $company->id }})" wire:loading.attr="disabled"
                                @if ($here) aria-current="true" @endif
                                dusk="pick-company-{{ $company->id }}"
                                @class([
                                    'flex w-full items-center gap-3 border-l-[3px] px-4 py-3 text-left transition-colors duration-200 focus-visible:outline-2 focus-visible:outline-copper',
                                    'border-l-copper bg-surface-tint' => $here,
                                    'border-l-transparent hover:bg-surface-tint' => ! $here,
                                ])>
                                <span class="min-w-0 flex-1">
                                    <span class="block font-medium text-ink">{{ $company->name }}</span>
                                    <span class="t-num block text-sm text-ink-muted">{{ $company->short_name }}</span>
                                </span>
                                @if ($company->is_default)
                                    <span class="t-overline shrink-0 bg-surface-sunk px-2 py-1 text-ink-muted">{{ __('Default') }}</span>
                                @endif
                                @if ($here)
                                    <span class="t-overline shrink-0 text-copper-text">{{ __('Open now') }}</span>
                                @endif
                            </button>
                        </li>
                    @endforeach
                </ul>
            </x-confirm>
        @endif
    @endif
</div>
