{{--
 | Settings -> School details -> Gallery files (App\Livewire\Settings\
 | MediaServer): the biggest photo and video, and where new ones are kept -
 | this server, Cloudflare R2 or Cloudinary. Super admin only.
--}}
<div>
    <x-card :lift="false" :title="__('Gallery files')" tone="raised" accent="stone" dusk="media-server">
        <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">{{ __('How big a Gallery photo or video may be, and where new ones are kept. Files already in the Gallery stay where they are.') }}</p>

        <div class="grid grid-cols-1 items-start gap-x-8 gap-y-6 sm:grid-cols-2 lg:grid-cols-12">
            <div class="lg:col-span-3">
                <x-form.field name="form.photo_max_mb" type="number" min="1" max="{{ $photoLimit }}" :label="__('Biggest photo (MB)')" :helper="__('1 to :max', ['max' => $photoLimit])" wire:model="form.photo_max_mb" dusk="media-photo-mb" />
            </div>
            <div class="lg:col-span-3">
                <x-form.field name="form.video_max_mb" type="number" min="1" max="{{ $videoLimit }}" :label="__('Biggest video (MB)')" :helper="__('1 to :max', ['max' => $videoLimit])" wire:model="form.video_max_mb" dusk="media-video-mb" />
            </div>
            <div class="sm:col-span-2 lg:col-span-6">
                <x-form.select name="form.provider" :label="__('Keep new files on')" :options="$providers" :keyed="true" required wire:model.live="form.provider" dusk="media-provider" />
            </div>
        </div>

        @if ($chosen === 'r2')
            <div class="mt-8 grid grid-cols-1 items-start gap-x-8 gap-y-6 border-t border-line-soft pt-6 sm:grid-cols-2" wire:key="media-r2" dusk="media-r2">
                <x-form.field name="form.r2_account_id" :label="__('Account ID')" autocomplete="off" required wire:model="form.r2_account_id" />
                <x-form.field name="form.r2_bucket" :label="__('Bucket name')" autocomplete="off" required wire:model="form.r2_bucket" />
                <x-form.field name="form.r2_access_key_id" :label="__('Access Key ID')" autocomplete="off" required wire:model="form.r2_access_key_id" />
                <x-form.field name="form.r2_secret" type="password" :label="__('Secret Access Key')" autocomplete="new-password" :required="! $hasSecret['r2']" :helper="$hasSecret['r2'] ? __('Saved. Type only to change it.') : null" wire:model="form.r2_secret" />
                <div class="sm:col-span-2">
                    <x-form.field name="form.r2_public_url" type="url" :label="__('Public address')" placeholder="https://pub-….r2.dev" :helper="__('The bucket’s public address, or your own domain connected to it.')" required wire:model="form.r2_public_url" />
                </div>
                <p class="text-sm leading-6 text-ink-muted sm:col-span-2">{{ __('In Cloudflare: open R2, make a bucket, turn on public access in its Settings, then make an API token with “Object Read & Write”. Cloudflare shows the two keys once.') }}</p>
            </div>
        @elseif ($chosen === 'cloudinary')
            <div class="mt-8 grid grid-cols-1 items-start gap-x-8 gap-y-6 border-t border-line-soft pt-6 sm:grid-cols-2 lg:grid-cols-3" wire:key="media-cloudinary" dusk="media-cloudinary">
                <x-form.field name="form.cloudinary_cloud_name" :label="__('Cloud name')" autocomplete="off" required wire:model="form.cloudinary_cloud_name" />
                <x-form.field name="form.cloudinary_api_key" :label="__('API key')" autocomplete="off" required wire:model="form.cloudinary_api_key" />
                <x-form.field name="form.cloudinary_secret" type="password" :label="__('API secret')" autocomplete="new-password" :required="! $hasSecret['cloudinary']" :helper="$hasSecret['cloudinary'] ? __('Saved. Type only to change it.') : null" wire:model="form.cloudinary_secret" />
                <p class="text-sm leading-6 text-ink-muted sm:col-span-2 lg:col-span-3">{{ __('In Cloudinary: open Settings, then API Keys. The cloud name is shown on the same page.') }}</p>
            </div>
        @endif

        @error('server')
            <p class="mt-6 border border-error bg-error-fill px-4 py-3 text-sm text-error" role="alert" dusk="media-server-error">{{ $message }} {{ __('Nothing was saved.') }}</p>
        @enderror

        <div class="mt-6 border-t border-line-soft pt-6">
            <x-button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save" dusk="media-server-save">
                <span wire:loading.remove wire:target="save">{{ $chosen === 'local' ? __('Save') : __('Check and save') }}</span>
                <span wire:loading wire:target="save">{{ __('Checking…') }}</span>
            </x-button>
        </div>
    </x-card>
</div>
