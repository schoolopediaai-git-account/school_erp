{{--
 | Settings → Content (M22-08): the words the application says.
 |
 | Three thousand strings, so the screen is a search before it is a list. The
 | table follows the project's rule - cards below 768, the string pinned above
 | them - and the editor opens inside the row it belongs to rather than in a
 | modal, because the words around it are the context.
--}}
<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Content')"
        :subtitle="__('Every heading, sentence, label and button in the application, and what you would rather it said. A change here reaches every screen that says the same thing.')"
    >
        <x-slot:actions>
            <span class="t-overline border border-line-soft bg-surface-tint px-3 py-2 text-copper-text">
                {{ __('Super admin only') }}
            </span>
        </x-slot:actions>
    </x-page-header>

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <x-stat :label="__('Strings')" :value="number_format($total)" />
        <x-stat
            :label="__('In your words')"
            :value="number_format($changedCount)"
            :accent="$changedCount > 0 ? 'copper' : 'stone'"
        />
        <x-stat :label="__('Showing')" :value="number_format($rows->total())" />
    </div>

    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        <div class="mb-5 flex flex-wrap items-end gap-4 border-b border-line-soft pb-4">
            <div class="grid flex-1 grid-cols-1 gap-4 sm:grid-cols-2 sm:max-w-2xl">
                <x-form.field
                    name="search" :label="__('Search')"
                    wire:model.live.debounce.400ms="search"
                    placeholder="{{ __('Any word on any screen') }}"
                />
                <x-form.select
                    name="screen" :label="__('Screen')"
                    :options="collect($screens)->mapWithKeys(fn ($s) => [$s => $s])->all()"
                    :placeholder="__('Every screen')"
                    wire:model.live="screen"
                />
            </div>

            <div class="pb-1">
                <x-form.checkbox name="changed" :label="__('Only what I have changed')" wire:model.live="changed" />
            </div>
        </div>

        @if ($rows->isEmpty())
            <p class="px-2 py-10 text-center text-body text-ink-muted">
                {{ __('Nothing matches. Try a shorter word — the search looks inside the sentence.') }}
            </p>
        @else
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[46rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="border-b border-line">
                            <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('What it says') }}</th>
                            <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Where') }}</th>
                            <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Changed by') }}</th>
                            <th class="px-6 py-3 t-overline text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr class="border-b border-line-soft" wire:key="text-{{ $row->id }}">
                                <td data-cell="identity" class="px-6 py-3">
                                    <span class="block text-ink">{{ $row->text() }}</span>
                                    @if ($row->isChanged())
                                        <span class="mt-1 block text-sm text-ink-muted">
                                            {{ __('Originally: :words', ['words' => $row->source]) }}
                                        </span>
                                    @endif
                                    @if ($row->has_placeholders)
                                        <span class="t-overline mt-1 block text-ink-muted">
                                            {{ __('Has a filled-in part — keep the :word bits') }}
                                        </span>
                                    @endif
                                </td>
                                <td data-label="{{ __('Where') }}" class="px-4 py-3 text-ink-soft">
                                    {{ collect($row->seen_on ?? [])->take(2)->implode(', ') ?: '—' }}
                                    @if (count($row->seen_on ?? []) > 2)
                                        <span class="block text-sm text-ink-muted">
                                            {{ trans_choice('{1}and 1 more screen|[2,*]and :count more screens', count($row->seen_on) - 2, ['count' => count($row->seen_on) - 2]) }}
                                        </span>
                                    @endif
                                </td>
                                <td data-label="{{ __('Changed by') }}" class="px-4 py-3 text-ink-soft">
                                    {{ $row->isChanged() ? ($row->updatedBy?->name ?? __('Somebody')) : '—' }}
                                </td>
                                <td data-cell="actions" class="px-6 py-3 text-right whitespace-nowrap">
                                    <x-button wire:click="edit({{ $row->id }})" variant="ghost" size="sm">{{ __('Reword') }}</x-button>
                                    @if ($row->isChanged())
                                        <x-button wire:click="useOriginal({{ $row->id }})" variant="ghost" size="sm">{{ __('Undo') }}</x-button>
                                    @endif
                                </td>
                            </tr>

                            @if ($editingId === $row->id)
                                <tr class="border-b border-line-soft bg-surface-alt" wire:key="edit-{{ $row->id }}">
                                    <td colspan="4" class="px-6 py-5">
                                        <div class="flex flex-col gap-4">
                                            <x-form.textarea
                                                name="draft"
                                                :label="__('What this should say')"
                                                wire:model="draft"
                                                rows="3"
                                                :helper="$row->has_placeholders
                                                    ? __('Keep every :word exactly as it is — those are filled in when the screen is drawn.')
                                                    : __('It will read this way everywhere the application says it.')"
                                            />

                                            <div class="flex flex-wrap items-center justify-end gap-3">
                                                <x-button wire:click="cancel" variant="ghost" size="sm">{{ __('Never mind') }}</x-button>
                                                <x-button wire:click="save" size="sm">{{ __('Save') }}</x-button>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- onEachSide(0) and a scroller: the default paginator lays every
                 page link out in a row, and three thousand strings is a lot of
                 pages (ADR-018). --}}
            <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">
                {{ $rows->onEachSide(0)->links() }}
            </div>
        @endif
    </x-card>
</div>
