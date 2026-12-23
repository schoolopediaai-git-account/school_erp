{{--
 | Sell to a student (Becha, §5.3) - M19-26.
 |
 | One big button opens the drawer: the student (Class, then Section, then
 | the name - or the name typed), a set or items one by one, how it is paid,
 | Save. The page body lists today's sales, each paid-now one with its
 | receipt. When inventory settings switch selling off, a note says so and
 | there is no button.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Sell to a student')"
        :subtitle="__('Uniforms, books and stationery sold at the counter — paid now, or added to the student’s fees.')"
    >
        @if ($settings->sells_to_students)
            <x-slot:actions>
                <x-button wire:click="start" wire:loading.attr="disabled" wire:target="start" dusk="sale-start">{{ __('Sell (Becha)') }}</x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    @unless ($settings->sells_to_students)
        <div class="flex flex-col gap-2 border-l-[3px] border-l-line bg-surface-tint px-5 py-4" role="note" dusk="sale-off">
            <p class="t-overline text-ink-muted">{{ __('Selling is switched off') }}</p>
            <p class="text-body leading-6 text-ink-soft">
                @can('inventory.settings')
                    {{ __('This school does not sell items to students. To start, switch on “The school sells items to students” on Store setup → Settings.') }}
                @else
                    {{ __('This school does not sell items to students. If it should, ask the admin to switch it on in store settings.') }}
                @endcan
            </p>
        </div>
    @endunless

    @if ($savedId)
        @include('livewire.inventory.sale.saved')
    @endif

    @include('livewire.inventory.sale.today')

    @if ($showForm)
        <x-drawer wire:key="sale-drawer" close="close" :label="__('Sell to a student')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Sell to a student') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $card ? $card['name'] : __('Who is buying?') }}</h2>
            </x-slot:header>

            @include('livewire.inventory.sale.form')

            <x-slot:footer>
                <x-button type="submit" form="sale-form" wire:loading.attr="disabled" wire:target="save" dusk="sale-save">
                    <span wire:loading.remove wire:target="save">
                        {{ $lines === [] ? __('Save') : __('Save · :total', ['total' => \App\Support\Fees\Money::rupees((float) $this->stockLinesTotal())]) }}
                    </span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
