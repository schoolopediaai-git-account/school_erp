{{-- Inventory setup: change the settings (M19-19) - only with inventory.settings. --}}
<x-drawer wire:key="setup-drawer" close="closeDrawer" :label="__('Store settings')">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ __('Store') }}</p>
        <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Store settings') }}</h2>
    </x-slot:header>

    <form wire:submit="saveSettings" id="settings-form" class="flex flex-col gap-10">
        <x-fieldset :title="__('Damaged or lost')" :columns="2">
            <x-form.money name="settingsForm.writeoff_approval_limit" :label="__('Must be passed above')" :helper="__('A damaged or lost entry worth more than this waits to be passed. 0 means every one waits.')" wire:model="settingsForm.writeoff_approval_limit" required autofocus />
        </x-fieldset>

        <x-fieldset :title="__('Orders to a shop')" :columns="2">
            <x-form.money name="settingsForm.order_approval_limit" :label="__('Orders above this need to be passed')" :helper="__('An order worth more than this waits until someone who may pass orders says yes. 0 means every order waits.')" wire:model="settingsForm.order_approval_limit" required />
        </x-fieldset>

        <x-fieldset :title="__('Stores')" :columns="2">
            <div class="sm:col-span-2">
                <x-form.checkbox name="settingsForm.multiple_stores" :label="__('Several stores')" :helper="__('Stock kept in more than one place — the lab, the sports room. Off: one store only.')" wire:model="settingsForm.multiple_stores" />
            </div>
            <x-form.select name="settingsForm.default_store_id" :label="__('Usual store')" :options="$storeOptions" keyed :placeholder="__('None')" :helper="__('Chosen first on Stock in and Stock out.')" wire:model="settingsForm.default_store_id" />
        </x-fieldset>

        <x-fieldset :title="__('Selling to students')" :columns="1">
            <x-form.checkbox name="settingsForm.sells_to_students" :label="__('The school sells items to students')" :helper="__('Books, uniforms, stationery at the counter.')" wire:model="settingsForm.sells_to_students" />
            <x-form.checkbox name="settingsForm.allow_sale_to_fee_dues" :label="__('A sale can go on the student’s fees')" :helper="__('Off: every sale is paid on the spot.')" wire:model="settingsForm.allow_sale_to_fee_dues" />
            <x-form.checkbox name="settingsForm.sells_uniforms" :label="__('The school sells uniforms')" wire:model="settingsForm.sells_uniforms" />
            <x-form.checkbox name="settingsForm.handover_needs_full_payment" :label="__('Hand items over only when fully paid')" wire:model="settingsForm.handover_needs_full_payment" />
        </x-fieldset>

        <x-fieldset :title="__('Staff')" :columns="1">
            <x-form.checkbox name="settingsForm.staff_requests" :label="__('Staff can ask the store for items')" :helper="__('Teachers send a request; the store keeper gives it out on Stock out.')" wire:model="settingsForm.staff_requests" />
        </x-fieldset>

        <x-fieldset :title="__('Entry numbers')" :note="__('Letters each kind of entry’s, order’s and request’s number starts with. Changing them applies to the next entry; numbers already given stay as they are.')" :columns="3">
            <x-form.field name="settingsForm.receive_prefix" :label="__('Stock in')" wire:model="settingsForm.receive_prefix" required maxlength="10" />
            <x-form.field name="settingsForm.issue_prefix" :label="__('Stock out')" wire:model="settingsForm.issue_prefix" required maxlength="10" />
            <x-form.field name="settingsForm.transfer_prefix" :label="__('Move between stores')" wire:model="settingsForm.transfer_prefix" required maxlength="10" />
            <x-form.field name="settingsForm.opening_prefix" :label="__('Starting stock')" wire:model="settingsForm.opening_prefix" required maxlength="10" />
            <x-form.field name="settingsForm.reversal_prefix" :label="__('Correction')" wire:model="settingsForm.reversal_prefix" required maxlength="10" />
            <x-form.field name="settingsForm.sale_prefix" :label="__('Sale to a student')" wire:model="settingsForm.sale_prefix" required maxlength="10" />
            <x-form.field name="settingsForm.return_prefix" :label="__('Return')" wire:model="settingsForm.return_prefix" required maxlength="10" />
            <x-form.field name="settingsForm.writeoff_prefix" :label="__('Damaged or lost')" wire:model="settingsForm.writeoff_prefix" required maxlength="10" />
            <x-form.field name="settingsForm.adjustment_prefix" :label="__('Count difference')" wire:model="settingsForm.adjustment_prefix" required maxlength="10" />
            <x-form.field name="settingsForm.handover_prefix" :label="__('Handed over (paid through fees)')" wire:model="settingsForm.handover_prefix" required maxlength="10" />
            <x-form.field name="settingsForm.order_prefix" :label="__('Order to a shop')" wire:model="settingsForm.order_prefix" required maxlength="10" />
            <x-form.field name="settingsForm.request_prefix" :label="__('Ask for items')" wire:model="settingsForm.request_prefix" required maxlength="10" />
        </x-fieldset>
    </form>

    <x-slot:footer>
        <x-button type="submit" form="settings-form" wire:loading.attr="disabled" wire:target="saveSettings" dusk="save-settings">
            <span wire:loading.remove wire:target="saveSettings">{{ __('Save settings') }}</span>
            <span wire:loading wire:target="saveSettings">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
    </x-slot:footer>
</x-drawer>
