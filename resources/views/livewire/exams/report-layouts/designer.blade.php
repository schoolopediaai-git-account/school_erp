@php
    $palette = \App\Livewire\Exams\ReportLayouts::palette();
    $words = [
        'exam' => __('Exam :n'),
        'leave' => __('Leave this layout without saving your changes? The boxes you moved go back to where they were.'),
        'saveFailed' => __('It could not be saved just now. Check the connection and press Save again.'),
        'labelDefault' => __('Your text'),
        'remove' => __('Remove'),
        'removePage' => __('Remove page :n?'),
        'removePageWith' => __('Remove page :n and the :count values placed on it?'),
        'working' => __('Working…'),
        'readingPdf' => __('Opening the PDF…'),
        'pdfPage' => __('Turning PDF page :n of :count into a picture…'),
        'pdfFailed' => __('That PDF could not be read. Save it again from the program that made it, or upload a picture of each page.'),
        'pdfTooLong' => __('A layout has at most :n pages — only the first pages of the PDF were added.'),
        'badFile' => __('A page must be a picture (PNG or JPG) or a PDF.'),
        'uploading' => __('Uploading :count page(s)…'),
        'uploadingPct' => __('Uploading… :pct%'),
        'uploadFailed' => __('The upload did not finish. Try again — a page can be up to 10 MB.'),
    ];
@endphp

{{-- The designer is Alpine's (resources/js/layout-designer.js): Livewire
     does not redraw it, and tells it what changed with `layout-reloaded`. --}}
<div wire:ignore wire:key="designer-{{ $designer['id'] }}"
    x-data="layoutDesigner(@js(['state' => $designer, 'palette' => $palette, 'text' => $words, 'maxPages' => \App\Services\ReportLayoutService::MAX_PAGES]))"
    x-on:layout-reloaded.window="reloaded($event.detail.state)"
    x-on:designer-leave.window="leave()"
    class="hidden items-start gap-5 lg:grid lg:grid-cols-[17rem_minmax(0,1fr)]"
    data-designer>

    {{-- ================================================ side: box and palette --}}
    <aside class="sticky top-[calc(var(--navbar-height)+1rem)] flex max-h-[calc(100vh-var(--navbar-height)-2rem)] flex-col overflow-y-auto border border-line-soft bg-surface-raised"
        aria-label="{{ __('Values and the selected box') }}">

        {{-- The box picked on the page. --}}
        <template x-for="f in (sel ? [sel] : [])" :key="f.id">
            <section class="flex flex-col gap-4 border-b border-line bg-surface-tint p-4" data-properties>
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="t-overline text-ink-muted">{{ __('Selected') }}</p>
                        <p class="pt-1 font-medium text-ink" x-text="meta(f.key).label"></p>
                    </div>
                    <button type="button" x-on:click="select(null)" class="t-label shrink-0 text-sm text-copper-text hover:text-copper">{{ __('Done') }}</button>
                </div>

                {{-- Which exam's figures: the Nth exam picked when printing. --}}
                <template x-if="meta(f.key).exam">
                    <fieldset class="flex flex-col gap-2">
                        <legend class="t-overline text-ink-muted">{{ __('Shows the figures of') }}</legend>
                        <div class="grid grid-cols-3 border border-line" role="group">
                            <template x-for="n in [1, 2, 3]" :key="n">
                                <button type="button" x-on:click="f.exam = n; touch()" :aria-pressed="f.exam === n"
                                    class="t-label h-9 text-sm transition-colors"
                                    :class="f.exam === n ? 'bg-copper text-ink-invert' : 'bg-surface-raised text-ink-soft hover:text-ink'"
                                    x-text="text.exam.replace(':n', n)"></button>
                            </template>
                        </div>
                        <p class="text-sm text-ink-muted">{{ __('Exam 1 is the first exam picked when printing, Exam 2 the second.') }}</p>
                    </fieldset>
                </template>

                <template x-if="meta(f.key).type === 'label'">
                    <div class="flex flex-col gap-2">
                        <label for="lay-text" class="t-overline text-ink-muted">{{ __('Text') }}</label>
                        <textarea id="lay-text" rows="2" maxlength="200" x-model="f.options.text" x-on:input="touch()" class="u-input resize-y"></textarea>
                    </div>
                </template>

                <template x-if="meta(f.key).category">
                    <fieldset class="flex flex-col gap-2">
                        <legend class="t-overline text-ink-muted">{{ __('Subject category') }}</legend>
                        @forelse ($palette['categories'] as $code => $name)
                            <label class="flex items-center gap-2 text-body text-ink">
                                <input type="radio" name="lay-kind" value="{{ $code }}" x-model="f.options.kind" x-on:change="touch()" class="h-4 w-4 accent-copper" />
                                <span>{{ $name }}</span>
                            </label>
                        @empty
                            <p class="text-sm text-ink-muted">{{ __('The school has no subject categories. Add them on Settings → Lists.') }}</p>
                        @endforelse
                    </fieldset>
                </template>

                <template x-if="meta(f.key).date">
                    <fieldset class="flex flex-col gap-2">
                        <legend class="t-overline text-ink-muted">{{ __('Date written as') }}</legend>
                        @foreach ($palette['formats'] as $format => $example)
                            <label class="flex items-center gap-2 text-body text-ink">
                                <input type="radio" name="lay-format" value="{{ $format }}" x-model="f.options.format" x-on:change="touch()" class="h-4 w-4 accent-copper" />
                                <span class="t-num">{{ $example }}</span>
                            </label>
                        @endforeach
                    </fieldset>
                </template>

                {{-- A number: to how many places; a percentage, with or without "%". --}}
                <template x-if="meta(f.key).number">
                    <div class="flex flex-col gap-3">
                        <div class="flex flex-col gap-2">
                            <label for="lay-decimals" class="t-overline text-ink-muted">{{ __('Decimals') }}</label>
                            <select id="lay-decimals" x-model="f.options.decimals" x-on:change="touch()" class="u-input" data-decimals>
                                @foreach ($palette['decimals'] as $value => $decimalsLabel)
                                    <option value="{{ $value }}">{{ $decimalsLabel }}</option>
                                @endforeach
                            </select>
                        </div>
                        <template x-if="meta(f.key).percent">
                            <label class="flex items-center gap-2 text-body text-ink">
                                <input type="checkbox" x-model="f.options.percent_sign" x-on:change="touch()" class="h-4 w-4 accent-copper" data-percent-sign />
                                <span>{{ __('Print a % sign after it') }}</span>
                            </label>
                        </template>
                    </div>
                </template>

                {{-- "Your own table": its columns are built in the drawer. --}}
                <template x-if="meta(f.key).custom">
                    <div class="flex flex-col gap-2" data-custom-columns>
                        <p class="t-overline text-ink-muted">{{ __('Columns, left to right') }}</p>
                        <ol class="flex flex-col gap-1 text-sm text-ink">
                            <template x-for="(c, i) in f.options.columns" :key="i">
                                <li class="flex gap-2 border-b border-line-soft pb-1">
                                    <span class="t-num w-5 shrink-0 text-ink-muted" x-text="i + 1"></span>
                                    <span class="min-w-0 flex-1 truncate" x-text="customLabel(c)"></span>
                                </li>
                            </template>
                        </ol>
                        <x-button size="sm" variant="ghost" x-on:click="openColumns(f)" data-edit-columns>{{ __('Edit columns') }}</x-button>
                    </div>
                </template>

                {{-- A table's columns: ticked ones print, in this order. --}}
                <template x-if="meta(f.key).type === 'table'">
                    <div class="flex flex-col gap-3">
                        <template x-if="!meta(f.key).custom">
                        <fieldset class="flex flex-col gap-1">
                            <legend class="t-overline mb-1 text-ink-muted">{{ __('Columns, left to right') }}</legend>
                            <p class="pb-1 text-sm text-ink-muted">{{ __('The number is the column’s share of the width: 2 is twice as wide as 1.') }}</p>
                            <template x-for="(c, i) in f.options.columns" :key="'on-' + c">
                                <div class="flex items-center gap-1.5">
                                    <label class="flex min-w-0 flex-1 items-center gap-2 text-body text-ink">
                                        <input type="checkbox" checked x-on:change="toggleColumn(f, c)" class="h-4 w-4 accent-copper" />
                                        <span class="truncate" x-text="palette.columns[c] || c"></span>
                                    </label>
                                    <input type="number" min="0.1" max="100" step="0.5" :value="width(f, i)" x-on:change="setWidth(f, i, $event.target.value)"
                                        class="u-input t-num w-12 px-0 text-right text-sm" data-width
                                        :aria-label="'{{ __('Width share') }}: ' + (palette.columns[c] || c)" />
                                    <button type="button" x-on:click="moveColumn(f, i, -1)" :disabled="i === 0" class="h-7 w-7 text-ink-muted hover:text-copper disabled:opacity-30"
                                        :aria-label="'{{ __('Move left') }}: ' + (palette.columns[c] || c)">↑</button>
                                    <button type="button" x-on:click="moveColumn(f, i, 1)" :disabled="i === f.options.columns.length - 1" class="h-7 w-7 text-ink-muted hover:text-copper disabled:opacity-30"
                                        :aria-label="'{{ __('Move right') }}: ' + (palette.columns[c] || c)">↓</button>
                                </div>
                            </template>
                            <template x-for="c in allowedColumns(f).filter((c) => !f.options.columns.includes(c))" :key="'off-' + c">
                                <label class="flex items-center gap-2 text-body text-ink-muted">
                                    <input type="checkbox" x-on:change="toggleColumn(f, c)" class="h-4 w-4 accent-copper" />
                                    <span x-text="palette.columns[c] || c"></span>
                                </label>
                            </template>
                        </fieldset>
                        </template>
                        {{-- A subject's parts on rows of their own (Written, Oral under English). --}}
                        <template x-if="meta(f.key).partRows">
                            <div class="flex flex-col gap-3">
                                <label class="flex items-start gap-2 text-body text-ink">
                                    <input type="checkbox" x-model="f.options.parts_as_rows" x-on:change="touch()" class="mt-1 h-4 w-4 accent-copper" data-parts-as-rows />
                                    <span>{{ __('Parts as rows') }}<span class="block text-sm text-ink-muted">{{ __('Each part on its own row under the subject: its marks under Total, its maximum under Max.') }}</span></span>
                                </label>
                                <div class="flex flex-col gap-2">
                                    <label for="lay-empty" class="t-overline text-ink-muted">{{ __('Empty cell shows') }}</label>
                                    <select id="lay-empty" x-model="f.options.empty" x-on:change="touch()" class="u-input" data-empty>
                                        @foreach ($palette['empties'] as $value => $emptyLabel)
                                            <option value="{{ $value }}">{{ $emptyLabel }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                        </template>
                        <div class="grid grid-cols-[6rem_minmax(0,1fr)] items-end gap-3">
                            <div class="flex flex-col gap-2">
                                <label for="lay-row" class="t-overline text-ink-muted">{{ __('Row mm') }}</label>
                                <input id="lay-row" type="number" min="4" max="20" step="0.5" x-model.number="f.options.row_height" x-on:input="touch()" class="u-input t-num" />
                            </div>
                            <label class="flex h-10 items-center gap-2 text-body text-ink">
                                <input type="checkbox" x-model="f.options.header" x-on:change="touch()" class="h-4 w-4 accent-copper" />
                                <span>{{ __('Heading row') }}</span>
                            </label>
                        </div>
                    </div>
                </template>

                <template x-if="meta(f.key).type !== 'image'">
                    <div class="grid grid-cols-[5rem_minmax(0,1fr)] items-end gap-3">
                        <div class="flex flex-col gap-2">
                            <label for="lay-size" class="t-overline text-ink-muted">{{ __('Size pt') }}</label>
                            <input id="lay-size" type="number" min="6" max="36" step="0.5" x-model.number="f.size" x-on:change="typed(f)" class="u-input t-num" />
                        </div>
                        <div class="flex items-center gap-2">
                            <div class="grid flex-1 grid-cols-3 border border-line" role="group" aria-label="{{ __('Align') }}">
                                @foreach (['left' => __('Left'), 'center' => __('Centre'), 'right' => __('Right')] as $align => $alignLabel)
                                    <button type="button" x-on:click="f.align = '{{ $align }}'; touch()" :aria-pressed="f.align === '{{ $align }}'" title="{{ $alignLabel }}"
                                        class="t-label h-9 text-xs transition-colors"
                                        :class="f.align === '{{ $align }}' ? 'bg-copper text-ink-invert' : 'bg-surface-raised text-ink-soft hover:text-ink'">{{ $alignLabel }}</button>
                                @endforeach
                            </div>
                            <button type="button" x-on:click="f.bold = !f.bold; touch()" :aria-pressed="f.bold" title="{{ __('Bold') }}"
                                class="h-9 w-9 border border-line font-bold transition-colors"
                                :class="f.bold ? 'bg-copper text-ink-invert' : 'bg-surface-raised text-ink-soft hover:text-ink'">B</button>
                        </div>
                    </div>
                </template>

                {{-- Where it is, to the millimetre: typed here, or dragged on the page. --}}
                <fieldset class="grid grid-cols-4 gap-2">
                    <legend class="t-overline mb-2 text-ink-muted">{{ __('Place in mm, from the top left') }}</legend>
                    @foreach (['x' => __('Left'), 'y' => __('Top'), 'w' => __('Width'), 'h' => __('Height')] as $axis => $axisLabel)
                        <div class="flex flex-col gap-1">
                            <label for="lay-{{ $axis }}" class="font-mono text-xs tracking-[0.06em] text-ink-muted capitalize">{{ $axisLabel }}</label>
                            <input id="lay-{{ $axis }}" type="number" step="0.5" min="0" x-model.number="f.{{ $axis }}" x-on:change="typed(f)" class="u-input t-num px-0 text-sm" data-axis="{{ $axis }}" />
                        </div>
                    @endforeach
                </fieldset>

                <div class="flex gap-2">
                    <x-button size="sm" variant="ghost" x-on:click="duplicate(f)" title="{{ __('A copy just below — for the next exam’s table, say') }}">{{ __('Duplicate') }}</x-button>
                    <x-button size="sm" variant="ghost-danger" x-on:click="remove(f)">{{ __('Remove') }}</x-button>
                </div>
            </section>
        </template>

        {{-- The values: drag one onto the page. --}}
        <section class="flex flex-col" aria-labelledby="palette-heading" data-palette>
            <div class="px-4 pt-4 pb-2">
                <h2 id="palette-heading" class="t-overline text-ink-muted">{{ __('Values') }}</h2>
                <p class="pt-1 text-sm text-ink-muted">{{ __('Drag one onto the page. Or press it to drop it at the top left of what you see.') }}</p>
            </div>
            @foreach ($palette['groups'] as $group => $groupLabel)
                <div class="border-t border-line-soft" wire:key="group-{{ $group }}">
                    <button type="button" x-on:click="openGroups['{{ $group }}'] = !openGroups['{{ $group }}']" :aria-expanded="!!openGroups['{{ $group }}']"
                        class="flex w-full items-center justify-between px-4 py-2.5 text-left">
                        <span class="t-label text-sm text-ink">{{ $groupLabel }}</span>
                        <span class="text-xs text-ink-muted" x-text="openGroups['{{ $group }}'] ? '▴' : '▾'" aria-hidden="true"></span>
                    </button>
                    <ul x-show="openGroups['{{ $group }}']" class="flex flex-col gap-1 px-3 pb-3">
                        @foreach ($palette['fields'] as $key => $field)
                            @continue($field['group'] !== $group)
                            <li>
                                <button type="button" draggable="true" data-field="{{ $key }}"
                                    x-on:dragstart="paletteDrag($event, '{{ $key }}')"
                                    x-on:click="add('{{ $key }}')" :disabled="!current"
                                    class="flex w-full cursor-grab items-center gap-2 border border-line bg-surface-raised px-2.5 py-1.5 text-left text-sm text-ink transition-colors hover:border-copper hover:bg-surface-tint active:cursor-grabbing disabled:cursor-not-allowed disabled:opacity-50">
                                    <span class="text-ink-muted select-none" aria-hidden="true">⋮⋮</span>
                                    <span class="min-w-0 flex-1 truncate">{{ $field['label'] }}</span>
                                    @if ($field['type'] === 'table')
                                        <span class="font-mono text-xs text-ink-muted capitalize">{{ __('table') }}</span>
                                    @endif
                                </button>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
        </section>
    </aside>

    {{-- ============================== "Your own table": the column builder --}}
    <template x-if="columnsFor && drawerField">
        <x-drawer on-close="closeColumns()" label="{{ __('Columns of your own table') }}" data-columns-drawer>
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Your own table') }}</p>
                <h2 class="pt-1 text-xl font-medium text-ink">{{ __('Columns, left to right') }}</h2>
                <p class="pt-1 text-sm text-ink-muted">{{ __('Each column shows one value: of Exam 1, 2 or 3 (the exams picked when printing, in that order), or of all the exams on the card added up. Leave the heading empty on a card that has its headings printed.') }}</p>
            </x-slot:header>

            <div class="overflow-x-auto border border-line">
                <table class="w-full min-w-[46rem] text-left text-sm">
                    <thead class="bg-surface-sunk">
                        <tr class="font-mono text-xs tracking-[0.06em] text-ink-muted capitalize">
                            <th scope="col" class="w-10 px-3 py-2">#</th>
                            <th scope="col" class="px-3 py-2">{{ __('Shows') }}</th>
                            <th scope="col" class="px-3 py-2">{{ __('Value') }}</th>
                            <th scope="col" class="px-3 py-2">{{ __('Heading (optional)') }}</th>
                            <th scope="col" class="w-20 px-3 py-2">{{ __('Width share') }}</th>
                            <th scope="col" class="w-36 px-3 py-2">{{ __('Decimals') }}</th>
                            <th scope="col" class="w-36 px-3 py-2"><span class="sr-only">{{ __('Order and remove') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="(c, i) in draft" :key="i">
                            <tr class="border-t border-line-soft" data-draft-column>
                                <td class="t-num px-3 py-2 text-ink-muted" x-text="i + 1"></td>
                                <td class="px-3 py-2">
                                    <select x-model="c.source" x-on:change="draftSource(c)" class="u-input w-full" :aria-label="'{{ __('Shows') }} ' + (i + 1)" data-source>
                                        @foreach ($palette['sources'] as $value => $sourceLabel)
                                            <option value="{{ $value }}">{{ $sourceLabel }}</option>
                                        @endforeach
                                    </select>
                                </td>
                                <td class="px-3 py-2">
                                    <template x-if="c.source !== 'subject'">
                                        <select x-model="c.value" class="u-input w-full" :aria-label="'{{ __('Value') }} ' + (i + 1)" data-value>
                                            <template x-for="v in valuesFor(c.source)" :key="v">
                                                <option :value="v" :selected="v === c.value" x-text="palette.values[v] || v"></option>
                                            </template>
                                        </select>
                                    </template>
                                    <span x-show="c.source === 'subject'" class="text-ink-muted">{{ __('The subject’s name, and a part’s on a part row') }}</span>
                                </td>
                                <td class="px-3 py-2">
                                    <input type="text" maxlength="60" x-model="c.header" class="u-input w-full" :placeholder="customLabel(Object.assign({}, c, { header: '' }))" :aria-label="'{{ __('Heading') }} ' + (i + 1)" data-header />
                                </td>
                                <td class="px-3 py-2">
                                    <input type="number" min="0.1" max="100" step="0.5" x-model.number="c.width" class="u-input t-num w-full text-right" :aria-label="'{{ __('Width share') }} ' + (i + 1)" />
                                </td>
                                <td class="px-3 py-2">
                                    <template x-if="c.source !== 'subject'">
                                        <select x-model="c.decimals" class="u-input w-full" :aria-label="'{{ __('Decimals') }} ' + (i + 1)">
                                            @foreach ($palette['decimals'] as $value => $decimalsLabel)
                                                <option value="{{ $value }}">{{ $decimalsLabel }}</option>
                                            @endforeach
                                        </select>
                                    </template>
                                </td>
                                <td class="px-3 py-2">
                                    <div class="flex items-center justify-end gap-1">
                                        <button type="button" x-on:click="moveDraftColumn(i, -1)" :disabled="i === 0" class="h-8 w-8 text-ink-muted hover:text-copper disabled:opacity-30" :aria-label="'{{ __('Move left') }}: ' + (i + 1)">↑</button>
                                        <button type="button" x-on:click="moveDraftColumn(i, 1)" :disabled="i === draft.length - 1" class="h-8 w-8 text-ink-muted hover:text-copper disabled:opacity-30" :aria-label="'{{ __('Move right') }}: ' + (i + 1)">↓</button>
                                        <button type="button" x-on:click="removeDraftColumn(i)" class="t-label h-8 px-2 text-sm text-error hover:underline" data-remove-column>{{ __('Remove') }}</button>
                                    </div>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <x-button size="sm" variant="ghost" x-on:click="addDraftColumn()" x-bind:disabled="draft.length >= palette.maxColumns" data-add-column>+ {{ __('Add column') }}</x-button>
                <p x-show="!draft.length" class="text-sm text-warning">{{ __('Add at least one column.') }}</p>
            </div>

            <x-slot:footer>
                <x-button x-on:click="applyColumns(); shut()" x-bind:disabled="!draft.length" data-apply-columns>{{ __('Use these columns') }}</x-button>
                <x-button variant="ghost" x-on:click="shut()">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    </template>

    {{-- ======================================================== the page --}}
    <section class="flex min-w-0 flex-col gap-3" aria-label="{{ __('The card') }}">
        {{-- Pages --}}
        <div class="flex flex-wrap items-center gap-2">
            <div class="flex flex-wrap border border-line" role="tablist" aria-label="{{ __('Pages') }}">
                <template x-for="(p, i) in pages" :key="p.url">
                    <button type="button" role="tab" x-on:click="page = i; selectedId = null" :aria-selected="page === i"
                        class="t-label h-10 px-4 text-sm transition-colors"
                        :class="page === i ? 'bg-copper text-ink-invert' : 'bg-surface-raised text-ink-soft hover:text-ink'"
                        x-text="'{{ __('Page') }} ' + (i + 1)"></button>
                </template>
            </div>
            <x-button size="sm" variant="ghost" x-on:click="choose()" x-bind:disabled="!!busy || pages.length >= {{ \App\Services\ReportLayoutService::MAX_PAGES }}" data-add-page>+ {{ __('Add page') }}</x-button>
            <template x-if="current">
                <div class="flex flex-wrap items-center" role="group" :aria-label="'{{ __('Page') }} ' + (page + 1)">
                    <button type="button" x-on:click="choose(page)" :disabled="!!busy" class="t-label h-10 px-2.5 text-sm text-copper-text hover:text-copper disabled:opacity-40" title="{{ __('Upload a new picture for this page; the values stay where they are') }}">{{ __('Replace') }}</button>
                    <button type="button" x-on:click="movePage(-1)" :disabled="!!busy || page === 0" class="t-label h-10 px-2.5 text-sm text-ink-soft hover:text-ink disabled:opacity-30" title="{{ __('Move this page earlier') }}">‹ {{ __('Earlier') }}</button>
                    <button type="button" x-on:click="movePage(1)" :disabled="!!busy || page === pages.length - 1" class="t-label h-10 px-2.5 text-sm text-ink-soft hover:text-ink disabled:opacity-30" title="{{ __('Move this page later') }}">{{ __('Later') }} ›</button>
                    <button type="button" x-on:click="removePage()" :disabled="!!busy" class="t-label h-10 px-2.5 text-sm text-error hover:underline disabled:opacity-40">{{ __('Remove') }}</button>
                </div>
            </template>
            <input type="file" x-ref="file" class="sr-only" tabindex="-1" aria-hidden="true" accept="image/png,image/jpeg,application/pdf,.pdf" x-on:change="picked($event)" />
        </div>

        {{-- View, and Save - in sight whatever the page is scrolled to. --}}
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
            <div class="flex border border-line" role="group" aria-label="{{ __('Zoom') }}">
                @foreach (['fit' => __('Fit'), '0.75' => '75%', '1' => '100%', '1.5' => '150%'] as $z => $zLabel)
                    <button type="button" x-on:click="setZoom('{{ $z }}')" :aria-pressed="zoom === '{{ $z }}'"
                        class="t-label h-9 px-2.5 text-sm transition-colors"
                        :class="zoom === '{{ $z }}' ? 'bg-copper text-ink-invert' : 'bg-surface-raised text-ink-soft hover:text-ink'">{{ $zLabel }}</button>
                @endforeach
            </div>
            <label class="flex items-center gap-2 text-sm text-ink-soft">
                <input type="checkbox" x-model="snap" class="h-4 w-4 accent-copper" />
                {{ __('Snap to 1 mm') }}
            </label>
            <label class="flex items-center gap-2 text-sm text-ink-soft">
                <input type="checkbox" x-model="grid" class="h-4 w-4 accent-copper" />
                {{ __('5 mm grid') }}
            </label>
            <div class="ml-auto flex items-center gap-3">
                <p class="text-sm" :class="dirty ? 'text-warning' : 'text-ink-muted'" role="status" data-save-state>
                    <span x-show="dirty">{{ __('Not saved yet') }}</span>
                    <span x-show="!dirty">{{ __('Saved') }}</span>
                </p>
                <x-button size="sm" x-on:click="save()" x-bind:disabled="!dirty || saving" data-save>
                    <span x-show="!saving">{{ __('Save layout') }}</span>
                    <span x-show="saving" x-cloak>{{ __('Saving…') }}</span>
                </x-button>
            </div>
        </div>

        <p x-show="busy" x-cloak class="border-l-[3px] border-l-copper bg-surface-sunk px-4 py-2.5 text-sm text-ink" role="status" x-text="busy"></p>
        <p x-show="stretched" x-cloak class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-2.5 text-sm text-ink" data-stretched>
            {{ __('This page’s picture is not the shape of the paper, so it is stretched to fit. Check the paper and which way up under Details and classes, or upload the page again.') }}
        </p>
        <p x-show="error" x-cloak class="border-l-[3px] border-l-error bg-error-fill px-4 py-2.5 text-body text-ink" role="alert" x-text="error" data-designer-error></p>

        <div x-ref="viewport" class="relative h-[calc(100vh-var(--navbar-height)-10rem)] min-h-[28rem] overflow-auto border border-line bg-surface-sunk p-4">
            <template x-if="!current">
                <div class="flex h-full flex-col items-center justify-center gap-4 px-6 text-center">
                    <p class="text-body text-ink lg:max-w-md">{{ __('No pages yet. Upload the card as it is printed — a scan or photo of a blank card (PNG or JPG), or the PDF the press made. Each page of a PDF becomes a page here.') }}</p>
                    <x-button x-on:click="choose()" x-bind:disabled="!!busy">{{ __('Upload the card') }}</x-button>
                </div>
            </template>

            <div x-show="current" x-ref="page" tabindex="0" data-page
                class="relative mx-auto bg-surface-raised outline-none focus-visible:ring-2 focus-visible:ring-copper"
                :class="dropping ? 'ring-2 ring-copper' : ''"
                :style="{ width: pageW + 'px', height: pageH + 'px' }"
                x-on:pointerdown.self="select(null)"
                x-on:dragover.prevent="dropping = true"
                x-on:dragleave.self="dropping = false"
                x-on:drop.prevent="drop($event)"
                aria-label="{{ __('The page. Drop values here; select a box and use the arrow keys to move it.') }}">
                <img x-show="current" :src="current ? current.url : ''" alt="" draggable="false" class="pointer-events-none absolute inset-0 h-full w-full select-none" />
                <div x-show="grid" class="pointer-events-none absolute inset-0" :style="gridStyle()"></div>
                {{-- The space the school letterhead prints in (set on the layout's Details). --}}
                <div x-show="page === 0 && letterheadMm > 0" x-cloak data-letterhead-band
                    class="pointer-events-none absolute inset-x-0 top-0 flex items-end justify-center border-b border-dashed border-copper bg-copper/10 pb-1"
                    :style="{ height: (letterheadMm * scale) + 'px' }">
                    <span class="font-mono text-xs tracking-[0.06em] text-copper-text capitalize">{{ __('Space for the school letterhead') }}</span>
                </div>

                <template x-for="f in pageFields" :key="f.id">
                    <div class="absolute flex cursor-move touch-none flex-col overflow-hidden leading-tight select-none"
                        :class="f.id === selectedId ? 'z-10 border-2 border-copper bg-copper/15' : 'border border-dashed border-copper bg-amber/15 hover:bg-amber/25'"
                        :style="boxStyle(f)"
                        :data-box="f.key"
                        :title="title(f)"
                        x-on:pointerdown="startMove($event, f)">
                        <template x-if="meta(f.key).type === 'table'">
                            <div class="flex h-full flex-col">
                                <span class="truncate px-1 font-mono text-xs tracking-[0.06em] text-copper-text capitalize" x-text="title(f)"></span>
                                <div x-show="f.options.header" class="flex border-y border-copper/60 bg-surface-raised/70" :style="{ height: (f.options.row_height * scale) + 'px' }">
                                    <template x-for="(c, i) in columnsOf(f)" :key="i">
                                        <span class="flex min-w-0 flex-1 items-center border-r border-copper/40 px-1 last:border-r-0" :style="{ flexGrow: width(f, i) }">
                                            <span class="truncate" x-text="c"></span>
                                        </span>
                                    </template>
                                </div>
                                <div class="flex-1" :style="`background-image: repeating-linear-gradient(to bottom, transparent 0 ${f.options.row_height * scale - 1}px, rgba(var(--rgb-copper), 0.3) ${f.options.row_height * scale - 1}px ${f.options.row_height * scale}px)`"></div>
                            </div>
                        </template>
                        <template x-if="meta(f.key).type === 'image'">
                            <span class="flex h-full items-center justify-center px-1 text-center font-mono text-xs tracking-[0.06em] text-copper-text capitalize" x-text="title(f)"></span>
                        </template>
                        <template x-if="meta(f.key).type === 'text' || meta(f.key).type === 'label'">
                            <span class="block truncate px-0.5 text-ink" x-text="title(f)"></span>
                        </template>
                        {{-- Drag this corner to resize. --}}
                        <span x-show="f.id === selectedId" class="absolute right-0 bottom-0 h-3 w-3 cursor-nwse-resize bg-copper" data-resize
                            x-on:pointerdown.stop="startMove($event, f, 'resize')" aria-hidden="true"></span>
                    </div>
                </template>
            </div>
        </div>

        <p class="flex flex-wrap justify-between gap-x-6 gap-y-1 text-sm text-ink-muted">
            <span>{{ __('Drag to move, the corner to resize · arrows nudge ½ mm, Shift 5 mm · Delete removes · Ctrl+S saves') }}</span>
            <span class="t-num" x-text="sel ? meta(sel.key).label + ' — ' + sel.x + ', ' + sel.y + ' mm · ' + sel.w + ' × ' + sel.h + ' mm' : ''"></span>
        </p>
    </section>
</div>
