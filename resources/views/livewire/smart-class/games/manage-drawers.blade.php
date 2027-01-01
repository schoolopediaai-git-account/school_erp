{{--
 | Manage Games' drawers: Upload games (zips, a name each, one cover, who
 | can play; the claude.ai prompt with Copy), Edit, Replace file and
 | Preview (the game in a sandboxed frame).
 |
 | A picked zip is opened and checked in the browser first (gameZipCheck,
 | resources/js/game-zip-check.js) with the server's own rules: any problem
 | goes to the centred box and nothing is sent. The server checks again.
--}}
@php
    $tickKeys = [
        ['form.for_staff', __('Staff')],
        ['form.for_parents', __('Parents')],
        ['form.for_students', __('Students')],
    ];
    $fileInput = 'max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:capitalize';
    $zipWords = [
        'notZip' => __('“:name” is not a zip file. Put the game’s HTML file (and its pictures and sounds) in a zip and upload that.'),
        'empty' => __('“:name” is empty.'),
        'tooBig' => __('“:name” is :size. A game file can be at most :max.'),
        'broken' => __('“:name” is broken and cannot be read. Make the zip again.'),
        'tooManyEntries' => __('“:name” has :count files. A game zip can have at most :max.'),
        'badPath' => __('“:name” has a file with a name that is not allowed (“:file”). Make the zip again from the game’s folder.'),
        'named' => __('“:name” has “:file”, :reason. It is not allowed in a game.'),
        'hidden' => __('a hidden file'),
        'dangerous' => __('a file that could run on a server (.:ext)'),
        'deviceName' => __('a name Windows keeps for itself (:name)'),
        'notAllowed' => __('“:name” has “:file”, which is not allowed in a game. A game zip can have one HTML file, pictures, sounds, css, js, json and font files only.'),
        'fileTooBig' => __('“:name” has “:file”, which is :size when unzipped. One file can be at most :max.'),
        'ratio' => __('“:name” has “:file”, which grows far too big when unzipped. This zip is not safe.'),
        'unpackedTooBig' => __('“:name” is too big when unzipped (more than :max). Use smaller pictures and sounds.'),
        'noHtml' => __('“:name” has no HTML file. Put the game’s .html file in the zip.'),
        'manyHtml' => __('“:name” has :count HTML files (:files). A game zip must have exactly one HTML file.'),
        'notHtml' => __('“:file” in “:name” is not a real HTML page.'),
        'text' => __('“:file” in “:name” cannot be uploaded: it :reason. Ask claude.ai to make the game again without it.'),
        'dataUrl' => __('loads code from a data: address'),
        'outsideSite' => __('loads files from :site, which is not allowed (only cdnjs, jsdelivr, unpkg and Google Fonts)'),
        'tooMany' => __('You picked :count zips. Up to :max game zips can be uploaded at once. Pick :max or fewer, then upload the rest in a second go.'),
        'checking' => __('Checking zip :done of :total…'),
    ];
@endphp

@if ($drawer === 'upload')
    <x-drawer wire:key="games-drawer" close="closeDrawer" :label="__('Upload games')">
        <x-slot:header>
            <p class="t-overline break-words text-ink-muted">{{ $uploadPlace }}</p>
            <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Upload games') }}</h2>
        </x-slot:header>

        <div class="flex flex-col gap-8">
            {{-- How to make a game, with the prompt to paste into claude.ai. --}}
            <section class="flex flex-col gap-3 border border-line bg-surface-alt p-4 sm:p-5" aria-labelledby="game-howto"
                x-data="{ copied: false }" dusk="game-howto">
                <h3 id="game-howto" class="t-overline text-ink-muted">{{ __('How to make a game') }}</h3>
                <ol class="flex max-w-3xl list-decimal flex-col gap-1.5 pl-5 text-body text-ink-soft">
                    <li>{{ __('Press Copy prompt below. Open claude.ai, start a new chat, paste the prompt and send it.') }}</li>
                    <li>{{ __('Play the game there. Ask Claude to change anything you do not like.') }}</li>
                    <li>{{ __('Download the game as an HTML file. Put it in a zip file, with any pictures or sounds it uses.') }}</li>
                    <li>{{ __('Pick the zip below and press Upload.') }}</li>
                </ol>
                <textarea x-ref="prompt" readonly class="sr-only" tabindex="-1" aria-hidden="true" dusk="game-prompt">{{ $prompt }}</textarea>
                <div class="flex flex-wrap items-center gap-3">
                    <x-button size="sm" variant="ghost" dusk="copy-prompt"
                        x-on:click="navigator.clipboard?.writeText($refs.prompt.value).then(() => { copied = true; setTimeout(() => copied = false, 2500) }, () => { $refs.prompt.classList.remove('sr-only'); $refs.prompt.select() })">
                        {{ __('Copy prompt') }}
                    </x-button>
                    <span x-show="copied" x-cloak class="text-sm text-success" role="status">{{ __('Copied. Paste it into the chat on claude.ai.') }}</span>
                </div>
            </section>

            {{-- The zips: checked here first, then sent. --}}
            <div class="flex min-w-0 flex-col gap-2"
                x-data="gameZipCheck(@js(['rules' => $zipRules, 'property' => 'files', 'max' => $maxPerUpload, 'words' => $zipWords]))"
                dusk="game-zips">
                <label for="game-zips" class="t-overline text-ink-muted">{{ __('Game zip files') }}</label>
                <input id="game-zips" type="file" multiple accept=".zip,application/zip" x-ref="zips" dusk="game-zip-input"
                    x-on:change="pick($event)" x-bind:disabled="step === 'checking' || step === 'sending'"
                    aria-describedby="game-zips-help" class="{{ $fileInput }}" />
                <p id="game-zips-help" class="font-mono text-sm tracking-[0.06em] text-ink-muted">
                    {{ __('Zip files only, up to :max each. Up to :count zips at once. Each zip holds one HTML file, and can also hold pictures, sounds, css, js and fonts.', ['max' => $maxLabel, 'count' => $maxPerUpload]) }}
                </p>
                <p x-show="step === 'checking'" x-cloak class="t-num text-sm text-ink-soft" role="status" aria-live="polite" x-text="checkingText"></p>
                <div x-show="step === 'sending'" x-cloak class="flex flex-col gap-1.5" role="status" aria-live="polite">
                    <div class="h-2 w-full overflow-hidden border border-line bg-surface-sunk">
                        <div class="h-full bg-copper transition-[width] duration-200" x-bind:style="'width: ' + progress + '%'"></div>
                    </div>
                    <p class="t-num text-sm text-ink-soft"><span>{{ __('Sending') }}</span> <span x-text="progress + '%'"></span></p>
                </div>
                <p x-show="step === 'failed'" x-cloak class="text-sm text-error" role="alert">{{ __('The zips could not reach the server. Check the internet and pick them again.') }}</p>
                @error('files')<p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>@enderror
                @foreach ($errors->get('files.*') as $messages)
                    @foreach ($messages as $message)
                        <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                    @endforeach
                @endforeach
            </div>

            @if (count($files) > 0)
                {{-- One name per zip, filled from the game's <title>. --}}
                <fieldset class="flex flex-col gap-4" dusk="game-names">
                    <legend class="t-overline pb-2 text-ink-muted">{{ __('Names') }}</legend>
                    @foreach ($files as $i => $file)
                        <div wire:key="game-file-{{ $i }}" class="flex flex-col gap-2 sm:flex-row sm:items-end">
                            <div class="min-w-0 flex-1">
                                <x-form.field name="titles.{{ $i }}" wire:model="titles.{{ $i }}" :label="__('Name of game :n', ['n' => $i + 1])" maxlength="200"
                                    :helper="$file->getClientOriginalName().' · '.\App\Services\Chat\ChatFiles::sizeLabel((int) $file->getSize())" dusk="game-title-{{ $i }}" />
                            </div>
                            <x-button size="sm" variant="ghost" wire:click="dropFile({{ $i }})" dusk="drop-file-{{ $i }}">{{ __('Leave out') }}</x-button>
                        </div>
                    @endforeach
                </fieldset>
            @endif

            <div class="flex min-w-0 flex-col gap-2">
                <label for="game-cover" class="t-overline text-ink-muted">{{ __('Cover picture') }}</label>
                <input id="game-cover" type="file" wire:model="cover" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" class="{{ $fileInput }}" dusk="game-cover" />
                <p class="font-mono text-sm tracking-[0.06em] text-ink-muted">{{ __('Optional. JPG, PNG or WebP, up to 2 MB. Used for every game in this upload. Without one, a coloured tile with the name is shown.') }}</p>
                <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="cover">{{ __('Uploading…') }}</p>
                @error('cover')<p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>@enderror
            </div>

            <fieldset class="flex flex-col gap-3">
                <legend class="t-overline pb-2 text-ink-muted">{{ __('Who can play it') }}</legend>
                <div class="flex flex-wrap gap-x-8 gap-y-3">
                    @foreach ($tickKeys as [$key, $label])
                        <x-form.checkbox :name="$key" wire:model="{{ $key }}" :label="$label" />
                    @endforeach
                </div>
                @error('form.readers')<p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>@enderror
                <p class="text-sm text-ink-muted">{{ __('The ticked people of this class are told about the new game in the app.') }}</p>
            </fieldset>
        </div>

        <x-slot:footer>
            <x-button wire:click="saveUpload" wire:loading.attr="disabled" wire:target="saveUpload,files,cover" :disabled="count($files) === 0" dusk="save-upload">
                <span wire:loading.remove wire:target="saveUpload">{{ __('Upload') }}</span>
                <span wire:loading wire:target="saveUpload">{{ __('Saving…') }}</span>
            </x-button>
            <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
        </x-slot:footer>
    </x-drawer>
@elseif ($drawer === 'edit' && $editing)
    <x-drawer wire:key="games-drawer" close="closeDrawer" :label="__('Edit game')">
        <x-slot:header>
            <p class="t-overline break-words text-ink-muted">{{ $editing->original_name }}</p>
            <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Edit game') }}</h2>
        </x-slot:header>

        <form wire:submit="saveGame" id="game-edit-form" class="flex max-w-2xl flex-col gap-8">
            <x-form.field name="form.title" wire:model="form.title" :label="__('Name')" required maxlength="200" dusk="game-title" />

            <fieldset class="flex flex-col gap-3">
                <legend class="t-overline pb-2 text-ink-muted">{{ __('Who can play it') }}</legend>
                <div class="flex flex-wrap gap-x-8 gap-y-3">
                    @foreach ($tickKeys as [$key, $label])
                        <x-form.checkbox :name="$key" wire:model="{{ $key }}" :label="$label" />
                    @endforeach
                </div>
                @error('form.readers')<p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>@enderror
            </fieldset>

            <div class="flex min-w-0 flex-col gap-2">
                <span class="t-overline text-ink-muted">{{ __('Cover picture') }}</span>
                @if ($editing->cover_path && ! $cover)
                    <div class="flex flex-wrap items-center gap-3">
                        <img src="{{ route('smartclass.games.manage.cover', ['game' => $editing->id, 'v' => $editing->updated_at?->getTimestamp()]) }}" alt="{{ __('Cover picture now') }}"
                            @class(['size-20 border border-line object-cover', 'opacity-40' => $removeCover])>
                        @if ($removeCover)
                            <span class="t-label text-sm text-error">{{ __('Taken off when you save') }}</span>
                            <x-button size="sm" variant="ghost" wire:click="$set('removeCover', false)">{{ __('Keep it') }}</x-button>
                        @else
                            <x-button size="sm" variant="ghost-danger" wire:click="$set('removeCover', true)" dusk="remove-cover">{{ __('Take off cover') }}</x-button>
                        @endif
                    </div>
                @endif
                <input type="file" wire:model="cover" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" aria-label="{{ __('Cover picture') }}" class="{{ $fileInput }}" />
                <p class="font-mono text-sm tracking-[0.06em] text-ink-muted">{{ $editing->cover_path ? __('Choosing a picture replaces the cover above.') : __('JPG, PNG or WebP, up to 2 MB.') }}</p>
                @error('cover')<p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>@enderror
            </div>
        </form>

        <x-slot:footer>
            <x-button type="submit" form="game-edit-form" wire:loading.attr="disabled" wire:target="saveGame,cover" dusk="save-game">
                <span wire:loading.remove wire:target="saveGame">{{ __('Save game') }}</span>
                <span wire:loading wire:target="saveGame">{{ __('Saving…') }}</span>
            </x-button>
            <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
            <x-button variant="ghost-danger" class="sm:ml-auto" wire:click="removeGame({{ $editing->id }})"
                wire:confirm="{{ __('Remove the game “:title”? Players will no longer see it in the app. Its scores stay in the Game report.', ['title' => $editing->title]) }}"
                data-confirm-danger data-confirm-label="{{ __('Remove') }}" dusk="remove-from-edit">{{ __('Remove') }}</x-button>
        </x-slot:footer>
    </x-drawer>
@elseif ($drawer === 'replace' && $editing)
    <x-drawer wire:key="games-drawer" close="closeDrawer" :label="__('Replace file')">
        <x-slot:header>
            <p class="t-overline break-words text-ink-muted">{{ $editing->title }}</p>
            <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Replace file') }}</h2>
        </x-slot:header>

        <div class="flex max-w-3xl flex-col gap-6">
            <p class="text-body text-ink-soft">{{ __('The name, cover and who can play it stay the same. Players get the new game from now on. Nobody gets a message about a replaced file.') }}</p>
            <p class="t-num text-sm text-ink-muted">{{ __('File now: :name', ['name' => $editing->original_name]) }} · {{ \App\Services\Chat\ChatFiles::sizeLabel((int) $editing->file_size) }}</p>
            <div class="flex min-w-0 flex-col gap-2"
                x-data="gameZipCheck(@js(['rules' => $zipRules, 'property' => 'replacement', 'max' => 1, 'words' => $zipWords]))" dusk="game-replace">
                <label for="game-replacement" class="t-overline text-ink-muted">{{ __('New game zip') }}</label>
                <input id="game-replacement" type="file" accept=".zip,application/zip" x-ref="zips" dusk="game-replacement"
                    x-on:change="pick($event)" x-bind:disabled="step === 'checking' || step === 'sending'" class="{{ $fileInput }}" />
                <p class="font-mono text-sm tracking-[0.06em] text-ink-muted">{{ __('One zip file, up to :max.', ['max' => $maxLabel]) }}</p>
                <p x-show="step === 'checking'" x-cloak class="t-num text-sm text-ink-soft" role="status" x-text="checkingText"></p>
                <p x-show="step === 'sending'" x-cloak class="t-num text-sm text-ink-soft" role="status"><span>{{ __('Sending') }}</span> <span x-text="progress + '%'"></span></p>
                <p x-show="step === 'ready'" x-cloak class="text-sm text-success" role="status">{{ __('Ready. Press Replace file to save.') }}</p>
                <p x-show="step === 'failed'" x-cloak class="text-sm text-error" role="alert">{{ __('The zip could not reach the server. Check the internet and pick it again.') }}</p>
                @error('replacement')<p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>@enderror
            </div>
        </div>

        <x-slot:footer>
            <x-button wire:click="replaceFile" wire:loading.attr="disabled" wire:target="replaceFile,replacement" :disabled="$replacement === null" dusk="save-replace">
                <span wire:loading.remove wire:target="replaceFile">{{ __('Replace file') }}</span>
                <span wire:loading wire:target="replaceFile">{{ __('Saving…') }}</span>
            </x-button>
            <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
        </x-slot:footer>
    </x-drawer>
@elseif ($drawer === 'preview' && $editing && $previewUrl)
    <x-drawer wire:key="games-drawer" close="closeDrawer" :label="__('Preview: :title', ['title' => $editing->title])">
        <x-slot:header>
            <p class="t-overline break-words text-ink-muted">{{ __('Preview · only you see this') }}</p>
            <h2 class="pt-1 text-xl leading-7 font-medium break-words text-ink">{{ $editing->title }}</h2>
        </x-slot:header>

        {{-- The game runs in a sandboxed frame with no access to this page or
             its login (no allow-same-origin). It can only send its score
             here; a message from anything but this frame is ignored. --}}
        <div class="flex h-full min-h-[70vh] flex-col gap-3" dusk="game-preview"
            x-data="{
                result: '',
                started: false,
                src: null,
                loads: 0,
                stopped: false,
                {{-- A game may only ever load its own page once. A second load
                     of the same address means it moved the frame to another
                     page (a possible fake login page): the preview is stopped. --}}
                frameLoaded() {
                    const src = this.$refs.frame.getAttribute('src');
                    if (src !== this.src) {
                        this.src = src;
                        this.loads = 1;
                        if (src !== 'about:blank') this.stopped = false;
                        return;
                    }
                    this.loads++;
                    if (this.loads > 1 && src !== 'about:blank') {
                        this.stopped = true;
                        this.started = false;
                        this.result = '';
                        this.$refs.frame.setAttribute('src', 'about:blank');
                    }
                },
                receive(event) {
                    if (event.source !== this.$refs.frame.contentWindow) return;
                    const data = event.data;
                    if (!data || typeof data !== 'object' || data.type !== 'school-game') return;
                    if (data.event === 'start') { this.started = true; return; }
                    if (data.event !== 'finish') return;
                    const num = (v) => (typeof v === 'number' && isFinite(v) ? Math.round(v * 100) / 100 : null);
                    const score = num(data.score), max = num(data.max), stars = num(data.stars);
                    this.result = @js(__('Score: :score / :max, stars :stars'))
                        .replace(':score', score ?? '–').replace(':max', max ?? '–').replace(':stars', stars ?? '–');
                },
            }"
            x-on:message.window="receive($event)">
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
                <p class="text-ink-muted">{{ __('This is how the game looks. In the phone app it fills the screen and shows the school name and logo.') }}</p>
                <p x-show="started && !result" x-cloak class="t-label text-copper-text" role="status">{{ __('Playing…') }}</p>
                <p x-show="result" x-cloak class="t-label t-num text-success" role="status" x-text="result" dusk="preview-result"></p>
            </div>
            <p x-show="stopped" x-cloak class="border border-error px-4 py-3 text-sm text-error" role="alert" dusk="preview-stopped">{{ __('This game tried to open another page, so the preview was stopped.') }}</p>
            <iframe x-ref="frame" src="{{ $previewUrl }}" sandbox="allow-scripts" referrerpolicy="no-referrer" x-on:load="frameLoaded()"
                title="{{ __('Game preview: :title', ['title' => $editing->title]) }}"
                class="min-h-[60vh] w-full flex-1 border border-line bg-surface-raised"></iframe>
        </div>

        <x-slot:footer>
            <x-button variant="ghost" wire:click="preview({{ $editing->id }})" dusk="preview-restart">{{ __('Start again') }}</x-button>
            <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
        </x-slot:footer>
    </x-drawer>
@endif
