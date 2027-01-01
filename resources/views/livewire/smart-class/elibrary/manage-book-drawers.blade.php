{{--
 | Manage E-library: the book zip drawers (elibrary-flipbook-plan.md 5.2-5.4).
 |
 |  - book      Upload book zip (bookMode new), Continue upload (resume) and
 |              Add pages (part). The zip is opened and checked in the browser
 |              (resources/js/elibrary-book-upload.js); the pages go straight
 |              to the JSON routes, 10 at a time, with a progress bar.
 |  - contents  Check contents: the contents lines with their pages and
 |              chapter/topic links; Save makes the book ready.
 |
 | Why a zip or a save was refused shows in the app's own centred box
 | (<x-confirm center>, Cancel closes it), never a browser alert.
--}}
@use('App\Models\SmartClass\Document')

@if ($drawer === 'book')
    @php
        $mode = $bookMode ?? 'new';
        $sentinel = 999999999;
        $urlFor = fn (string $name) => str_replace((string) $sentinel, '__ID__', route($name, ['document' => $sentinel]));
        $bookConfig = [
            'mode' => $mode,
            'documentId' => $bookDrawerBook?->id,
            'target' => $bookTarget,
            'urls' => [
                'start' => route('smartclass.elibrary.manage.books.start'),
                'pages' => $urlFor('smartclass.elibrary.manage.books.pages'),
                'status' => $urlFor('smartclass.elibrary.manage.books.status'),
                'parts' => $urlFor('smartclass.elibrary.manage.books.parts'),
            ],
            'maxPages' => $maxBookPages,
            'maxPageBytes' => $maxBookPageBytes,
            // The most one request may carry (PHP's upload limits), with 10% headroom; null = no cap.
            'maxBatchBytes' => $maxBatchBytes,
            'readers' => array_intersect_key($uploadSettings, array_flip(['for_staff', 'for_parents', 'for_students'])),
            'words' => [
                'notZip' => __('“:name” is not a zip file. Pick the .zip file Claude made.'),
                'cannotOpen' => __('“:name” could not be opened as a zip. It may be broken or only half downloaded. Download it again and pick it again.'),
                'badPath' => __('This zip has a file with a path that is not allowed (:name). Only book.json, cover.webp and pages/0001.webp, pages/0002.webp … are allowed.'),
                'badFolder' => __('This zip has a folder that is not allowed (:name). Only the pages folder is allowed.'),
                'pdfInside' => __('This zip has a PDF inside (:name). Only WebP pages and book.json are allowed.'),
                'notAllowed' => __('This zip has a file that is not allowed (:name). Only book.json, cover.webp and pages/0001.webp, pages/0002.webp … are allowed.'),
                'twice' => __('This zip has :name twice.'),
                'badNumber' => __('The page :name has a number that is not allowed. Pages start at 0001.'),
                'pageOverServer' => __('The page :name is :size, but this website takes at most :max in one go. Ask Claude to make the pages smaller, or ask the person who looks after the website to raise the upload limit.'),
                'pageTooBig' => __('The page :name is :size. A page can be at most :max. Ask Claude to make the pages smaller.'),
                'noBookJson' => __('This zip has no book.json. Make the zip again with the prompt.'),
                'noPages' => __('This zip has no pages. The pages must be in the pages folder, named 0001.webp, 0002.webp and so on.'),
                'tooManyPages' => __('This zip has :count pages. A flip book can have at most :max pages. Make it in two parts and use Add pages for the second part.'),
                'gap' => __('The page :name is missing. Pages must be numbered 0001, 0002, 0003 … with no number left out.'),
                'notWebp' => __('The file :name is not a real WebP picture. Only WebP pages are allowed.'),
                'badJson' => __('book.json could not be read. It is not valid JSON. Make the zip again with the prompt.'),
                'badFormat' => __('book.json is not from a flip book zip. Its “format” must be “school-erp-book”. Make the zip again with the prompt.'),
                'badVersion' => __('book.json says version :version. Only version 1 can be uploaded. Make the zip again with the prompt.'),
                'badField' => __('In book.json, “:field” is not written the right way. Make the zip again with the prompt.'),
                'contentsPagePast' => __('book.json says page :page is a contents page, but the flip book has pages 1 to :last only.'),
                'lineNoTitle' => __('Contents line :line in book.json has no title.'),
                'linePagePast' => __('Contents line :line (“:title”) opens page :page, but the flip book has pages 1 to :last only.'),
                'lineLevel' => __('Contents line :line (“:title”) has a level that is not allowed. Only 1 (chapter) and 2 (a part under it) are allowed.'),
                'needTitle' => __('Type a title for the flip book.'),
                'needReaders' => __('Tick at least one: Staff, Parents or Students.'),
                'progress' => __('Page :done / :total uploaded'),
                'notSameZip' => __('This zip has :pages pages, but they do not fit the pages the flip book is still missing (the flip book has :total pages). Pick the same zip you started with.'),
                'notTaken' => __('The server did not take some pages. Try again; if it keeps happening, tell the person who looks after the website.'),
                'network' => __('The pages could not reach the server. Check the internet, then press Upload again: only the missing pages are sent.'),
                'refused' => __('The server did not take this flip book.'),
                'expired' => __('This page has expired. Reload the page, then use Continue upload on the flip book.'),
                'forbidden' => __('You may not upload flip books here.'),
                'gone' => __('This flip book is not there any more. Close this and look at the list again.'),
                'tooLarge' => __('The server refused a request as too big. Tell the person who looks after the website.'),
                'server' => __('The server had a problem saving the pages. Press Upload again: only the missing pages are sent.'),
            ],
        ];
        $heading = match ($mode) {
            'resume' => __('Continue upload'),
            'part' => __('Add pages'),
            default => __('Upload flip book zip'),
        };
    @endphp

    <x-drawer wire:key="elibrary-drawer" close="closeDrawer" :label="$heading">
        <x-slot:header>
            <p class="t-overline break-words text-ink-muted">{{ $bookDrawerBook?->title ?? $place }}</p>
            <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $heading }}</h2>
        </x-slot:header>

        <div x-data="elibraryBookUpload(@js($bookConfig))" class="flex flex-col gap-8" dusk="book-upload"
            x-effect="$dispatch('book-upload-state', { step })"
            x-on:book-upload-send.window="send()"
            x-on:book-upload-cancel.window="cancel()">

            @if ($mode === 'new')
                {{-- How to make the zip, with the prompt to paste into claude.ai. --}}
                <section class="flex flex-col gap-3 border border-line bg-surface-alt p-4 sm:p-5" aria-labelledby="book-howto"
                    x-data="{ copied: false }" dusk="book-howto">
                    <h3 id="book-howto" class="t-overline text-ink-muted">{{ __('How to make the zip') }}</h3>
                    <ol class="flex max-w-3xl list-decimal flex-col gap-1.5 pl-5 text-body text-ink-soft">
                        <li>{{ __('On claude.ai, open Settings, then Capabilities, and turn on “Code execution and file creation”.') }}</li>
                        <li>{{ __('Start a new chat. Attach the scanned book (a PDF or photos of the pages).') }}</li>
                        <li>{{ __('Press Copy prompt below, paste it into the chat and send it.') }}</li>
                        <li>{{ __('Download the zip Claude makes and pick it here.') }}</li>
                    </ol>
                    <p class="text-sm text-ink-muted">{{ __('A very big book may not fit in one chat. Ask for part 1 in one chat and part 2 in a new chat, then upload part 1 here and use Add pages on the flip book for part 2.') }}</p>
                    <textarea x-ref="prompt" readonly class="sr-only" tabindex="-1" aria-hidden="true">{{ $bookPrompt }}</textarea>
                    <div class="flex flex-wrap items-center gap-3">
                        <x-button size="sm" variant="ghost" dusk="copy-prompt"
                            x-on:click="navigator.clipboard?.writeText($refs.prompt.value).then(() => { copied = true; setTimeout(() => copied = false, 2500) }, () => { $refs.prompt.classList.remove('sr-only'); $refs.prompt.select() })">
                            {{ __('Copy prompt') }}
                        </x-button>
                        <span x-show="copied" x-cloak class="text-sm text-success" role="status">{{ __('Copied. Paste it into the chat.') }}</span>
                    </div>
                </section>
            @elseif ($mode === 'resume')
                <p class="text-body text-ink-soft">{{ __('Pick the same zip you started with. Only the pages the server does not have yet are sent.') }}</p>
            @else
                <p class="text-body text-ink-soft">{{ __('Pick the zip of the next part. Its pages go after the last page of the flip book, and its contents lines are added at the end for you to check.') }}</p>
            @endif

            {{-- Pick the zip: opened and checked here, nothing is sent yet. --}}
            <div class="flex min-w-0 flex-col gap-2">
                <label for="book-zip" class="t-overline text-ink-muted">{{ __('Flip book zip') }}</label>
                <input id="book-zip" type="file" accept=".zip,application/zip" x-ref="zip" dusk="book-zip"
                    x-on:change="pick($event)" x-bind:disabled="step === 'checking' || step === 'sending'"
                    aria-describedby="book-zip-help"
                    class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:capitalize" />
                <p id="book-zip-help" class="font-mono text-sm tracking-[0.06em] text-ink-muted">
                    {{ __('One zip at a time: book.json and WebP pages. Up to :pages pages, each up to :size.', ['pages' => $maxBookPages, 'size' => \App\Services\Chat\ChatFiles::sizeLabel($maxBookPageBytes)]) }}
                </p>
                <p x-show="step === 'checking'" x-cloak class="t-num text-sm text-ink-soft" role="status" aria-live="polite">
                    <span>{{ __('Checking the zip…') }}</span>
                    <span x-show="pageCount > 0" x-text="checked + ' / ' + pageCount"></span>
                </p>
                <p x-show="step === 'ready'" x-cloak class="text-sm text-success" role="status" dusk="book-zip-ready">
                    <span x-text="fileName"></span> · <span x-text="pageCount"></span> {{ __('pages') }} · {{ __('Good to upload.') }}
                </p>
            </div>

            @if ($mode === 'new')
                <div x-show="step === 'ready' || step === 'sending'" x-cloak class="flex flex-col gap-8">
                    <div class="grid max-w-4xl grid-cols-1 gap-6 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <x-form.field name="book_title" x-model="meta.title" :label="__('Title')" required maxlength="200" dusk="book-title"
                                :helper="__('Filled from book.json. Change it if you like.')" />
                        </div>
                        <x-form.field name="book_author" x-model="meta.author" :label="__('Author')" :helper="__('Optional.')" maxlength="150" />
                        <x-form.field name="book_language" x-model="meta.language" :label="__('Language')" :helper="__('Optional. For example English or Hindi.')" maxlength="50" />
                    </div>

                    <fieldset class="flex flex-col gap-3">
                        <legend class="t-overline pb-2 text-ink-muted">{{ __('Who can read it') }}</legend>
                        <div class="flex flex-wrap gap-x-8 gap-y-3">
                            <x-form.checkbox name="book_for_staff" x-model="readers.for_staff" :label="__('Staff')" />
                            <x-form.checkbox name="book_for_parents" x-model="readers.for_parents" :label="__('Parents')" />
                            <x-form.checkbox name="book_for_students" x-model="readers.for_students" :label="__('Students')" />
                        </div>
                    </fieldset>

                    <div class="flex min-w-0 flex-col gap-2">
                        <label for="book-cover" class="t-overline text-ink-muted">{{ __('Cover photo') }}</label>
                        <input id="book-cover" type="file" x-ref="cover" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                            class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:capitalize" />
                        <p class="font-mono text-sm tracking-[0.06em] text-ink-muted">{{ __('Optional. Without one, the zip’s cover.webp is used, or else page 1.') }}</p>
                    </div>
                </div>
            @endif

            <p x-show="note" x-cloak x-text="note" class="font-mono text-sm tracking-[0.06em] text-error" role="alert"></p>

            {{-- Sending: "Page 40 / 150 uploaded". --}}
            <div x-show="step === 'sending' || step === 'done'" x-cloak class="flex max-w-xl flex-col gap-1.5" role="status" aria-live="polite" dusk="book-progress">
                <div class="h-2 w-full overflow-hidden border border-line bg-surface-sunk">
                    <div class="h-full bg-copper transition-[width] duration-200" x-bind:style="'width: ' + percent + '%'"></div>
                </div>
                <p class="t-num text-sm text-ink-soft" x-text="progressText"></p>
                <p x-show="step === 'sending'" class="text-sm text-ink-muted">{{ __('Keep this page open until all pages are uploaded. Cancel stops; the pages sent so far are kept.') }}</p>
            </div>
        </div>

        <x-slot:footer>
            <div class="contents" x-data="{ step: 'pick' }" x-on:book-upload-state.window="step = $event.detail.step">
                <x-button x-bind:disabled="step !== 'ready'" x-on:click="$dispatch('book-upload-send')" dusk="book-send">
                    <span x-show="step !== 'sending'">{{ __('Upload') }}</span>
                    <span x-show="step === 'sending'" x-cloak>{{ __('Uploading…') }}</span>
                </x-button>
                <x-button variant="ghost" x-on:click="step === 'sending' ? $dispatch('book-upload-cancel') : shut()" dusk="book-cancel">{{ __('Cancel') }}</x-button>
            </div>
        </x-slot:footer>
    </x-drawer>
@elseif ($drawer === 'contents' && $contentsBook)
    @php
        $linkOptions = ['' => __('Not linked')];
        foreach ($linkGroups as $group) {
            $linkOptions[$group['value']] = $group['label'];
            foreach ($group['topics'] as $topic) {
                $linkOptions[$topic['value']] = '— '.$topic['label'];
            }
        }
        $levels = ['1' => __('Chapter'), '2' => __('Part')];
        $open = collect($bookLines)->where('is_checked', false)->count();
        $cols = 'xl:grid-cols-[2rem_minmax(0,1.6fr)_5.5rem_8.5rem_7rem_minmax(0,1.3fr)_8.5rem_6.5rem]';
        $pageUrl = fn ($n) => route('smartclass.elibrary.manage.books.page', ['document' => $contentsBook->id, 'n' => max(1, min((int) $n, max(1, $bookPageCount)))]);
    @endphp

    <x-drawer wire:key="elibrary-drawer" close="closeDrawer" :label="__('Check contents')">
        <x-slot:header>
            <p class="t-overline break-words text-ink-muted">{{ $contentsBook->title }} · {{ trans_choice('{1}1 page|[2,*]:count pages', $bookPageCount, ['count' => $bookPageCount]) }}</p>
            <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Check contents') }}</h2>
        </x-slot:header>

        <div class="flex flex-col gap-6" dusk="book-contents">
            <p class="text-body text-ink-soft">
                {{ __('These lines come from the flip book’s contents page. Each one opens a page of the flip book in the mobile app. Look at the small page picture: it should be where the line starts. Link a line to a chapter or topic of this book, so readers can open the flip book there.') }}
            </p>

            <div class="flex flex-wrap items-center gap-3">
                <p class="t-num text-sm text-ink-soft" role="status" dusk="contents-open">
                    @if ($open === 0)
                        <span class="t-label inline-flex bg-success-fill px-1.5 py-0.5 text-xs text-success">✓ {{ __('All checked') }}</span>
                    @else
                        <span class="t-label inline-flex bg-warning-fill px-1.5 py-0.5 text-xs text-warning">⚠ {{ trans_choice('{1}1 line needs a look|[2,*]:count lines need a look', $open, ['count' => $open]) }}</span>
                    @endif
                </p>
                @if ($canMakeChapters)
                    <x-button size="sm" variant="copper" wire:click="makeChaptersFromContents" wire:loading.attr="disabled" wire:target="makeChaptersFromContents" dusk="make-chapters"
                        wire:confirm="{{ __('Make chapters from the contents? Each chapter line becomes a chapter of this book, and each part line a topic under it.') }}"
                        data-confirm-label="{{ __('Make chapters') }}">
                        <span wire:loading.remove wire:target="makeChaptersFromContents">{{ __('Make chapters from contents') }}</span>
                        <span wire:loading wire:target="makeChaptersFromContents">{{ __('Making…') }}</span>
                    </x-button>
                @endif
            </div>

            <div class="max-w-xs">
                <x-form.field name="contentsPagesText" wire:model.blur="contentsPagesText" :label="__('Contents pages')" dusk="contents-pages"
                    :helper="__('The page numbers of the flip book’s own contents page, like 3, 4. The app shows its own Contents page there.')" />
            </div>

            <div role="table" aria-label="{{ __('Contents lines') }}" class="flex flex-col border-t border-line" wire:loading.class="opacity-60" wire:target="addLine,removeLine,moveLine">
                <div role="row" class="hidden gap-x-3 border-b border-line bg-surface-sunk px-3 py-2.5 xl:grid {{ $cols }}">
                    <span role="columnheader" class="t-overline text-ink-muted">#</span>
                    <span role="columnheader" class="t-overline text-ink-muted">{{ __('Title') }}</span>
                    <span role="columnheader" class="t-overline text-ink-muted">{{ __('Printed page') }}</span>
                    <span role="columnheader" class="t-overline text-ink-muted">{{ __('Opens page') }}</span>
                    <span role="columnheader" class="t-overline text-ink-muted">{{ __('Level') }}</span>
                    <span role="columnheader" class="t-overline text-ink-muted">{{ __('Chapter or topic') }}</span>
                    <span role="columnheader" class="t-overline text-ink-muted">{{ __('Checked') }}</span>
                    <span role="columnheader"><span class="sr-only">{{ __('Actions') }}</span></span>
                </div>

                @forelse ($bookLines as $i => $line)
                    <div role="row" wire:key="line-{{ $line['key'] }}" dusk="line-{{ $i }}"
                        @class([
                            'grid grid-cols-2 items-start gap-x-3 gap-y-3 border-b border-line-soft px-3 py-4 xl:items-center xl:py-2', $cols,
                            'bg-warning-fill/40' => ! $line['is_checked'],
                        ])>
                        <span role="cell" class="t-num col-span-2 text-sm text-ink-muted xl:col-span-1">
                            <span class="xl:hidden">{{ __('Line') }}</span> {{ $i + 1 }}
                        </span>
                        <div role="cell" @class(['col-span-2 xl:col-span-1', 'xl:pl-4' => (int) $line['level'] === 2])>
                            <x-form.field name="bookLines.{{ $i }}.title" wire:model.blur="bookLines.{{ $i }}.title" :label="__('Title')" hide-label maxlength="200" />
                        </div>
                        <div role="cell">
                            <x-form.field name="bookLines.{{ $i }}.printed_page" wire:model.blur="bookLines.{{ $i }}.printed_page" :label="__('Printed page')" class="t-num" maxlength="10" />
                        </div>
                        <div role="cell" class="flex items-end gap-2">
                            <div class="min-w-0 flex-1">
                                <x-form.field type="number" name="bookLines.{{ $i }}.page" wire:model.blur="bookLines.{{ $i }}.page" :label="__('Opens page')" class="t-num" min="1" :max="$bookPageCount" />
                            </div>
                            <img src="{{ $pageUrl($line['page']) }}" alt="{{ __('Page :n', ['n' => $line['page']]) }}" loading="lazy"
                                class="h-14 w-10 shrink-0 border border-line bg-surface-sunk object-cover" />
                        </div>
                        <div role="cell">
                            <x-form.select name="bookLines.{{ $i }}.level" wire:model.live="bookLines.{{ $i }}.level" :label="__('Level')" :options="$levels" keyed />
                        </div>
                        <div role="cell" class="col-span-2 xl:col-span-1">
                            <x-form.select name="bookLines.{{ $i }}.link" wire:model.live="bookLines.{{ $i }}.link" :label="__('Chapter or topic')" :options="$linkOptions" keyed
                                :placeholder="__('Not linked')" />
                        </div>
                        <div role="cell">
                            <button type="button" wire:click="tickLine({{ $i }})" dusk="tick-{{ $i }}" aria-pressed="{{ $line['is_checked'] ? 'true' : 'false' }}"
                                @class([
                                    't-label inline-flex min-h-9 items-center gap-1.5 border px-2 text-xs',
                                    'border-success bg-success-fill text-success' => $line['is_checked'],
                                    'border-warning bg-warning-fill text-warning' => ! $line['is_checked'],
                                ])>
                                @if ($line['is_checked'])
                                    <span aria-hidden="true">✓</span> {{ __('Checked') }}
                                @else
                                    <span aria-hidden="true">⚠</span> {{ __('Needs a look') }}
                                @endif
                            </button>
                        </div>
                        <div role="cell" class="flex items-center justify-end gap-1">
                            <button type="button" wire:click="moveLine({{ $i }}, -1)" @disabled($loop->first) class="flex size-9 items-center justify-center text-ink-muted hover:bg-surface-tint hover:text-ink disabled:opacity-30" aria-label="{{ __('Move line :n up', ['n' => $i + 1]) }}">
                                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" class="size-4" aria-hidden="true"><path d="M10 16V4m-5 5 5-5 5 5" /></svg>
                            </button>
                            <button type="button" wire:click="moveLine({{ $i }}, 1)" @disabled($loop->last) class="flex size-9 items-center justify-center text-ink-muted hover:bg-surface-tint hover:text-ink disabled:opacity-30" aria-label="{{ __('Move line :n down', ['n' => $i + 1]) }}">
                                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" class="size-4" aria-hidden="true"><path d="M10 4v12m-5-5 5 5 5-5" /></svg>
                            </button>
                            <button type="button" wire:click="removeLine({{ $i }})" dusk="remove-line-{{ $i }}" class="flex size-9 items-center justify-center text-error hover:bg-error-fill" aria-label="{{ __('Remove line :n', ['n' => $i + 1]) }}">
                                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" class="size-4" aria-hidden="true"><path d="M5 5l10 10M15 5L5 15" /></svg>
                            </button>
                        </div>
                    </div>
                @empty
                    <p class="px-3 py-6 text-body text-ink-soft" dusk="contents-empty">{{ __('No contents lines. Add one for each chapter, or leave it empty: the flip book still opens at page 1.') }}</p>
                @endforelse
            </div>

            <div>
                <x-button size="sm" variant="ghost" wire:click="addLine" dusk="add-line">{{ __('Add a line') }}</x-button>
            </div>
        </div>

        <x-slot:footer>
            <x-button wire:click="saveContents" wire:loading.attr="disabled" wire:target="saveContents,saveContentsForLater" dusk="save-contents">
                <span wire:loading.remove wire:target="saveContents">{{ __('Save') }}</span>
                <span wire:loading wire:target="saveContents">{{ __('Saving…') }}</span>
            </x-button>
            @unless ($contentsBook->isReadyBook())
                <x-button variant="ghost" wire:click="saveContentsForLater" wire:loading.attr="disabled" wire:target="saveContents,saveContentsForLater" dusk="save-contents-later">{{ __('Save for later') }}</x-button>
            @endunless
            <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
        </x-slot:footer>
    </x-drawer>
@endif

{{-- Why a zip (or a save) was refused: in the middle of the screen until Cancel. --}}
@if ($bookProblem !== null)
    <div wire:key="book-problem" class="relative z-[56]">
        <x-confirm center cancel="closeBookProblem" dusk="book-problem"
            :title="__('This cannot be used')" :body="$bookProblem" />
    </div>
@elseif ($bookLeft !== [])
    <div wire:key="book-left" class="relative z-[56]">
        <x-confirm center cancel="closeBookProblem" dusk="book-left"
            :title="trans_choice('{1}1 line still needs a look|[2,*]:count lines still need a look', count($bookLeft), ['count' => count($bookLeft)])"
            :body="__('The contents are saved, but the flip book is not ready yet. Fix the link of each line below, or press its Needs a look button to tick it, then press Save.')">
            <ul class="mt-4 flex max-h-64 flex-col gap-1 overflow-y-auto border-t border-line pt-3 text-body text-ink">
                @foreach ($bookLeft as $left)
                    <li class="break-words">⚠ {{ $left }}</li>
                @endforeach
            </ul>
        </x-confirm>
    </div>
@endif
