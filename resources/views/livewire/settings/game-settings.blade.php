<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Games settings')"
        :subtitle="__('How big a game zip can be when a teacher uploads it on Manage Games.')"
    />

    <x-card tone="raised" :lift="false" accent="copper">
        <form wire:submit="save" class="flex flex-col gap-10">
            <x-fieldset :title="__('Uploading games')" :columns="2">
                <x-form.field
                    name="max_game_mb"
                    type="number"
                    min="{{ $minGameMb }}"
                    max="{{ $highest }}"
                    inputmode="numeric"
                    :label="__('Biggest game file (MB)')"
                    :helper="$serverLimit
                        ? __('A game zip can be at most this big. This website takes files up to :size, so you can set :min to :max MB.', ['size' => $serverLimit, 'min' => $minGameMb, 'max' => $highest])
                        : __('A game zip can be at most this big. You can set :min to :max MB.', ['min' => $minGameMb, 'max' => $highest])"
                    required
                    dusk="max-game-mb"
                    wire:model="max_game_mb"
                />
            </x-fieldset>

            <div>
                <x-button type="submit" wire:loading.attr="disabled" wire:target="save" dusk="save-game-settings">
                    <span wire:loading.remove wire:target="save">{{ __('Save settings') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
            </div>
        </form>
    </x-card>
</div>
