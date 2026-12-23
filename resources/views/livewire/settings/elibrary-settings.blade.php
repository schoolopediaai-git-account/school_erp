<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('E-library settings')"
        :subtitle="__('How big an E-library PDF or flip book can be, and whether readers can download or print a PDF.')"
    />

    <x-card tone="raised" :lift="false" accent="copper">
        <form wire:submit="save" class="flex flex-col gap-10">
            <x-fieldset :title="__('Uploading PDFs')" :columns="2">
                <x-form.field
                    name="max_upload_mb"
                    type="number"
                    min="1"
                    max="{{ $highest }}"
                    inputmode="numeric"
                    :label="__('Biggest PDF (MB)')"
                    :helper="$serverLimit
                        ? __('This website takes files up to :size. The most you can set here is :max MB.', ['size' => $serverLimit, 'max' => $highest])
                        : __('This website has no file size limit of its own. The most you can set is :max MB.', ['max' => $highest])"
                    required
                    dusk="max-upload-mb"
                    wire:model="max_upload_mb"
                />
            </x-fieldset>

            <x-fieldset :title="__('Uploading flip book zips')" :columns="2">
                <x-form.field
                    name="max_book_page_kb"
                    type="number"
                    min="{{ $minPageKb }}"
                    max="{{ $maxPageKb }}"
                    inputmode="numeric"
                    :label="__('Biggest flip book page (KB)')"
                    :helper="__('Each page picture in a flip book zip can be at most this big. 1024 KB is 1 MB. You can set :min to :max KB.', ['min' => $minPageKb, 'max' => $maxPageKb])"
                    required
                    dusk="max-book-page-kb"
                    wire:model="max_book_page_kb"
                />
                <x-form.field
                    name="max_book_pages"
                    type="number"
                    min="1"
                    max="{{ $maxPages }}"
                    inputmode="numeric"
                    :label="__('Most pages in a flip book')"
                    :helper="__('A flip book zip with more pages than this is not taken. You can set 1 to :max pages.', ['max' => $maxPages])"
                    required
                    dusk="max-book-pages"
                    wire:model="max_book_pages"
                />
            </x-fieldset>

            <x-fieldset :title="__('Reading PDFs')" :columns="1">
                <x-form.checkbox
                    name="allow_download"
                    wire:model="allow_download"
                    dusk="allow-download"
                    :label="__('Readers can download and print PDFs')"
                    :helper="__('When this is off, the Download and Print buttons are hidden. A person who knows how can still save a PDF that is on their screen.')"
                />
            </x-fieldset>

            <div>
                <x-button type="submit" wire:loading.attr="disabled" wire:target="save" dusk="save-elibrary-settings">
                    <span wire:loading.remove wire:target="save">{{ __('Save settings') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
            </div>
        </form>
    </x-card>
</div>
