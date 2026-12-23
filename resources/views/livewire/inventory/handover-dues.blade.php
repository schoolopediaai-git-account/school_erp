{{--
 | Still to give (Dena baaki, §5.9) - M19-35.
 |
 | Tiles (students waiting, items waiting, flagged), the filters - Class and
 | Section as two dropdowns - and one block per student: what is still owed
 | of each item, the receipt that paid for it, flags in amber. "Give" opens
 | the drawer (handover-dues/give); "Cancel" asks a reason in the app's own
 | dialog (handover-dues/cancel). No money anywhere: the kit is paid in fees.
--}}
@php
    use App\Services\Inventory\StockListService;

    $qty = fn ($v) => StockListService::qty($v);
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Still to give')"
        :subtitle="__('Sets paid for through fees and not yet handed over. Give part now and the rest stays on the list.')"
    >
        <x-slot:actions>
            @can('inventory.view')
                <x-button variant="ghost" :href="route('inventory.shortfall')" wire:navigate dusk="go-shortfall">{{ __('What to order') }}</x-button>
            @endcan
        </x-slot:actions>
    </x-page-header>

    @if ($savedId)
        <div class="flex flex-col gap-4 border-l-[3px] border-l-success bg-success-fill px-5 py-4 sm:flex-row sm:items-center sm:justify-between" role="status" dusk="handover-saved">
            <div class="min-w-0">
                <p class="t-overline text-success">{{ __('Saved') }}</p>
                <p class="pt-1 text-body text-ink">
                    <span class="t-num font-medium">{{ $savedNumber }}</span>
                    {{ __('is saved. Print the slip for the parent or child to sign.') }}
                </p>
            </div>
            <div class="flex flex-wrap gap-3">
                <x-button size="sm" :href="route('inventory.slip', $savedId)" target="_blank" dusk="handover-print">{{ __('Print slip') }}</x-button>
                <x-button size="sm" variant="ghost" wire:click="dismissSaved">{{ __('Close') }}</x-button>
            </div>
        </div>
    @endif

    @if (! $anyDues)
        <x-card :title="__('Nothing is owed yet')" tone="raised" accent="copper" :lift="false">
            <div class="flex flex-col items-start gap-4" data-state="empty">
                <ol class="flex flex-col gap-3 text-body leading-6 text-ink-soft">
                    <li class="flex gap-3"><span class="t-num text-copper-text">1</span><span>{{ __('On Store setup, make a set (for example “Class 5 set”) and link it to the fee head that pays for it.') }}</span></li>
                    <li class="flex gap-3"><span class="t-num text-ink-muted">2</span><span>{{ __('Collect that fee at Collect fees as usual. The student then shows here, still to get each item of the set.') }}</span></li>
                    <li class="flex gap-3"><span class="t-num text-ink-muted">3</span><span>{{ __('Hand the things over from here. Stock goes down; no money is asked again.') }}</span></li>
                </ol>
                <x-button variant="ghost" :href="route('inventory.setup')" wire:navigate>{{ __('Go to Setup') }}</x-button>
            </div>
        </x-card>
    @else
        {{-- ======================================================= tiles --}}
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            {{-- Students and items are the whole list, so they stay plain figures;
                 "Check first" narrows the list and a second click shows all again. --}}
            <x-stat :label="__('Students waiting')" :value="number_format($tiles['students'])" :meta="__('Still owed something')"
                :note="__('Students who paid in fees and still wait for something.')" accent="copper" :index="0" data-tile="students" />
            <x-stat :label="__('Items waiting')" :value="$qty($tiles['items'])" :meta="__('Pieces still to hand over')"
                :note="__('All pieces still to be given, added together.')" accent="stone" :index="1" data-tile="items" />
            <x-stat :label="__('Check first')" :value="number_format($tiles['flagged'])"
                :meta="$tiles['flagged'] > 0 ? __('Receipt cancelled or refund made: look before giving') : __('Nothing to look at')"
                :note="__('Lines where the fee was cancelled or given back.')"
                :status="$tiles['flagged'] > 0 ? 'warn' : 'ok'" accent="amber" :index="2"
                :click="'showFlagged'" :picked="$flagged" aria-label="{{ __('Show only the lines to check') }}" data-tile="flagged" />
        </div>

        {{-- ================================================ filters + list --}}
        <x-card id="card-list" tone="raised" accent="copper" :lift="false" class="scroll-mt-20">
            <x-card-filter-chip :label="$this->cardLabel()" class="mb-4" />
            <div class="mb-6 flex flex-col gap-6 border-b border-line-soft pb-6">
                <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 sm:items-end">
                    <div class="sm:col-span-2 lg:col-span-1 xl:col-span-2">
                        <x-form.field name="q" type="search" :label="__('Search')" :placeholder="__('Student name or admission no.')" wire:model.live.debounce.400ms="q" />
                    </div>
                    <x-form.select name="class" :label="__('Class')" :options="$classes" keyed :placeholder="__('All classes')" wire:model.live="class" />
                    <x-form.select name="section" :label="__('Section')" :options="$sections" keyed
                        :placeholder="$class ? __('All sections') : __('Pick a class first')" :disabled="! $class" wire:model.live="section" />
                    <x-form.select name="kit" :label="__('Set')" :options="$kits" keyed :placeholder="__('All sets')" wire:model.live="kit" />
                    <x-form.select name="item" :label="__('Item')" :options="$items" keyed :placeholder="__('All items')" wire:model.live="item" />
                </div>

                <div class="flex flex-wrap items-center justify-between gap-4">
                    <div class="flex flex-wrap items-center gap-6">
                        <x-form.checkbox name="flagged" :label="__('Only the ones to check')" wire:model.live="flagged" />
                        <p class="t-overline text-ink-muted" wire:loading.class="opacity-50" wire:target="q,class,section,kit,item,flagged">
                            {{ trans_choice('{0}No students|{1}1 student|[2,*]:count students', $students->total(), ['count' => number_format($students->total())]) }}
                        </p>
                    </div>
                    <div class="flex flex-wrap items-end gap-3">
                        @if ($hasFilters)
                            <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                        @endif
                        <div class="w-32"><x-rows-per-page /></div>
                    </div>
                </div>
            </div>

            <div wire:loading.class="opacity-60" wire:target="q,class,section,kit,item,flagged,perPage,gotoPage,nextPage,previousPage,showFlagged,clearFilters,clearCard">
                @if ($students->isEmpty())
                    <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-10" data-state="no-match">
                        <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                        <p class="max-w-xl text-lead leading-7 text-ink-soft">
                            {{ $flagged && $this->cardLabel() ? __('Nothing under :card for these filters.', ['card' => $this->cardLabel()]) : ($hasFilters ? __('No student matches these filters. Try another class, or clear the filters.') : __('Everything paid for has been handed over.')) }}
                        </p>
                        @if ($hasFilters)
                            <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                        @endif
                    </div>
                @else
                    <ul class="flex flex-col border-t border-line-soft" role="list">
                        @foreach ($students as $student)
                            @include('livewire.inventory.handover-dues.student', ['student' => $student, 'dues' => $rows[$student->id] ?? collect()])
                        @endforeach
                    </ul>

                    @if ($students->hasPages())
                        <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">{{ $students->onEachSide(0)->links() }}</div>
                    @endif
                @endif
            </div>
        </x-card>
    @endif

    @if ($drawer)
        @include('livewire.inventory.handover-dues.give')
    @endif

    @if ($cancelDue)
        @include('livewire.inventory.handover-dues.cancel')
    @endif
</div>
