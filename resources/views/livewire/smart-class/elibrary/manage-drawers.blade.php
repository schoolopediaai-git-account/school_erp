{{--
 | Manage E-library's drawers: class, subject, chapter, topic, upload
 | settings, edit a PDF, replace its file - and the upload box (a small box in
 | the middle of the screen with only the file picker). Remove is a red button of its own in an Edit
 | drawer, asked in the app's own box - or, while something is still under
 | the row, a line saying what to remove first (manage-remove).
--}}
@php
    $readerTicks = function () {
        return [
            ['doc.for_staff', __('Staff')],
            ['doc.for_parents', __('Parents')],
            ['doc.for_students', __('Students')],
        ];
    };
@endphp

@if ($drawer === 'class')
    <x-drawer wire:key="elibrary-drawer" close="closeDrawer" :label="$editingId ? __('Edit class') : __('Add class')">
        <x-slot:header>
            <p class="t-overline text-ink-muted">{{ __('E-library class') }}</p>
            <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $editingId ? __('Edit class') : __('Add class') }}</h2>
        </x-slot:header>

        <form wire:submit="saveClass" id="class-form" class="flex max-w-xl flex-col gap-6">
            <x-form.field name="classForm.name" wire:model="classForm.name" :label="__('Class name')" required
                :placeholder="__('Like Class V or Nursery')"
                :helper="__('Type it the way readers should see it. It is only for the E-library.')"
                maxlength="100" autofocus dusk="class-name" />
            <x-form.checkbox name="classForm.is_active" wire:model="classForm.is_active" :label="__('Show to readers')"
                :helper="__('Untick to hide this class and everything in it from readers for now.')" />
        </form>

        <x-slot:footer>
            <x-button type="submit" form="class-form" wire:loading.attr="disabled" wire:target="saveClass" dusk="save-class">
                <span wire:loading.remove wire:target="saveClass">{{ $editingId ? __('Save class') : __('Add class') }}</span>
                <span wire:loading wire:target="saveClass">{{ __('Saving…') }}</span>
            </x-button>
            <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
            @include('livewire.smart-class.elibrary.manage-remove', ['method' => 'removeClass', 'question' => __('Remove the class “:name”? It leaves the E-library list.', ['name' => $classForm['name']])])
        </x-slot:footer>
    </x-drawer>
@elseif ($drawer === 'subject')
    <x-drawer wire:key="elibrary-drawer" close="closeDrawer" :label="$editingId ? __('Edit book') : __('Add book')">
        <x-slot:header>
            <p class="t-overline text-ink-muted">{{ $tab === 'general' ? __('General book') : (($picked['class']['name'] ?? null) ?? __('Class book')) }}</p>
            <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $editingId ? __('Edit book') : __('Add book') }}</h2>
        </x-slot:header>

        <form wire:submit="saveSubject" id="subject-form" class="flex max-w-xl flex-col gap-6">
            <x-form.field name="subjectForm.name" wire:model="subjectForm.name" :label="__('Book name')" required
                :placeholder="$tab === 'general' ? __('Like Novel or Story book') : __('Like Mathematics')"
                maxlength="100" autofocus dusk="subject-name" />
            <x-form.field name="subjectForm.short_name" wire:model="subjectForm.short_name" :label="__('Short name')"
                :helper="__('Optional. For small screens, like Maths.')" maxlength="30" />

            <div class="flex flex-col gap-2">
                <label for="subject-colour" class="t-overline text-ink-muted">{{ __('Colour') }}</label>
                <div class="flex flex-wrap items-center gap-3">
                    <input id="subject-colour" type="color" wire:model.live.debounce.300ms="subjectForm.colour" class="h-10 w-14 cursor-pointer border border-line bg-transparent" />
                    @if ($subjectForm['colour'] !== '')
                        <x-button size="sm" variant="ghost" wire:click="clearColour">{{ __('No colour') }}</x-button>
                    @else
                        <span class="text-sm text-ink-muted">{{ __('No colour picked') }}</span>
                    @endif
                </div>
                <p class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">{{ __('Optional. The colour of the book’s card on the E-library page.') }}</p>
                @error('subjectForm.colour')
                    <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                @enderror
            </div>

            @php
                // A logo just picked shows straight away - only when its bytes are a JPG, PNG or WebP (never an SVG).
                $logoPreview = null;
                if ($logo && ! $errors->has('logo')) {
                    try {
                        $logoPreview = in_array($logo->getMimeType(), \App\Services\SmartClass\SubjectIcons::MIMES, true) ? $logo->temporaryUrl() : null;
                    } catch (\Throwable) {
                        $logoPreview = null;
                    }
                }
                $hasLogo = $editingSubject !== null && filled($editingSubject->icon_path);
            @endphp
            <div class="flex min-w-0 flex-col gap-2" dusk="subject-logo">
                <label for="subject-logo" class="t-overline text-ink-muted">{{ __('Book logo') }}</label>
                <div class="flex flex-wrap items-center gap-4">
                    <span class="flex size-20 shrink-0 items-center justify-center border border-line bg-surface-sunk">
                        <x-elibrary.subject-icon :subject="$editingSubject" :colour="$subjectForm['colour'] !== '' ? $subjectForm['colour'] : null"
                            :src="$logoPreview" :book="$removeLogo && ! $logoPreview" :class="\Illuminate\Support\Arr::toCssClasses(['size-16', 'opacity-60' => $removeLogo && ! $logoPreview])" />
                    </span>
                    <div class="flex min-w-0 flex-col items-start gap-2">
                        @if ($logo)
                            <span class="t-label text-sm text-ink-soft">{{ __('New logo, kept when you save') }}</span>
                            <x-button size="sm" variant="ghost" wire:click="clearLogo">{{ __('Do not use this picture') }}</x-button>
                        @elseif ($hasLogo && $removeLogo)
                            <span class="t-label text-sm text-error">{{ __('Logo taken off when you save') }}</span>
                            <x-button size="sm" variant="ghost" wire:click="$set('removeLogo', false)">{{ __('Keep it') }}</x-button>
                        @elseif ($hasLogo)
                            <x-button size="sm" variant="ghost-danger" wire:click="$set('removeLogo', true)" dusk="remove-logo">{{ __('Remove logo') }}</x-button>
                        @else
                            <span class="text-sm text-ink-muted">{{ __('No logo: a book picture in the book’s colour is shown.') }}</span>
                        @endif
                    </div>
                </div>
                <input id="subject-logo" type="file" wire:model="logo" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                    class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:capitalize" />
                <p wire:loading wire:target="logo" class="font-mono text-sm tracking-[0.06em] text-ink-muted">{{ __('Uploading…') }}</p>
                <p class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">{{ __('Optional. A small square picture for the book’s card, like a book or a globe. JPG, PNG or WebP, up to :max.', ['max' => $logoMaxLabel]) }}</p>
                @error('logo')
                    <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <x-form.checkbox name="subjectForm.is_active" wire:model="subjectForm.is_active" :label="__('Show to readers')"
                :helper="__('Untick to hide this book from readers for now.')" />
        </form>

        <x-slot:footer>
            <x-button type="submit" form="subject-form" wire:loading.attr="disabled" wire:target="saveSubject,logo" dusk="save-subject">
                <span wire:loading.remove wire:target="saveSubject">{{ $editingId ? __('Save book') : __('Add book') }}</span>
                <span wire:loading wire:target="saveSubject">{{ __('Saving…') }}</span>
            </x-button>
            <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
            @include('livewire.smart-class.elibrary.manage-remove', ['method' => 'removeSubject', 'question' => __('Remove the book “:name”? It leaves the E-library list.', ['name' => $subjectForm['name']])])
        </x-slot:footer>
    </x-drawer>
@elseif ($drawer === 'chapter')
    <x-drawer wire:key="elibrary-drawer" close="closeDrawer" :label="$editingId ? __('Edit chapter') : __('Add chapter')">
        <x-slot:header>
            <p class="t-overline break-words text-ink-muted">{{ collect([($picked['class']['name'] ?? null), ($picked['subject']['name'] ?? null)])->filter()->implode(' · ') }}</p>
            <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $editingId ? __('Edit chapter') : __('Add chapter') }}</h2>
        </x-slot:header>

        <form wire:submit="saveChapter" id="chapter-form" class="grid max-w-2xl grid-cols-1 gap-6 sm:grid-cols-[10rem_minmax(0,1fr)]">
            <x-form.field name="chapterForm.number" wire:model="chapterForm.number" :label="__('Number')"
                :helper="__('Shown as “Ch 3”. Optional.')" maxlength="20" dusk="chapter-number" />
            <x-form.field name="chapterForm.name" wire:model="chapterForm.name" :label="__('Chapter name')" required
                maxlength="150" autofocus dusk="chapter-name" />
            <div class="sm:col-span-2">
                <x-form.checkbox name="chapterForm.is_active" wire:model="chapterForm.is_active" :label="__('Show to readers')"
                    :helper="__('Untick to hide this chapter and its PDFs from readers for now.')" />
            </div>
        </form>

        <x-slot:footer>
            <x-button type="submit" form="chapter-form" wire:loading.attr="disabled" wire:target="saveChapter" dusk="save-chapter">
                <span wire:loading.remove wire:target="saveChapter">{{ __('Save chapter') }}</span>
                <span wire:loading wire:target="saveChapter">{{ __('Saving…') }}</span>
            </x-button>
            <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
            @include('livewire.smart-class.elibrary.manage-remove', ['method' => 'removeChapter', 'question' => __('Remove the chapter “:name”?', ['name' => $chapterForm['name']])])
        </x-slot:footer>
    </x-drawer>
@elseif ($drawer === 'topic')
    <x-drawer wire:key="elibrary-drawer" close="closeDrawer" :label="$editingId ? __('Edit topic') : __('Add topic')">
        <x-slot:header>
            <p class="t-overline break-words text-ink-muted">{{ collect([($picked['subject']['name'] ?? null), ($picked['chapter']['name'] ?? null)])->filter()->implode(' · ') }}</p>
            <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $editingId ? __('Edit topic') : __('Add topic') }}</h2>
        </x-slot:header>

        <form wire:submit="saveTopic" id="topic-form" class="flex max-w-xl flex-col gap-6">
            <x-form.field name="topicForm.name" wire:model="topicForm.name" :label="__('Topic name')" required
                maxlength="150" autofocus dusk="topic-name" />
            <x-form.checkbox name="topicForm.is_active" wire:model="topicForm.is_active" :label="__('Show to readers')"
                :helper="__('Untick to hide this topic and its PDFs from readers for now.')" />
        </form>

        <x-slot:footer>
            <x-button type="submit" form="topic-form" wire:loading.attr="disabled" wire:target="saveTopic" dusk="save-topic">
                <span wire:loading.remove wire:target="saveTopic">{{ __('Save topic') }}</span>
                <span wire:loading wire:target="saveTopic">{{ __('Saving…') }}</span>
            </x-button>
            <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
            @include('livewire.smart-class.elibrary.manage-remove', ['method' => 'removeTopic', 'question' => __('Remove the topic “:name”?', ['name' => $topicForm['name']])])
        </x-slot:footer>
    </x-drawer>
@elseif ($drawer === 'upload')
    {{-- Only the file picker, in the middle of the screen. Picked PDFs are
         sent to the server at once, with a progress bar in the box; Upload
         (on only once they are there) saves them with the Upload settings,
         and the list comes back. A file the server would not take says so
         in the box, never nothing at all. --}}
    @php
        $readersNow = collect([
            $uploadSettings['for_staff'] ? __('Staff') : null,
            $uploadSettings['for_parents'] ? __('Parents') : null,
            $uploadSettings['for_students'] ? __('Students') : null,
        ])->filter()->implode(', ');
    @endphp
    <div wire:key="elibrary-upload-box"
        x-data="{ state: @js(count($files) > 0 ? 'ready' : 'idle'), progress: 0, tooMany: 0 }"
        {{-- More than the limit picked: stopped before Livewire sends anything (capture runs before the input's own listener). --}}
        x-on:change.capture="if ($event.target.id === 'elibrary-files' && $event.target.files.length > {{ \App\Services\SmartClass\ElibraryManager::MAX_PER_UPLOAD }}) { tooMany = $event.target.files.length; $event.stopPropagation(); $event.target.value = ''; } else { tooMany = 0 }"
        x-on:livewire-upload-start="state = 'sending'; progress = 0"
        x-on:livewire-upload-progress="progress = Math.round($event.detail?.progress ?? 0)"
        x-on:livewire-upload-finish="state = 'ready'; progress = 100"
        x-on:livewire-upload-error="state = 'failed'"
        x-on:livewire-upload-cancel="state = 'idle'">
    <x-confirm center cancel="closeDrawer" dusk="upload-box" variant="primary"
        action="saveUpload" :confirm="__('Upload')" ready="state === 'ready'"
        :title="__('Upload PDF')"
        :body="$place">
        <div class="mt-6 flex min-w-0 flex-col gap-2">
            <label for="elibrary-files" class="t-overline text-ink-muted">{{ __('Choose PDF files') }}</label>
            <input id="elibrary-files" type="file" multiple wire:model="files" dusk="pdf-files"
                accept=".pdf,application/pdf"
                data-pdf-max-bytes="{{ $maxBytes }}"
                data-pdf-too-big="{{ __(':name is :size. A PDF can be at most :max.', ['max' => $maxLabel]) }}"
                aria-describedby="elibrary-files-help"
                class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:capitalize" />
            <p id="elibrary-files-help" class="font-mono text-sm tracking-[0.06em] text-ink-muted">
                {{ __('PDF only, up to :max each. Up to :count PDFs at once.', ['max' => $maxLabel, 'count' => \App\Services\SmartClass\ElibraryManager::MAX_PER_UPLOAD]) }}
            </p>
            <p x-show="tooMany > 0" x-cloak class="font-mono text-sm tracking-[0.06em] text-error" role="alert" dusk="upload-too-many">
                <span>{{ __('You picked') }}</span> <span x-text="tooMany"></span> <span>{{ __('PDFs.') }}</span>
                {{ __('Up to :count PDFs can go at once. Pick :count or fewer, then upload the rest in a second go.', ['count' => \App\Services\SmartClass\ElibraryManager::MAX_PER_UPLOAD]) }}
            </p>

            {{-- Sending the picked files to the server. --}}
            <div x-show="state === 'sending'" x-cloak class="flex flex-col gap-1.5" role="status" aria-live="polite" dusk="upload-progress">
                <div class="h-2 w-full overflow-hidden border border-line bg-surface-sunk">
                    <div class="h-full bg-copper transition-[width] duration-200" x-bind:style="'width: ' + progress + '%'"></div>
                </div>
                <p class="t-num text-sm text-ink-soft"><span>{{ __('Sending') }}</span> <span x-text="progress + '%'"></span></p>
            </div>
            <p x-show="state === 'ready'" x-cloak class="text-sm text-success" role="status" dusk="upload-ready">{{ __('Ready. Press Upload to save.') }}</p>
            <p x-show="state === 'failed'" x-cloak class="text-sm text-error" role="alert" dusk="upload-failed">{{ __('The file could not reach the server. Check the internet and choose it again. If it keeps failing, the server may be refusing uploads: tell the person who looks after the website.') }}</p>
            @error('files')<p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>@enderror
            @foreach (['files.*', 'titles.*'] as $bag)
                @foreach ($errors->get($bag) as $messages)
                    @foreach ($messages as $message)
                        <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                    @endforeach
                @endforeach
            @endforeach
            @error('doc.readers')<p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>@enderror
        </div>

        <div class="mt-6 flex flex-wrap items-center gap-x-3 gap-y-2 border-t border-line pt-4">
            <p class="min-w-0 flex-1 text-sm text-ink-muted" dusk="upload-settings-now">
                {{ __('For :readers', ['readers' => $readersNow]) }} · {{ $uploadSettings['is_active'] ? __('shown to readers straight away') : __('kept hidden for now') }}
            </p>
            <x-button size="sm" variant="ghost" wire:click="uploadSettings" dusk="upload-settings-from-box">{{ __('Upload settings') }}</x-button>
        </div>
    </x-confirm>
    </div>
@elseif ($drawer === 'settings')
    <x-drawer wire:key="elibrary-drawer" close="closeDrawer" :label="__('Upload settings')">
        <x-slot:header>
            <p class="t-overline text-ink-muted">{{ __('For every new PDF you upload') }}</p>
            <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Upload settings') }}</h2>
        </x-slot:header>

        <form wire:submit="saveUploadSettings" id="upload-settings-form" class="flex max-w-xl flex-col gap-8">
            <fieldset class="flex flex-col gap-3">
                <legend class="t-overline pb-2 text-ink-muted">{{ __('Who can read it') }}</legend>
                <div class="flex flex-wrap gap-x-8 gap-y-3">
                    @foreach ([['settingsForm.for_staff', __('Staff')], ['settingsForm.for_parents', __('Parents')], ['settingsForm.for_students', __('Students')]] as [$key, $label])
                        <x-form.checkbox :name="$key" wire:model="{{ $key }}" :label="$label" />
                    @endforeach
                </div>
                @error('settingsForm.readers')<p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>@enderror
            </fieldset>

            <x-form.checkbox name="settingsForm.is_active" wire:model="settingsForm.is_active" :label="__('Show to readers now')"
                :helper="__('Readers are told about new PDFs that are shown. Untick to keep new PDFs hidden until you switch them on.')" />

            <p class="text-sm text-ink-muted">{{ __('The title comes from the file name. To change a title, or add a cover photo, an author or a language, use Edit on the PDF after uploading.') }}</p>
        </form>

        <x-slot:footer>
            <x-button type="submit" form="upload-settings-form" wire:loading.attr="disabled" wire:target="saveUploadSettings" dusk="save-upload-settings">
                <span wire:loading.remove wire:target="saveUploadSettings">{{ __('Save settings') }}</span>
                <span wire:loading wire:target="saveUploadSettings">{{ __('Saving…') }}</span>
            </x-button>
            <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
        </x-slot:footer>
    </x-drawer>
@elseif ($drawer === 'edit' && $editingDoc)
    @php($isBook = $editingDoc->isBook())
    <x-drawer wire:key="elibrary-drawer" close="closeDrawer" :label="$isBook ? __('Edit flip book') : __('Edit PDF')">
        <x-slot:header>
            <p class="t-overline break-words text-ink-muted">{{ $isBook ? __('Flip book · :pages', ['pages' => trans_choice('{0}no pages|{1}1 page|[2,*]:count pages', (int) $editingDoc->page_count, ['count' => (int) $editingDoc->page_count])]) : $editingDoc->original_name }}</p>
            <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $isBook ? __('Edit flip book') : __('Edit PDF') }}</h2>
        </x-slot:header>

        <form wire:submit="saveDocument" id="edit-form" class="flex flex-col gap-8">
            <x-form.field name="doc.title" wire:model="doc.title" :label="__('Title')" required maxlength="200" dusk="doc-title" />

            @if ($editingDoc->isGeneral() || $isBook)
                <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                    <x-form.field name="doc.author" wire:model="doc.author" :label="__('Author')" :helper="__('Optional.')" maxlength="150" />
                    <x-form.field name="doc.language" wire:model="doc.language" :label="__('Language')" :helper="__('Optional. For example English or Hindi.')" maxlength="50" />
                </div>
            @endif

            <fieldset class="flex flex-col gap-3">
                <legend class="t-overline pb-2 text-ink-muted">{{ __('Who can read it') }}</legend>
                <div class="flex flex-wrap gap-x-8 gap-y-3">
                    @foreach ($readerTicks() as [$key, $label])
                        <x-form.checkbox :name="$key" wire:model="{{ $key }}" :label="$label" />
                    @endforeach
                </div>
                @error('doc.readers')<p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>@enderror
            </fieldset>

            <div class="flex min-w-0 flex-col gap-2">
                <span class="t-overline text-ink-muted">{{ __('Cover photo') }}</span>
                @if ($editingDoc->cover_path && ! $cover)
                    <div class="flex flex-wrap items-center gap-3">
                        <img src="{{ route('smartclass.elibrary.manage.cover', $editingDoc->id) }}" alt="{{ __('Cover photo now') }}" @class(['h-20 w-16 border border-line object-cover', 'opacity-40' => $removeCover])>
                        @if ($removeCover)
                            <span class="t-label text-sm text-error">{{ __('Taken off when you save') }}</span>
                            <x-button size="sm" variant="ghost" wire:click="$set('removeCover', false)">{{ __('Keep it') }}</x-button>
                        @else
                            <x-button size="sm" variant="ghost-danger" wire:click="$set('removeCover', true)">{{ __('Take off cover') }}</x-button>
                        @endif
                    </div>
                @endif
                <input type="file" wire:model="cover" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" aria-label="{{ __('Cover photo') }}"
                    class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:capitalize" />
                <p class="font-mono text-sm tracking-[0.06em] text-ink-muted">{{ $editingDoc->cover_path ? __('Choosing a photo replaces the cover above.') : __('JPG, PNG or WebP, up to 2 MB.') }}</p>
                @error('cover')<p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>@enderror
            </div>
        </form>

        <x-slot:footer>
            <x-button type="submit" form="edit-form" wire:loading.attr="disabled" wire:target="saveDocument,cover" dusk="save-doc">
                <span wire:loading.remove wire:target="saveDocument">{{ $isBook ? __('Save flip book') : __('Save PDF') }}</span>
                <span wire:loading wire:target="saveDocument">{{ __('Saving…') }}</span>
            </x-button>
            <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
        </x-slot:footer>
    </x-drawer>
@elseif ($drawer === 'replace' && $editingDoc)
    <x-drawer wire:key="elibrary-drawer" close="closeDrawer" :label="__('Replace file')">
        <x-slot:header>
            <p class="t-overline break-words text-ink-muted">{{ $editingDoc->title }}</p>
            <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Replace file') }}</h2>
        </x-slot:header>

        <form wire:submit="replaceFile" id="replace-form" class="flex flex-col gap-6">
            <p class="text-body text-ink-soft">{{ __('The title, cover and who can read it stay the same. Readers get the new file from now on. Nobody gets a message about a replaced file.') }}</p>
            <p class="t-num text-sm text-ink-muted">{{ __('File now: :name', ['name' => $editingDoc->original_name]) }} · {{ \App\Services\Chat\ChatFiles::sizeLabel($editingDoc->file_size) }}</p>
            <div class="flex min-w-0 flex-col gap-2">
                <label for="elibrary-replacement" class="t-overline text-ink-muted">{{ __('New PDF') }}</label>
                <input id="elibrary-replacement" type="file" wire:model="replacement" accept=".pdf,application/pdf" dusk="replacement"
                    data-pdf-max-bytes="{{ $maxBytes }}"
                    data-pdf-too-big="{{ __(':name is :size. A PDF can be at most :max.', ['max' => $maxLabel]) }}"
                    class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:capitalize" />
                <p class="font-mono text-sm tracking-[0.06em] text-ink-muted">{{ __('PDF only, up to :max.', ['max' => $maxLabel]) }}</p>
                <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="replacement">{{ __('Reading file…') }}</p>
                @error('replacement')<p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>@enderror
            </div>
        </form>

        <x-slot:footer>
            <x-button type="submit" form="replace-form" wire:loading.attr="disabled" wire:target="replaceFile,replacement" dusk="save-replace">
                <span wire:loading.remove wire:target="replaceFile">{{ __('Replace file') }}</span>
                <span wire:loading wire:target="replaceFile">{{ __('Uploading…') }}</span>
            </x-button>
            <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
        </x-slot:footer>
    </x-drawer>
@endif
