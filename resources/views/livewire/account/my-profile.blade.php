<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('My profile')"
        :subtitle="__('Your own name, mobile number, photo and password. Only you can change them here.')"
    />

    {{-- A login the office made with "change the password on first sign-in". --}}
    @if ($details['must_change_password'])
        <div class="border-l-[3px] border-l-warning bg-warning-fill px-6 py-4" role="status" data-must-change-password>
            <p class="t-overline text-warning">{{ __('Please change your password') }}</p>
            <p class="mt-2 text-body leading-6 text-ink-soft">{{ __('The school office gave you this password. Choose your own below, so only you know it.') }}</p>
        </div>
    @endif

    <div class="grid grid-cols-1 gap-8 lg:grid-cols-2 lg:items-start">
        <div class="flex min-w-0 flex-col gap-8">
            {{-- Photo: what is there now, and - once a file is chosen - what it
                 will look like, before anything is saved. --}}
            <x-card :lift="false" :title="__('Photo')" tone="raised" accent="copper" dusk="profile-photo">
                <div class="flex flex-col gap-6 sm:flex-row sm:items-start">
                    <div class="flex shrink-0 gap-5">
                        <div class="flex flex-col items-center gap-2">
                            <span class="t-overline text-ink-muted">{{ $photo ? __('Now') : __('Your photo') }}</span>
                            <span class="grid h-28 w-28 place-items-center overflow-hidden border border-line bg-surface-sunk" style="border-radius: var(--radius-avatar);">
                                @if ($photoUrl)
                                    <img src="{{ $photoUrl }}" alt="{{ $details['name'] }}" class="h-full w-full object-cover" data-person-photo>
                                @else
                                    <span class="t-title text-4xl text-ink-muted" aria-hidden="true">{{ str($details['name'] ?: '?')->substr(0, 1)->upper() }}</span>
                                    <span class="sr-only">{{ __('No photo yet') }}</span>
                                @endif
                            </span>
                        </div>

                        @if ($photo?->isPreviewable())
                            <div class="flex flex-col items-center gap-2">
                                <span class="t-overline text-copper-text">{{ __('New') }}</span>
                                <span class="grid h-28 w-28 place-items-center overflow-hidden border border-copper bg-surface-sunk" style="border-radius: var(--radius-avatar);">
                                    <img src="{{ $photo->temporaryUrl() }}" alt="{{ __('The photo you chose') }}" class="h-full w-full object-cover">
                                </span>
                            </div>
                        @endif
                    </div>

                    <div class="flex min-w-0 flex-col gap-4">
                        <label for="profile-photo-input" class="t-overline text-ink-muted">{{ $photoUrl ? __('Choose a new photo') : __('Choose a photo') }}</label>
                        <input
                            id="profile-photo-input"
                            type="file"
                            wire:model="photo"
                            accept=".jpg,.jpeg,.png,.webp"
                            class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:capitalize"
                            dusk="profile-photo-input"
                        />

                        <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="photo">{{ __('Reading the file…') }}</p>

                        @error('photo')
                            <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                        @else
                            <p class="max-w-md text-sm leading-6 text-ink-muted">{{ __('A clear photo of your face. JPG, PNG or WebP, smaller than 4 MB. It shows as a circle, so keep your face in the middle.') }}</p>
                        @enderror

                        <div class="flex flex-wrap gap-3">
                            @if ($photo && ! $errors->has('photo'))
                                <x-button size="sm" wire:click="savePhoto" wire:loading.attr="disabled" wire:target="savePhoto" dusk="profile-photo-save">
                                    <span wire:loading.remove wire:target="savePhoto">{{ __('Save photo') }}</span>
                                    <span wire:loading wire:target="savePhoto">{{ __('Saving…') }}</span>
                                </x-button>
                                <x-button variant="ghost" size="sm" wire:click="discardPhoto">{{ __('Cancel') }}</x-button>
                            @elseif ($photo)
                                <x-button variant="ghost" size="sm" wire:click="discardPhoto">{{ __('Cancel') }}</x-button>
                            @elseif ($photoUrl)
                                <x-button variant="ghost-danger" size="sm" wire:click="$set('confirmingPhotoRemoval', true)" dusk="profile-photo-remove">{{ __('Remove photo') }}</x-button>
                            @endif
                        </div>
                    </div>
                </div>
            </x-card>

            <x-card :lift="false" :title="__('Your details')" tone="raised" accent="amber" dusk="profile-details">
                <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">
                    @switch($details['kind'])
                        @case(\App\Services\AccountProfileService::KIND_STAFF)
                            {{ __('These are saved on your staff record, so the school office sees the same.') }}
                            @break
                        @case(\App\Services\AccountProfileService::KIND_PARENT)
                            {{ __('These are saved on your parent record, so the school sees them for all your children.') }}
                            @break
                        @default
                            {{ __('These are saved on your login.') }}
                    @endswitch
                </p>

                <form wire:submit="save" class="flex flex-col gap-7">
                    <div class="grid grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-2">
                        @if ($details['kind'] === \App\Services\AccountProfileService::KIND_STAFF)
                            <x-form.field name="form.first_name" :label="__('First name')" required autocomplete="given-name" wire:model="form.first_name" />
                            <x-form.field name="form.middle_name" :label="__('Middle name')" autocomplete="additional-name" wire:model="form.middle_name" />
                            <x-form.field name="form.last_name" :label="__('Last name')" required autocomplete="family-name" wire:model="form.last_name" />
                        @else
                            <div class="sm:col-span-2">
                                <x-form.field name="form.name" :label="__('Name')" required autocomplete="name" wire:model="form.name" />
                            </div>
                        @endif

                        <x-form.phone
                            name="form.mobile"
                            :label="__('Mobile number')"
                            :required="$details['kind'] !== \App\Services\AccountProfileService::KIND_ACCOUNT"
                            :helper="__('10 digits, without +91')"
                            wire:model="form.mobile"
                        />
                    </div>

                    {{-- Shown, not changed: the sign-in email and the role are the office's. --}}
                    <dl class="grid grid-cols-1 gap-x-8 gap-y-5 border-t border-line-soft pt-6 sm:grid-cols-2">
                        <div class="flex min-w-0 flex-col gap-1">
                            <dt class="t-overline text-ink-muted">{{ __('Email (for signing in)') }}</dt>
                            <dd class="text-body break-all text-ink">{{ $details['email'] }}</dd>
                        </div>
                        <div class="flex min-w-0 flex-col gap-1">
                            <dt class="t-overline text-ink-muted">{{ __('Role') }}</dt>
                            <dd class="text-body text-ink">
                                {{ $details['role_name'] ?? __('No role') }}@if ($details['relationship']) · {{ $details['relationship'] }}@endif
                            </dd>
                        </div>
                        <p class="text-sm leading-6 text-ink-muted sm:col-span-2">{{ __('To change the email you sign in with, ask the school admin.') }}</p>
                    </dl>

                    <div class="flex flex-col sm:flex-row sm:justify-end">
                        <x-button type="submit" wire:loading.attr="disabled" wire:target="save" dusk="profile-save">
                            <span wire:loading.remove wire:target="save">{{ __('Save details') }}</span>
                            <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                        </x-button>
                    </div>
                </form>
            </x-card>
        </div>

        <x-card :lift="false" :title="__('Change password')" tone="raised" accent="stone" dusk="profile-password">
            <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">{{ __('After you change it, you stay signed in here. Every other computer and phone using your login is signed out, and must sign in with the new password.') }}</p>

            <form wire:submit="changePassword" class="flex flex-col gap-7">
                <x-form.field name="passwords.current_password" type="password" :label="__('Current password')" required autocomplete="current-password" wire:model="passwords.current_password" />
                <x-form.field name="passwords.password" type="password" :label="__('New password')" required autocomplete="new-password" :helper="__('At least 8 characters, with a letter and a number')" wire:model="passwords.password" />
                <x-form.field name="passwords.password_confirmation" type="password" :label="__('New password again')" required autocomplete="new-password" wire:model="passwords.password_confirmation" />

                <div class="flex flex-col sm:flex-row sm:justify-end">
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="changePassword" dusk="profile-password-save">
                        <span wire:loading.remove wire:target="changePassword">{{ __('Change password') }}</span>
                        <span wire:loading wire:target="changePassword">{{ __('Changing…') }}</span>
                    </x-button>
                </div>
            </form>
        </x-card>
    </div>

    @if ($confirmingPhotoRemoval)
        <x-confirm
            :title="__('Remove your photo?')"
            :body="__('Your photo will no longer show in the top bar or on your record. The first letter of your name shows instead. You can add a photo again at any time.')"
            :confirm="__('Remove photo')"
            action="removePhoto"
            cancel="$set('confirmingPhotoRemoval', false)"
        />
    @endif
</div>
