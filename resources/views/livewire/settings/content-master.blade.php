{{--
 | Settings → Content (M22-08): the words the application says.
 |
 | Every text is one key in storage/app/content/en.json (key = the code's
 | words, value = what the screen shows). Export / Import move that file.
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
            {{-- To take this school's wording to the same ERP on another server:
                 only what was changed, whatever the filters say. --}}
            @if ($changedCount > 0)
                <x-button variant="ghost" size="sm" :href="route('settings.content.export', ['changed' => 1])" dusk="content-export-changes" title="{{ __('Download only the texts you changed, to import on the ERP on another server.') }}">{{ __('Export my changes') }}</x-button>
            @endif
            <x-button variant="ghost" size="sm" :href="route('settings.content.export', array_filter(['page' => $screen, 'changed' => $changed ? 1 : null]))" dusk="content-export">{{ __('Export JSON') }}</x-button>
            <x-button variant="secondary" size="sm" wire:click="openImport" dusk="content-import">{{ __('Import JSON') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- Strings opens the whole list with every filter cleared, In your words
         the school's own rewordings. Showing counts the list right below it,
         so it stays a plain figure - a link would only reload this view. --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-stat :label="__('Strings')" :value="number_format($total)" :href="route('settings.content')" :note="__('Every piece of screen text you can reword. Each one is a key in one JSON file.')" />
        <x-stat :label="__('Pages')" :value="number_format($pageCount)" :note="__('Screens the texts are used on. Pick one in Screen below to see its texts.')" />
        <x-stat
            :label="__('In your words')"
            :value="number_format($changedCount)"
            :accent="$changedCount > 0 ? 'copper' : 'stone'"
            :href="route('settings.content', ['changed' => 1])"
            :click="'$toggle(\'changed\')'" :picked="$changed"
            :note="__('Texts the school has reworded. Press to list only these.')"
        />
        <x-stat :label="__('Showing')" :value="number_format($rows->total())" :note="__('Texts in the list below, after search and filters.')" />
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
                            <th class="px-6 py-3 t-overline text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr class="border-b border-line-soft" wire:key="text-{{ $row['id'] }}">
                                <td data-cell="identity" class="px-6 py-3">
                                    <span class="block text-ink">{{ $row['text'] }}</span>
                                    @if ($row['changed'])
                                        <span class="mt-1 block text-sm text-ink-muted">
                                            {{ __('Originally: :words', ['words' => $row['source']]) }}
                                        </span>
                                    @endif
                                </td>
                                <td data-label="{{ __('Where') }}" class="px-4 py-3 text-ink-soft">
                                    {{ collect($row['pages'])->take(2)->implode(', ') ?: '—' }}
                                    @if (count($row['pages']) > 2)
                                        <span class="block text-sm text-ink-muted" title="{{ collect($row['pages'])->slice(2)->implode(', ') }}">
                                            {{ trans_choice('{1}and 1 more screen|[2,*]and :count more screens', count($row['pages']) - 2, ['count' => count($row['pages']) - 2]) }}
                                        </span>
                                    @endif
                                </td>
                                <td data-cell="actions" class="px-6 py-3 text-right whitespace-nowrap">
                                    <x-button wire:click="edit('{{ $row['id'] }}')" variant="ghost" size="sm">{{ __('Reword') }}</x-button>
                                    @if ($row['changed'])
                                        <x-button wire:click="useOriginal('{{ $row['id'] }}')" variant="ghost" size="sm">{{ __('Undo') }}</x-button>
                                    @endif
                                </td>
                            </tr>

                            @if ($editingKey === $row['id'])
                                <tr class="border-b border-line-soft bg-surface-alt" wire:key="edit-{{ $row['id'] }}">
                                    <td colspan="3" class="px-6 py-5">
                                        <div class="flex flex-col gap-4">
                                            <x-form.textarea
                                                name="draft"
                                                :label="__('What this should say')"
                                                wire:model="draft"
                                                rows="3"
                                                :helper="__('It will read this way everywhere the application says it.')"
                                            />

                                            <div class="flex flex-wrap items-center justify-end gap-3">
                                                <x-button wire:click="cancel" variant="ghost" size="sm">{{ __('Cancel') }}</x-button>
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

    @if ($importOpen)
        <x-drawer wire:key="content-import-drawer" close="closeImport" :label="__('Import screen text from JSON')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Content') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Import JSON') }}</h2>
                <p class="pt-1 text-sm text-ink-muted">{{ __('Upload a file made by Export JSON or Export my changes (also from the ERP on another server), check what changes, then import.') }}</p>
            </x-slot:header>

            <section class="flex flex-col gap-3">
                <h3 class="t-title text-lg">{{ __('1. The file') }}</h3>
                <ul class="max-w-3xl list-disc pl-5 text-sm leading-6 text-ink-soft">
                    <li>{{ __('Each line is "text in the code": "what the screen shows". Change only the right side.') }}</li>
                    <li>{{ __('A text used on many screens is in the file once. Changing it changes every screen.') }}</li>
                    <li>{{ __('Texts not in the file stay as they are. Right side same as left side puts back the original.') }}</li>
                    <li>{{ __('Texts with a date, number or name the ERP fills in, and data from your records, cannot be changed. Those lines are left out.') }}</li>
                </ul>
            </section>

            <section class="flex flex-col gap-3">
                <h3 class="t-title text-lg">{{ __('2. Upload your file') }}</h3>
                <div class="flex max-w-3xl flex-col gap-3 border border-dashed border-line-strong bg-surface-sunk p-5">
                    <label for="content-import-file" class="t-label text-ink-muted">{{ __('JSON file (.json)') }}</label>

                    @if ($file && ! $errors->has('file'))
                        <p class="flex min-w-0 items-center gap-3">
                            <span class="truncate font-mono text-sm tracking-[0.06em] text-ink">{{ $file->getClientOriginalName() }}</span>
                            <button type="button" wire:click="clearFile" class="t-label shrink-0 text-sm text-ink-muted hover:text-error">{{ __('Remove') }}</button>
                        </p>
                    @else
                        <input id="content-import-file" type="file" dusk="content-import-file"
                            accept=".json,application/json"
                            wire:model="file"
                            class="block w-full min-w-0 text-sm text-ink-soft file:mr-4 file:cursor-pointer file:border file:border-line-strong file:bg-surface-raised file:px-3 file:py-2 file:font-mono file:text-xs file:capitalize file:tracking-[0.06em] file:text-ink hover:file:bg-surface-sunk" />
                    @endif

                    <p class="text-sm text-ink-muted" wire:loading wire:target="file">{{ __('Uploading and checking…') }}</p>
                    @error('file') <p class="text-sm text-error" role="alert">{{ $message }}</p> @enderror
                </div>
            </section>

            @if ($preview)
                <section class="flex flex-col gap-4" data-content-import-preview>
                    <h3 class="t-title text-lg">{{ __('3. Check what changes') }}</h3>

                    <div class="flex flex-wrap gap-x-6 gap-y-2 text-body">
                        <span class="text-copper-text">{{ trans_choice('{0}No text changes|{1}1 text changes|[2,*]:count texts change', $preview['change'], ['count' => $preview['change']]) }}</span>
                        <span class="text-ink-soft">{{ trans_choice('{0}None put back to the original|{1}1 put back to the original|[2,*]:count put back to the original', $preview['back'], ['count' => $preview['back']]) }}</span>
                        <span class="text-success">{{ trans_choice('{0}No new texts|{1}1 new text|[2,*]:count new texts', $preview['new'], ['count' => $preview['new']]) }}</span>
                        <span class="text-ink-muted">{{ trans_choice('{0}None the same|{1}1 the same as now|[2,*]:count the same as now', $preview['same'], ['count' => $preview['same']]) }}</span>
                        @if ($preview['skipped'] > 0)
                            <span class="text-error">{{ trans_choice('{1}1 line left out (cannot be changed)|[2,*]:count lines left out (cannot be changed)', $preview['skipped'], ['count' => $preview['skipped']]) }}</span>
                        @endif
                    </div>

                    @if ($preview['examples'] !== [])
                        <div class="overflow-x-auto">
                            <table class="w-full min-w-[32rem] border-collapse text-body" data-stack>
                                <thead>
                                    <tr class="border-b border-line">
                                        <th class="px-3 py-2 t-overline text-left text-ink-muted">{{ __('Now') }}</th>
                                        <th class="px-3 py-2 t-overline text-left text-ink-muted">{{ __('After import') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($preview['examples'] as $example)
                                        <tr class="border-b border-line-soft">
                                            <td data-label="{{ __('Now') }}" class="px-3 py-2 text-ink-soft">{{ $example['from'] }}</td>
                                            <td data-label="{{ __('After import') }}" class="px-3 py-2 text-ink">{{ $example['to'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @if ($preview['change'] + $preview['back'] + $preview['new'] > count($preview['examples']))
                            <p class="text-sm text-ink-muted">{{ __('Showing the first few. All of them change when you import.') }}</p>
                        @endif
                    @endif

                    <div class="flex flex-wrap justify-end gap-3">
                        <x-button variant="ghost" wire:click="closeImport">{{ __('Cancel') }}</x-button>
                        <x-button wire:click="askImport" :disabled="$preview['change'] + $preview['back'] + $preview['new'] === 0" dusk="content-import-apply">{{ __('Import') }}</x-button>
                    </div>
                </section>
            @endif
        </x-drawer>
    @endif

    @if ($confirmImport && $preview)
        <x-confirm
            :title="__('Change these texts?')"
            :body="__(':count texts will read the new way on every screen that says them. You can put any one back with Undo.', ['count' => $preview['change'] + $preview['back'] + $preview['new']])"
            :confirm="__('Import')"
            variant="primary"
            action="import"
            cancel="cancelImport"
            dusk="confirm-content-import"
        />
    @endif
</div>
