<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Chat settings')"
        :subtitle="__('Rules for staff chat: how big a file can be, which files can be sent, how many people a group can have, and how long a message can be changed or deleted.')"
    />

    <x-card tone="raised" :lift="false" accent="copper">
        <form wire:submit="save" class="flex flex-col gap-10">
            <x-fieldset :title="__('Files')" :columns="2">
                <x-form.field
                    name="max_file_mb"
                    type="number"
                    min="1"
                    max="{{ \App\Services\Chat\ChatSettingsService::MAX_FILE_MB }}"
                    inputmode="numeric"
                    :label="__('Biggest file (MB)')"
                    :helper="$serverLimit
                        ? __('This server takes files up to :size. A bigger file is refused, whatever is set here.', ['size' => $serverLimit])
                        : __('This server sets no upload limit of its own.')"
                    required
                    wire:model.live.debounce.400ms="max_file_mb"
                />

                @if ($aboveServer)
                    <div class="col-span-full border-l-[3px] border-l-warning bg-warning-fill px-4 py-3" role="status">
                        <p class="t-overline text-warning">{{ __('Above the server limit') }}</p>
                        <p class="mt-1 text-body text-warning">{{ __('Files bigger than :size will still be refused. Ask whoever runs the server to raise upload_max_filesize and post_max_size.', ['size' => $serverLimit]) }}</p>
                    </div>
                @endif
            </x-fieldset>

            <x-fieldset :title="__('Files that can be sent')" :note="__('Tick each kind of file staff may send. With none ticked, only text can be sent.')" :columns="3">
                @forelse ($fileTypes as $code => $label)
                    <label wire:key="chat-type-{{ $code }}" class="flex items-center gap-3 text-body text-ink">
                        <input type="checkbox" value="{{ $code }}" wire:model="allowed_file_types" class="h-4 w-4 accent-copper">
                        <span>{{ $label }}</span>
                    </label>
                @empty
                    <p class="col-span-full text-sm text-ink-muted">{{ __('No file types on the list yet.') }}</p>
                @endforelse
                @error('allowed_file_types')
                    <p class="col-span-full font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                @enderror
                @error('allowed_file_types.*')
                    <p class="col-span-full font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                @enderror
                <p class="col-span-full text-sm leading-6 text-ink-muted">
                    {{ __('Program files are never sent, whatever is ticked:') }}
                    <span class="font-mono">{{ collect($blocked)->map(fn ($ext) => '.'.$ext)->implode(' ') }}</span>
                </p>
            </x-fieldset>

            <x-fieldset :title="__('Groups')" :columns="2">
                <x-form.field
                    name="max_group_members"
                    type="number"
                    min="{{ \App\Services\Chat\ChatSettingsService::MIN_GROUP_MEMBERS }}"
                    max="{{ \App\Services\Chat\ChatSettingsService::MAX_GROUP_MEMBERS }}"
                    inputmode="numeric"
                    :label="__('Most people in a group')"
                    required
                    wire:model="max_group_members"
                />
            </x-fieldset>

            <x-fieldset :title="__('Changing messages')" :note="__('How long after sending a message staff can still change it. The old text and deleted messages are always kept in the chat log.')" :columns="2">
                <x-form.field
                    name="edit_minutes"
                    type="number"
                    min="0"
                    max="{{ \App\Services\Chat\ChatSettingsService::MAX_WINDOW_MINUTES }}"
                    inputmode="numeric"
                    :label="__('Edit a message for (minutes)')"
                    :helper="__('0 = not allowed')"
                    required
                    wire:model="edit_minutes"
                />
                <x-form.field
                    name="delete_minutes"
                    type="number"
                    min="0"
                    max="{{ \App\Services\Chat\ChatSettingsService::MAX_WINDOW_MINUTES }}"
                    inputmode="numeric"
                    :label="__('Delete for everyone for (minutes)')"
                    :helper="__('0 = not allowed')"
                    required
                    wire:model="delete_minutes"
                />
            </x-fieldset>

            <div>
                <x-button type="submit" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ __('Save settings') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
            </div>
        </form>
    </x-card>
</div>
