<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Staff attendance reports')"
        :subtitle="__('Read-only. The staff by the month, and the whole year month by month. Marking happens on the staff attendance screen.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" wire:click="export">{{ __('Export to Excel') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    @include('livewire.reports.partials.report-tabs')

    @if ($report === 'year')
        @include('livewire.reports.partials.year-report', ['isStaff' => true])
    @else
        @include('livewire.reports.partials.month-controls', ['isStaff' => true])
        @include('livewire.reports.partials.month-body', ['isStaff' => true])
    @endif
</div>
