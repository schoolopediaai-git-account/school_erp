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
        :title="__('Import staff')"
        :subtitle="__('Bring staff onto the directory from an Excel sheet - new appointments and changes to people already here, in one go.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" href="{{ route('staff.index') }}" wire:navigate data-guide="back">{{ __('Back to staff') }}</x-button>
            <x-button variant="ghost" wire:click="template" wire:loading.attr="disabled" wire:target="template" data-guide="template">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                {{ __('Download a blank template') }}
            </x-button>
            <x-button variant="ghost" href="{{ route('imports.changes', ['register' => 'staff']) }}" wire:navigate>{{ __('See all changes') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="staff-import" :steps="$guide" />

    <x-card tone="raised" accent="copper" :lift="false">
        <div class="grid gap-8 lg:grid-cols-2 lg:gap-10">
            {{-- How the sheet is read, before anybody uploads one. --}}
            <div class="flex min-w-0 flex-col gap-4" data-guide="how-it-works">
                <h2 class="t-title text-xl">{{ __('How it works') }}</h2>
                <ul class="flex flex-col gap-3 text-body leading-6 text-ink-soft">
                    <li class="border-l-[3px] border-l-copper pl-4">{{ __('Use the Staff export as the template - the same columns, in any order. Columns it does not have are ignored.') }}</li>
                    <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('Blank cells are fine. Nothing is required; a blank never clears what a person already has.') }}</li>
                    <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('Values from a list - designation, department, status, gender, state, role in the system and the rest - must be on that list, by name or code; Reports to takes an employee code. A row with a value that is not found is left out, and comes back in a "Not imported" file with the reason.') }}</li>
                    <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('An employee code already on the staff list updates that person. A new code adds a new person with that code. If the code is empty, the person is looked for by name (and date of birth and father\'s name): if exactly one matches, they are updated; if nobody matches, a new person is added with the next code; if more than one matches, the row is left out and asks you to fill in the employee code.') }}</li>
                    <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('Dates as dd/mm/yyyy. Yes or No for Teaching staff, CWSN and TET. Not read back: Aadhaar, PAN and the bank account number (masked in the export), the subjects on the timetable, and the login email and role.') }}</li>
                    <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('Each new person gets a login by themselves: they sign in with the Email on their row and the password :password, and must choose a new password the first time. A new person with no email, or no role in the system, gets no login yet - you can make it later on Staff logins.', ['password' => \App\Support\Auth\DefaultPassword::value()]) }}</li>
                </ul>
            </div>

            <div class="min-w-0" data-guide="upload">
                @include('livewire.partials.sheet-import-upload', [
                    'denied' => __('Importing adds and changes staff, so it needs Add and Edit on the Staff directory. Ask the admin to give them on Settings → Permissions.'),
                ])
            </div>
        </div>
    </x-card>

    <div data-guide="imports">
        @include('livewire.partials.sheet-import-list', [
            'rejectsRoute' => 'staff.import.rejects',
            'empty' => __('Export the staff, fill in or correct the sheet, and upload it here.'),
        ])
    </div>
</div>
