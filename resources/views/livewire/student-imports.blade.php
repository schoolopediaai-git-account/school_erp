<div class="flex flex-col gap-10" @if ($running) wire:poll.3s="tick" @endif>
    <x-busy-overlay
        :background="$background"
        :upload="__('Uploading the file…')"
        :targets="[
            'import' => __('Reading the sheet and starting the import…'),
            'template' => __('Making the file to download…'),
            'rebuildChanges' => __('Building the change list…'),
        ]"
    />

    <x-page-header
        :title="__('Import students')"
        :subtitle="__('Add new students and change old ones, all from one Excel sheet.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" size="sm" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" href="{{ route('students.index') }}" wire:navigate data-guide="back">{{ __('Back to students') }}</x-button>
            <x-button variant="ghost" wire:click="template" wire:loading.attr="disabled" wire:target="template" data-guide="template">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                {{ __('Download an empty sheet') }}
            </x-button>
            <x-button variant="ghost" href="{{ route('imports.changes', ['register' => 'students']) }}" wire:navigate>{{ __('See all changes') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- Hidden: the balloons are teleported to <body>; this only keeps the
         wrapper out of the page's gap. --}}
    <div hidden><x-guide id="students-import" :steps="$guide" /></div>

    <x-card tone="raised" accent="copper" :lift="false">
        <div class="grid gap-8 lg:grid-cols-2 lg:gap-10">
            {{-- How the sheet is read, before anybody uploads one. --}}
            <div class="flex min-w-0 flex-col gap-4" data-guide="how-it-works">
                <h2 class="t-title text-xl">{{ __('How it works') }}</h2>
                <ul class="flex flex-col gap-3 text-body leading-6 text-ink-soft">
                    <li class="border-l-[3px] border-l-copper pl-4">{{ __('Start from the Students export. Keep the same column names; the order does not matter. Other columns are skipped.') }}</li>
                    <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('Empty cells are fine. No column must be filled, and an empty cell never wipes out what is already saved.') }}</li>
                    <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('Class, section, gender, category, state, Parent ID and other list values must match the list, by name or code. A row that does not match is skipped, and comes back in a "Not imported" file with the reason.') }}</li>
                    <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('If the admission number is already in the school, that student is updated. A new number adds a new student with that number. If the number is empty, the student is looked for by name (and date of birth, gender and father\'s name): if exactly one matches, they are updated; if nobody matches, a new student is added with the next number; if more than one matches, the row is left out and asks you to fill in the admission number.') }}</li>
                    <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('Write dates as dd/mm/yyyy. Write Yes or No for RTE, CWSN and the other tick boxes. Aadhaar and brothers and sisters are not imported.') }}</li>
                </ul>
            </div>

            {{-- Wrapped only to give the guide something to point at: the
                 partial is shared with Staff -> Import. --}}
            <div class="min-w-0" data-guide="upload">
                @include('livewire.partials.sheet-import-upload', [
                    'denied' => __('Import adds and changes students, so you need both Add and Edit on the Students page. Ask the admin to turn them on in Settings → Permissions.'),
                ])
            </div>
        </div>
    </x-card>

    <div data-guide="imports">
        @include('livewire.partials.sheet-import-list', [
            'rejectsRoute' => 'students.import.rejects',
            'empty' => __('Export the students, fill in or correct the sheet, and upload it here.'),
        ])
    </div>
</div>
