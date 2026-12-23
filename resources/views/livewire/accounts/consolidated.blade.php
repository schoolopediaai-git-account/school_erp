{{-- Consolidated reports (M10-101): several companies side by side, one
     column each and a Total. Read only - nothing here drills into one
     company's books, because a row stands for that line in every company.
     Folding a group is Alpine only, as on Reports; Alt+F1 opens every group. --}}
@php use App\Support\Fees\Money; @endphp
<div class="flex flex-col gap-8"
    x-data="{
        detailed: false,
        open: {},
        shown(parents) { return this.detailed || parents.every(p => this.open[p]); },
        toggle(node) { this.open[node] = ! this.open[node]; },
    }"
    x-on:keydown.window="if ($event.altKey && $event.key === 'F1') { $event.preventDefault(); detailed = ! detailed; }"
>
    <x-page-header
        :title="__('Consolidated reports')"
        :subtitle="__('Two or more companies side by side, with a total. Read only.')"
    >
        <x-slot:actions>
            @if ($table !== null)
                <x-button variant="ghost" :href="$excel" x-bind:href="detailed ? {{ \Illuminate\Support\Js::from($excel.'&detailed=1') }} : {{ \Illuminate\Support\Js::from($excel) }}">{{ __('Excel') }}</x-button>
                <x-button variant="ghost" target="_blank" :href="$pdf" x-bind:href="detailed ? {{ \Illuminate\Support\Js::from($pdf.'&detailed=1') }} : {{ \Illuminate\Support\Js::from($pdf) }}">{{ __('Print') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-col gap-5">
            <div class="-mx-1 overflow-x-auto px-1">
                <div class="flex min-w-max gap-x-6 border-b border-line" role="tablist" aria-label="{{ __('Report') }}">
                    @foreach ($reportTabs as $key => $label)
                        <button type="button" role="tab" aria-selected="{{ $report === $key ? 'true' : 'false' }}" wire:click="show('{{ $key }}')" dusk="tab-{{ $key }}" @class([
                            't-label -mb-px border-b-2 pb-2 text-sm whitespace-nowrap transition-colors',
                            'border-copper text-copper-text' => $report === $key,
                            'border-transparent text-ink-muted hover:text-ink' => $report !== $key,
                        ])>{{ $label }}</button>
                    @endforeach
                </div>
            </div>

            <div class="flex flex-wrap items-end gap-4">
                <div class="w-full sm:w-72">
                    <x-form.multi-pick name="companies" :label="__('Companies')" :options="$companyOptions" wire:model="companies" :live="true"
                        :placeholder="__('Pick companies')" :all-label="__('Tick every company')" dusk="company-pick" />
                </div>
                @unless ($asOf)
                    <div class="w-full sm:w-44" wire:key="from-{{ $from }}">
                        <x-form.date name="from" :label="__('From')" :value="$from" wire:model.live="from" />
                    </div>
                @endunless
                <div class="w-full sm:w-44" wire:key="to-{{ $to }}-{{ $asOf ? 'a' : 't' }}">
                    <x-form.date name="to" :label="$asOf ? __('As of') : __('To')" :value="$to" wire:model.live="to" />
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2" role="group" aria-label="{{ __('Quick dates') }}">
                @foreach (['today' => __('Today'), 'month' => __('This month'), 'last-month' => __('Last month'), 'session' => __('This session'), 'previous-session' => __('Previous session')] as $pick => $label)
                    <x-button size="sm" variant="ghost" wire:click="quick('{{ $pick }}')">{{ $label }}</x-button>
                @endforeach
            </div>
            <p class="text-sm text-ink-muted">
                @if ($asOf)
                    {{ __('Balances as at the end of the As of date, each company from its own books.') }}
                @else
                    {{ __('Income and expenditure between the two dates, each company from its own books.') }}
                @endif
                {{ __('Lines with the same ledger or group in each company sit on one row.') }}
            </p>
        </div>
    </x-card>

    @if ($problem !== null)
        <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-warning bg-warning-fill px-6 py-6" role="status">
            <p class="t-overline text-warning">{{ __('Nothing to show yet') }}</p>
            <p class="text-body text-ink">{{ $problem }}</p>
        </div>
    @else
        <div class="flex flex-col gap-8" wire:loading.class="opacity-60" wire:target="show,quick,from,to,companies">
            <div>
                <h2 class="t-title text-xl">{{ $table['title'] }}</h2>
                <p class="t-label mt-1 text-ink-muted">{{ $table['period'] }}</p>
            </div>

            <section class="grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-6 xl:grid-cols-4" aria-label="{{ __('In figures') }}">
                @foreach ($table['summary'] as $tile)
                    @php
                        $value = $tile['amount'] !== null ? Money::rupees((float) $tile['amount']) : $tile['text'];
                        $status = $tile['amount'] === null ? match ($tile['tone']) { 'success' => 'ok', 'error' => 'danger', default => null } : null;
                    @endphp
                    <x-stat :accent="['copper', 'amber', 'stone', 'ink'][$loop->index] ?? 'copper'" :label="$tile['label']" :value="$value" :index="$loop->index"
                        :status="$status" :meta="$status === 'ok' ? __('In order') : ($status === 'danger' ? __('Needs a look') : null)"
                        :note="$this->tileNote($tile['label'])" />
                @endforeach
            </section>

            <div>
                <x-button size="sm" variant="ghost" x-on:click="detailed = ! detailed" x-bind:aria-pressed="detailed ? 'true' : 'false'" aria-keyshortcuts="Alt+F1">
                    <span x-text="detailed ? @js(__('Fold the groups')) : @js(__('Open every group'))">{{ __('Open every group') }}</span>
                    <span class="text-ink-muted">Alt+F1</span>
                </x-button>
            </div>

            {{-- A matrix: it never stacks into cards. Below the width it needs it
                 scrolls inside its own box with the names pinned (ADR-018). --}}
            <x-card tone="raised" accent="amber" :lift="false">
                <div class="-m-6">
                    <div class="overflow-x-auto">
                        @php $wide = count($table['columns']); @endphp
                        <table dusk="consolidated-table" @class([
                            'w-full border-collapse text-body',
                            'min-w-[32rem]' => $wide <= 4,
                            'min-w-[52rem]' => $wide > 4 && $wide <= 7,
                            'min-w-[72rem]' => $wide > 7 && $wide <= 10,
                            'min-w-[78rem]' => $wide > 10,
                        ])>
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    @foreach ($table['columns'] as $col)
                                        <th scope="col" @class([
                                            't-overline px-3 py-3 font-medium whitespace-nowrap text-ink-muted',
                                            'sticky left-0 z-10 bg-surface-sunk pl-6' => $loop->first,
                                            'text-right' => $col['align'] === 'right',
                                        ])>{{ $col['label'] }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @php $indents = ['pl-6', 'pl-10', 'pl-14', 'pl-18', 'pl-22']; @endphp
                                @foreach ($table['rows'] as $row)
                                    @php
                                        $kind = $row['kind'];
                                        $depth = (int) ($row['depth'] ?? 0);
                                        $parents = $row['parents'] ?? [];
                                        $node = $row['node'] ?? null;
                                        $strong = in_array($kind, ['subtotal', 'total', 'heading', 'group'], true);
                                    @endphp
                                    <tr wire:key="c-{{ $report }}-{{ $loop->index }}"
                                        @if ($parents !== []) x-show="shown(@js($parents))" x-cloak @endif
                                        @class([
                                            'border-b border-line-soft',
                                            'u-row' => $kind === 'row',
                                            'bg-surface-tint' => $kind === 'heading',
                                            'border-t border-t-line bg-surface-sunk' => $kind === 'total',
                                            'border-t border-t-line-soft' => $kind === 'subtotal',
                                        ])>
                                        @foreach ($row['cells'] as $i => $cell)
                                            @php $col = $table['columns'][$i]; @endphp
                                            <td @class([
                                                'px-3 py-2.5 align-top',
                                                'sticky left-0 z-10' => $i === 0,
                                                $indents[min($depth, 4)] => $i === 0,
                                                'bg-surface-raised' => $i === 0 && in_array($kind, ['row', 'subtotal', 'group'], true),
                                                'bg-surface-tint' => $i === 0 && $kind === 'heading',
                                                'bg-surface-sunk' => $i === 0 && $kind === 'total',
                                                't-num text-right whitespace-nowrap' => $col['align'] === 'right',
                                                'font-semibold text-ink' => $strong,
                                                'italic' => $kind === 'row' && $depth > 0,
                                                't-overline' => $kind === 'heading' && $i === 0,
                                            ])>
                                                @if ($col['money'] ?? false)
                                                    @if ($cell !== null)
                                                        {{ str_starts_with($cell, '-') ? '−' : '' }}{{ Money::rupees(abs((float) $cell)) }}
                                                    @endif
                                                @elseif ($i === 0 && $node !== null)
                                                    <button type="button" x-on:click="toggle(@js($node))"
                                                        x-bind:aria-expanded="(detailed || open[@js($node)]) ? 'true' : 'false'"
                                                        class="inline-flex items-start gap-2 text-left focus-visible:outline-2 focus-visible:outline-copper">
                                                        <span class="t-num inline-flex size-5 shrink-0 items-center justify-center border border-line text-xs text-ink-muted" aria-hidden="true"
                                                            x-text="(detailed || open[@js($node)]) ? '−' : '+'">+</span>
                                                        <span>{{ $cell }}</span>
                                                    </button>
                                                @else
                                                    {{ $cell }}
                                                    @if ($i === 0 && ($row['note'] ?? null) !== null)
                                                        <span class="block text-sm font-normal text-ink-muted">{{ $row['note'] }}</span>
                                                    @endif
                                                @endif
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if ($table['empty'])
                        <p class="px-6 py-4 text-sm text-ink-muted">{{ __('No posted vouchers in these companies for these dates.') }}</p>
                    @endif
                </div>
            </x-card>
        </div>
    @endif
</div>
