{{-- Every saved exam schedule of this session, of the sections this person may open. --}}
@php($streamLabel = fn (?int $id) => $id ? (app(\App\Support\Lookups\LookupCatalogue::class)->label($id) ?? __('Stream')) : '—')
<x-card :lift="false" tone="raised" accent="copper" :title="__('Exam schedules')">
    @if ($savedSchedules->isEmpty())
        <p class="text-body text-ink-muted">{{ __('No exam schedule saved yet. Make one on the first tab and press Save exam schedule.') }}</p>
    @else
        <div class="-mx-6 overflow-x-auto lg:overflow-visible">
            <table class="w-full border-collapse text-body" data-stack>
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline py-3 pr-3 pl-6 font-medium text-ink-muted">{{ __('Exam') }}</th>
                        <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Class') }}</th>
                        <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Section') }}</th>
                        <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Stream') }}</th>
                        <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Subject type') }}</th>
                        <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Optional subject') }}</th>
                        <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Subjects on the card') }}</th>
                        <th class="t-overline py-3 pr-6 pl-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($savedSchedules as $saved)
                        <tr wire:key="schedule-{{ $saved->id }}" class="u-row border-b border-line-soft last:border-0">
                            <td class="py-3 pr-3 pl-6 align-top font-medium text-ink" data-cell="identity">{{ $saved->exam->name }}</td>
                            <td class="px-3 py-3 align-top" data-label="{{ __('Class') }}">{{ $saved->schoolClass->name }}</td>
                            <td class="px-3 py-3 align-top" data-label="{{ __('Section') }}">{{ $saved->section?->name ?? '—' }}</td>
                            <td class="px-3 py-3 align-top" data-label="{{ __('Stream') }}">{{ $streamLabel($saved->stream_id ? (int) $saved->stream_id : null) }}</td>
                            <td class="px-3 py-3 align-top" data-label="{{ __('Subject type') }}">{{ $types[$saved->subject_type] ?? $types['all'] }}</td>
                            <td class="px-3 py-3 align-top" data-label="{{ __('Optional subject') }}">{{ $saved->optionalSubject?->fullLabel() ?? __('All students') }}</td>
                            <td class="px-3 py-3 align-top text-sm text-ink-soft" data-label="{{ __('Subjects on the card') }}">{{ collect($saved->subject_ids)->map(fn ($id) => $subjectNames[$id] ?? null)->filter()->implode(', ') }}</td>
                            <td class="py-3 pr-6 pl-3 align-top" data-cell="actions">
                                <div class="flex justify-end">
                                    <x-row-actions menu :actions="[
                                        ['label' => __('Open'), 'click' => 'openSchedule('.$saved->id.')'],
                                        ['label' => __('Print'), 'href' => route('exams.admit-cards.print', array_filter(['exam' => $saved->exam_id, 'class' => $saved->school_class_id, 'section' => $saved->section_id, 'stream' => $saved->stream_id, 'type' => $saved->subject_type === 'all' ? null : $saved->subject_type, 'optional' => $saved->optional_subject_id])), 'target' => '_blank', 'navigate' => false],
                                        ['label' => __('Remove'), 'click' => '$set(\'removing\', '.$saved->id.')', 'danger' => true],
                                    ]" />
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-card>

@if ($removing && $savedSchedules->contains('id', $removing))
    <x-confirm
        :title="__('Remove this exam schedule?')"
        :body="__('Its ticks are removed, so the cards print every subject again. The dates, times and rooms stay.')"
        :confirm="__('Remove')"
        action="removeSchedule"
        cancel="$set('removing', null)"
    />
@endif
