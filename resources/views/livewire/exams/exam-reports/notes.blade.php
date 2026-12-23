@php
    $typable = $canEdit && ! $notesClosed;
@endphp

<div class="flex flex-col gap-6">
    <p class="text-body text-ink-soft">
        {{ __('What the report cards and class sheets print beside the marks: where each student goes next, the remark, and height and weight. Typed once for the session, used by every report.') }}
    </p>

    <x-card :title="__('Select criteria')" tone="raised" :lift="false">
        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-4">
            <div wire:key="note-class-{{ $classId }}">
                <x-form.select name="classId" :label="__('Class')" keyed required wire:model.live="classId" :placeholder="__('Pick a class')"
                    :options="$classOptions" />
            </div>
            <div wire:key="note-section-{{ $classId }}-{{ $sectionId }}">
                <x-form.select name="sectionId" :label="__('Section')" keyed required wire:model.live="sectionId"
                    :placeholder="$class ? __('Pick a section') : __('Pick a class first')" :disabled="! $class"
                    :options="$sectionOptions" />
            </div>
            @if ($streamOptions !== [])
                <div wire:key="note-stream-{{ $classId }}-{{ $sectionId }}-{{ $streamId }}">
                    <x-form.select name="streamId" :label="__('Stream')" keyed wire:model.live="streamId" :placeholder="__('All streams')"
                        :options="$streamOptions" />
                </div>
            @endif
        </div>
    </x-card>

    @if (! $noteExam)
        <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-warning bg-warning-fill px-5 py-5">
            <p class="text-body text-ink">{{ __('Add this session’s exams first — the notes go on their report cards.') }}</p>
            @can('exams.setup')
                <x-button size="sm" variant="ghost" :href="route('exams.index')" wire:navigate>{{ __('Go to Exams') }}</x-button>
            @endcan
        </div>
    @elseif (! $class || $sectionId === null)
        <div class="border border-dashed border-line bg-surface-raised px-5 py-8">
            <p class="text-body text-ink-muted">{{ __('Pick a class and section to type their notes.') }}</p>
        </div>
    @elseif ($noteRows === [])
        <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('Nobody is studying in this section this session.') }}</p>
    @else
        <x-card tone="raised" :lift="false" accent="copper"
            x-data="{ dirty: {} }"
            x-on:beforeunload.window="if (Object.values(dirty).some(Boolean)) { $event.preventDefault(); $event.returnValue = ''; }">
            <div class="flex flex-col gap-5">
                @if ($notesClosed)
                    <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-soft">{{ $notesClosed }}</p>
                @elseif (! $canEdit)
                    <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-soft">{{ __('You can see these notes but not change them.') }}</p>
                @endif

                @if ($typable)
                    {{-- The same "promoted to" for the whole list: typed boxes are kept. --}}
                    <div class="flex flex-col gap-3 border-l-[3px] border-l-copper bg-surface-sunk px-4 py-4 sm:flex-row sm:items-end">
                        <div class="sm:w-72">
                            <x-form.field name="promoteTo" wire:model="promoteTo" maxlength="60" :label="__('Fill promoted to with')"
                                :helper="$sectionId ? __('The next class and this section — change it if needed.') : __('Every section gets the same text — pick a section to add its letter.')" />
                        </div>
                        <x-button variant="ghost" size="sm" wire:click="fillPromoted" wire:loading.attr="disabled" wire:target="fillPromoted"
                            wire:confirm="{{ __('Fill it in for every student here whose promoted to is empty? Boxes already typed are kept.') }}">
                            <span wire:loading.remove wire:target="fillPromoted">{{ __('Fill the empty ones') }}</span>
                            <span wire:loading wire:target="fillPromoted">{{ __('Filling…') }}</span>
                        </x-button>
                    </div>
                @endif

                <div class="overflow-x-auto md:-mx-6 md:-mb-6 md:border-t md:border-line">
                    <table class="w-full border-collapse text-body md:min-w-[60rem]" data-stack data-pin="1">
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline min-w-[13rem] px-4 py-3 font-medium text-ink-muted md:pl-6">{{ __('Roll · Name') }}</th>
                                <th class="t-overline min-w-[10rem] px-3 py-3 font-medium text-ink-muted">{{ __('Promoted to') }}</th>
                                <th class="t-overline min-w-[16rem] px-3 py-3 font-medium text-ink-muted">{{ __('Remark') }}</th>
                                <th class="t-overline w-28 px-3 py-3 font-medium text-ink-muted">{{ __('Height (cm)') }}</th>
                                <th class="t-overline w-28 px-3 py-3 font-medium text-ink-muted">{{ __('Weight (kg)') }}</th>
                                <th class="px-4 py-3 md:pr-6"><span class="sr-only">{{ __('Save') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($noteRows as $row)
                                @php $id = $row['id']; @endphp
                                <tr wire:key="note-{{ $id }}" class="u-row border-b border-line-soft align-top"
                                    x-on:input="dirty[{{ $id }}] = true">
                                    <td class="px-4 py-3 md:pl-6" data-cell="identity">
                                        <span class="flex items-baseline gap-3">
                                            <span class="t-num w-6 shrink-0 text-sm text-ink-muted">{{ $row['roll'] !== '' ? $row['roll'] : '·' }}</span>
                                            <span class="min-w-0">
                                                <span class="block"><span id="nt-{{ $id }}" class="font-medium text-ink">{{ $row['name'] }}</span> <x-rte-badge :rte="(bool) ($row['rte'] ?? false)" class="ml-1" /></span>
                                                <span class="block text-sm text-ink-muted">
                                                    {{ collect([$row['adm'] !== '' ? $row['adm'] : null, $sectionId ? null : ($row['section'] !== '' ? __('Section :s', ['s' => $row['section']]) : null)])->filter()->join(' · ') }}
                                                </span>
                                            </span>
                                        </span>
                                    </td>
                                    @foreach ([
                                        'promoted_to' => [__('Promoted to'), 'text', 60],
                                        'remark' => [__('Remark'), 'area', 500],
                                        'height_cm' => [__('Height (cm)'), 'num', 5],
                                        'weight_kg' => [__('Weight (kg)'), 'num', 5],
                                    ] as $field => [$label, $type, $max])
                                        <td class="px-3 py-3" data-label="{{ $label }}">
                                            <span class="block min-w-0">
                                                @if ($type === 'area')
                                                    <textarea rows="2" maxlength="{{ $max }}" wire:model="notes.{{ $id }}.{{ $field }}" @disabled(! $typable)
                                                        aria-label="{{ $label }} — {{ $row['name'] }}" @error("notes.{$id}.{$field}") aria-invalid="true" @enderror
                                                        class="u-input w-full text-sm"></textarea>
                                                @else
                                                    <input type="text" maxlength="{{ $max }}" wire:model="notes.{{ $id }}.{{ $field }}" @disabled(! $typable)
                                                        @if ($type === 'num') inputmode="decimal" @endif
                                                        aria-label="{{ $label }} — {{ $row['name'] }}" @error("notes.{$id}.{$field}") aria-invalid="true" @enderror
                                                        @class(['u-input w-full', 't-num' => $type === 'num']) />
                                                @endif
                                                @error("notes.{$id}.{$field}")
                                                    <span class="mt-1 block font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</span>
                                                @enderror
                                            </span>
                                        </td>
                                    @endforeach
                                    <td class="px-4 py-3 text-right md:pr-6" data-cell="actions">
                                        @if ($typable)
                                            <span class="flex items-center justify-end gap-3">
                                                @if ($errors->get("notes.{$id}.*") !== [])
                                                    <span class="t-label bg-error-fill px-2 py-0.5 text-sm text-error">{{ __('Not saved') }}</span>
                                                @else
                                                    <span x-show="dirty[{{ $id }}]" x-cloak class="t-label bg-warning-fill px-2 py-0.5 text-sm text-warning">{{ __('Not saved') }}</span>
                                                @endif
                                                <x-button variant="ghost" size="sm" wire:click="saveNote({{ $id }})" x-on:click="dirty[{{ $id }}] = false"
                                                    wire:loading.attr="disabled" wire:target="saveNote({{ $id }})">
                                                    <span wire:loading.remove wire:target="saveNote({{ $id }})">{{ __('Save') }}</span>
                                                    <span wire:loading wire:target="saveNote({{ $id }})">{{ __('Saving…') }}</span>
                                                </x-button>
                                            </span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </x-card>
    @endif
</div>
