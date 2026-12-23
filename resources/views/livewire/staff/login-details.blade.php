{{-- A member of staff's email and role, on their Login access page. --}}
<x-card :title="__('Sign-in details')" tone="raised" :lift="false" data-guide="sign-in-details">
    <form wire:submit="save" class="flex flex-col gap-6">
        <x-form.field name="form.email" type="email" :label="__('Email')" required autocomplete="off" wire:model="form.email" />
        <x-form.select name="form.role_id" :label="__('Role')" :options="$roles" :keyed="true" required
            :helper="$isSelf ? __('This is your own login. Changing your role can take this page away from you.') : __('Decides what they can see and do. The staff record takes the same role.')"
            wire:model="form.role_id" />

        <div>
            <x-button type="submit" wire:loading.attr="disabled" wire:target="save">{{ __('Save changes') }}</x-button>
        </div>
    </form>
</x-card>

{{-- Which accounts companies' books they may open (multi-company plan §5.6):
     only while the school has more than one, and only for whoever sets
     companies up (accounts.companies). Admin and super admin see them all. --}}
@if ($accountCompanies !== null)
    <x-card :title="__('Accounts companies')" tone="raised" accent="copper" :lift="false" dusk="account-companies">
        @if ($accountCompaniesAll)
            <p class="text-body leading-6 text-ink-soft">{{ __('All companies. Admin and super admin always see the books of every company.') }}</p>
        @else
            <form wire:submit="saveCompanies" class="flex flex-col gap-5">
                <p class="text-sm leading-6 text-ink-muted">{{ __('Tick the companies whose books they may open in Accounts. None ticked: Accounts shows them nothing.') }}</p>
                <div class="flex flex-col gap-3">
                    @foreach ($accountCompanies as $id => $name)
                        <label wire:key="co-{{ $id }}" class="flex items-start gap-3 text-body leading-6 text-ink">
                            <input type="checkbox" value="{{ $id }}" wire:model="companyIds" class="mt-1 h-4 w-4 shrink-0 accent-copper" dusk="company-tick-{{ $id }}" />
                            <span>{{ $name }}</span>
                        </label>
                    @endforeach
                </div>
                @error('companyIds') <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p> @enderror
                <div>
                    <x-button type="submit" variant="ghost" wire:loading.attr="disabled" wire:target="saveCompanies" dusk="save-companies">{{ __('Save companies') }}</x-button>
                </div>
            </form>
        @endif
    </x-card>
@endif
