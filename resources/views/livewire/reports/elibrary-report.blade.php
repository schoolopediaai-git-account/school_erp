{{--
 | Reports -> E-library report (smart-class-elibrary-plan.md 9.5).
 |
 | Each PDF opened between the two dates: how many times, and by how many
 | different people. A PDF clicked opens who read it in the drawer. The
 | same person opening a PDF again within 30 minutes is one open.
--}}
@php
    $fmt = fn (int $n) => number_format($n);
    $when = fn ($at) => $at ? \Illuminate\Support\Carbon::parse($at)->format('d/m/Y H:i') : '—';
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('E-library report')"
        :subtitle="__('Which PDFs were opened between two dates, how many times, and by how many people. Click a PDF to see who opened it.')"
    >
        @if ($totals['documents'] > 0)
            <x-slot:actions>
                <x-button wire:click="export" variant="ghost" wire:loading.attr="disabled" wire:target="export" dusk="export-excel">
                    <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    {{-- ----------------------------------------------------------- filters --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-wrap items-end gap-4">
            <div class="w-full sm:w-44">
                <x-form.date name="from" :label="__('From')" :value="$from" range="any" required wire:model.live="from" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.date name="to" :label="__('To')" :value="$to" range="any" required wire:model.live="to" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select name="kind" :label="__('Kind of book')" wire:model.live="kind" :keyed="true"
                    :options="['class' => __('Class books'), 'general' => __('General books')]" :placeholder="__('Both kinds')" />
            </div>
            @if ($kind === 'class')
                <div class="w-full sm:w-44">
                    <x-form.select name="classId" :label="__('Class')" wire:model.live="classId" :keyed="true"
                        :options="$classes" :placeholder="__('All classes')" />
                </div>
            @endif
            <div class="w-full sm:w-44">
                <x-form.select name="subjectId" :label="__('Book')" wire:model.live="subjectId" :keyed="true"
                    :options="$subjects" :placeholder="__('All books')" wire:key="subject-{{ $kind }}-{{ $classId }}" />
            </div>
        </div>

        <div class="mt-5 flex flex-wrap items-center justify-between gap-4 border-t border-line-soft pt-4">
            <p class="t-overline text-ink-muted" wire:loading.remove wire:target="from,to,kind,classId,subjectId">
                {{ trans_choice('{0}No PDF was opened|{1}1 PDF opened|[2,*]:count PDFs opened', $totals['documents'], ['count' => $fmt($totals['documents'])]) }}
            </p>
            <p class="t-overline text-ink-muted" wire:loading wire:target="from,to,kind,classId,subjectId">{{ __('Loading…') }}</p>
            <x-button wire:click="clearFilters" variant="ghost" size="sm">{{ __('Clear filters') }}</x-button>
        </div>
    </x-card>

    {{-- ------------------------------------------------------------ figures --}}
    <div class="grid grid-cols-2 gap-4 sm:grid-cols-3">
        <x-stat :label="__('PDFs opened')" :value="$fmt($totals['documents'])" :index="0" :note="__('Different PDFs opened at least once in these dates.')" />
        <x-stat :label="__('Times opened')" :value="$fmt($totals['opens'])" :index="1" :note="__('Every opening of every PDF, counted each time.')" />
        <x-stat :label="__('People who opened')" :value="$fmt($totals['readers'])" :index="2" :note="__('Different people who opened at least one PDF.')" />
    </div>

    {{-- -------------------------------------------------------------- table --}}
    <x-card :title="__('PDFs')" tone="raised" accent="copper" :lift="false">
        <div wire:loading.class="opacity-60" wire:target="from,to,kind,classId,subjectId,gotoPage,nextPage,previousPage">
            @if ($rows->isEmpty())
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                    <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                    <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No PDF was opened between these dates. Pick other dates or clear the filters.') }}</p>
                </div>
            @else
                <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                    <table class="w-full min-w-[48rem] border-collapse text-body" data-stack data-pin>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('PDF') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Book') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Class') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Times opened') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('People who opened') }}</th>
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Last opened') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                @php $doc = $docs[$row->document_id] ?? null; @endphp
                                <tr wire:key="el-row-{{ $row->document_id }}" @class(['u-row border-b border-line-soft last:border-0', 'bg-surface-sunk' => $documentId === $row->document_id])>
                                    <td class="px-6 py-4 align-top" data-cell="identity">
                                        <button type="button" wire:click="open({{ $row->document_id }})" class="text-left font-medium text-ink hover:text-copper-text" dusk="pdf-{{ $row->document_id }}">
                                            {{ $doc['title'] ?? __('PDF :id', ['id' => $row->document_id]) }}
                                        </button>
                                        @if (($doc['place'] ?? '') !== '' || ($doc['removed'] ?? false))
                                            <span class="block text-sm text-ink-muted">
                                                {{ $doc['place'] ?? '' }}
                                                @if ($doc['removed'] ?? false)
                                                    <span class="t-overline ml-1 text-error">{{ __('Removed') }}</span>
                                                @endif
                                            </span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-4 align-top text-ink-soft" data-label="{{ __('Book') }}">{{ $doc['subject'] ?? '—' }}</td>
                                    <td class="px-4 py-4 align-top text-ink-soft" data-label="{{ __('Class') }}">{{ ($doc['class'] ?? '') !== '' ? $doc['class'] : __('General') }}</td>
                                    <td class="t-num px-4 py-4 text-right align-top text-ink" data-label="{{ __('Times opened') }}">
                                        <button type="button" wire:click="open({{ $row->document_id }})" class="hover:text-copper-text"
                                            aria-label="{{ __('Show who opened :title', ['title' => $doc['title'] ?? '']) }}">{{ $fmt((int) $row->opens) }}</button>
                                    </td>
                                    <td class="t-num px-4 py-4 text-right align-top text-ink" data-label="{{ __('People who opened') }}">{{ $fmt((int) $row->readers) }}</td>
                                    <td class="t-num px-6 py-4 align-top whitespace-nowrap text-ink-soft" data-label="{{ __('Last opened') }}">{{ $when($row->last_opened_at) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($rows->hasPages())
                    <div class="mt-6 border-t border-line-soft pt-5 md:mt-12">{{ $rows->onEachSide(0)->links() }}</div>
                @endif
            @endif
        </div>
    </x-card>

    {{-- ------------------------------------------------------------- drawer --}}
    @if ($documentId && $readers)
        @php $doc = $docs[$documentId] ?? null; @endphp
        <x-drawer wire:key="el-readers-drawer" close="closeReaders" :label="__('Who opened :title', ['title' => $doc['title'] ?? ''])">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Who opened it') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium break-words text-ink">{{ $doc['title'] ?? __('PDF :id', ['id' => $documentId]) }}</h2>
                <p class="pt-2 text-sm text-ink-soft">
                    {{ collect([$doc['subject'] ?? null, ($doc['class'] ?? '') !== '' ? $doc['class'] : null, ($doc['place'] ?? '') !== '' ? $doc['place'] : null])->filter()->implode(' · ') }}
                    &middot; {{ \Illuminate\Support\Carbon::parse($from)->format('d/m/Y') }} – {{ \Illuminate\Support\Carbon::parse($to)->format('d/m/Y') }}
                </p>
            </x-slot:header>

            @if ($readers->isEmpty())
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                    <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                    <p class="text-body text-ink-soft">{{ __('Nobody opened this PDF between these dates.') }}</p>
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[32rem] border-collapse text-body" data-stack data-pin>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Name') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Times opened') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Last opened') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Where') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($readers as $reader)
                                <tr wire:key="el-reader-{{ $reader->user_id }}" class="u-row border-b border-line-soft last:border-0">
                                    <td class="px-4 py-3 align-top font-medium text-ink" data-cell="identity">{{ $names->userName((int) $reader->user_id) }}</td>
                                    <td class="t-num px-4 py-3 text-right align-top text-ink" data-label="{{ __('Times opened') }}">{{ $fmt((int) $reader->opens) }}</td>
                                    <td class="t-num px-4 py-3 align-top whitespace-nowrap text-ink-soft" data-label="{{ __('Last opened') }}">{{ $when($reader->last_opened_at) }}</td>
                                    <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Where') }}">
                                        @php $app = (int) $reader->on_app; $web = (int) $reader->opens - $app; @endphp
                                        {{ collect([$web > 0 ? __('Web') : null, $app > 0 ? __('App') : null])->filter()->implode(', ') }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($readers->hasPages())
                    <div class="mt-6 border-t border-line-soft pt-5">{{ $readers->onEachSide(0)->links() }}</div>
                @endif
            @endif

            <x-slot:footer>
                <x-button variant="ghost" wire:click="closeReaders">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
