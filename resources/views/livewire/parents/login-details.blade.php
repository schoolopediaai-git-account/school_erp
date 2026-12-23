{{-- A parent's email, on their Login access page. The role is always the parent role. --}}
<x-card :title="__('Sign-in details')" tone="raised" :lift="false" data-guide="sign-in-details">
    <form wire:submit="save" class="flex flex-col gap-6">
        <x-form.field name="form.email" type="email" :label="__('Email')" required autocomplete="off" wire:model="form.email" />
        <p class="text-sm leading-5 text-ink-muted">{{ __('Role: :role. What it can open is set on Settings → Permissions.', ['role' => $user->role?->name ?? __('Parent')]) }}</p>

        <div>
            <x-button type="submit" wire:loading.attr="disabled" wire:target="save">{{ __('Save changes') }}</x-button>
        </div>
    </form>
</x-card>
