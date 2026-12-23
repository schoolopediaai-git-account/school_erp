{{--
 | Returns - Wapas aaya (§5.4, M19-27). Three choices at the top, one per
 | source; each opens its own form in a drawer. Today's returns underneath.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Returns')"
        :subtitle="__('Things coming back to the store - from staff or a department, from a student - and things going back to the shop.')"
    />

    {{-- The three sources, as three big buttons: the first thing to decide. --}}
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3" role="group" aria-label="{{ __('Where is it coming back from?') }}">
        <x-button variant="ghost" :block="true" :active="$source === 'staff'" wire:click="choose('staff')" dusk="returns-from-staff">
            {{ __('From staff / department') }}
        </x-button>
        <x-button variant="ghost" :block="true" :active="$source === 'student'" wire:click="choose('student')" dusk="returns-from-student">
            {{ __('From a student') }}
        </x-button>
        <x-button variant="ghost" :block="true" :active="$source === 'vendor'" wire:click="choose('vendor')" dusk="returns-to-vendor">
            {{ __('Back to the shop') }}
        </x-button>
    </div>

    <div wire:loading.delay wire:target="choose" class="t-overline text-ink-muted">{{ __('Loading…') }}</div>

    @if ($source === 'staff')
        @include('livewire.inventory.returns.still-out')
    @elseif ($source === 'student')
        @include('livewire.inventory.returns.student-picker')
    @else
        @include('livewire.inventory.returns.vendor-intro')
    @endif

    @include('livewire.inventory.returns.today')

    @if ($showTakeBack)
        @include('livewire.inventory.returns.take-back')
    @endif

    @if ($student)
        @include('livewire.inventory.returns.student')
    @endif

    @if ($showVendor)
        @include('livewire.inventory.returns.vendor')
    @endif

    @if ($losingLoan)
        @include('livewire.inventory.returns.lost')
    @endif
</div>
