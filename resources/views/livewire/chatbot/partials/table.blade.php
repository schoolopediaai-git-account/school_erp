{{--
 | A data answer's rows (ChatReply::$table, chatbot-rag-plan.md §10), drawn
 | the same in the chat window and in Bot training's "Run as me".
 |
 | Needs: $table = {columns, rows, total, truncated}; optional $shown (how
 | many rows to draw, default all given).
 |
 | Header-filled, horizontal lines only, figures in mono. Never stacked into
 | cards: it is a small matrix, so it scrolls sideways inside its own box
 | and the page never does. Headers are the column names in English, as on
 | every screen (owner, 2026-11-28), "class_id" read as "Class id".
 |
 | A column named `is_rte` is not drawn: a true value puts the RTE badge
 | beside that row's student name (`name` / `student_name`, else the first
 | column with "name" in it other than class_name / section_name, else the
 | first column). Values are drawn as they come - QueryReply already wrote
 | dates as dd/mm/yyyy.
--}}
@php
    $columns = array_values($table['columns'] ?? []);
    $rows = array_values($table['rows'] ?? []);
    $shown = isset($shown) ? max(0, (int) $shown) : count($rows);

    $rteAt = array_search('is_rte', $columns, true);
    $nameAt = null;
    foreach ($columns as $i => $column) {
        if ($i !== $rteAt && in_array($column, ['name', 'student', 'student_name'], true)) { $nameAt = $i; break; }
    }
    if ($nameAt === null) {
        foreach ($columns as $i => $column) {
            // class_name / section_name name a class, not the student.
            if ($i !== $rteAt && str_contains((string) $column, 'name') && ! in_array($column, ['class_name', 'section_name'], true)) { $nameAt = $i; break; }
        }
    }
    $nameAt ??= $rteAt === 0 ? 1 : 0;

    $isTrue = fn ($v) => in_array(strtolower(trim((string) $v)), ['1', 'true', 'yes'], true);
    $heading = fn (string $c) => \Illuminate\Support\Str::of($c)->replace('_', ' ')->ucfirst()->value();
    $numeric = fn ($v) => is_numeric($v) || preg_match('/^\d{2}\/\d{2}\/\d{4}$/', (string) $v) === 1;
@endphp
<div class="mt-3 max-w-full overflow-x-auto border border-line" data-chat-table>
    <table class="w-full min-w-max border-collapse text-sm">
        <thead>
            <tr class="border-b border-line bg-surface-sunk">
                @foreach ($columns as $i => $column)
                    @continue($i === $rteAt)
                    <th scope="col" class="t-overline px-3 py-2 text-left whitespace-nowrap text-ink-muted">{{ $heading((string) $column) }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach (array_slice($rows, 0, $shown) as $row)
                <tr class="border-b border-line-soft last:border-0">
                    @foreach ($columns as $i => $column)
                        @continue($i === $rteAt)
                        @php $value = $row[$i] ?? ''; @endphp
                        <td @class(['px-3 py-1.5 align-top whitespace-nowrap text-ink', 't-num' => $numeric($value)])>
                            {{ $value === '' ? '—' : $value }}
                            @if ($i === $nameAt && $rteAt !== false && $isTrue($row[$rteAt] ?? ''))
                                <x-rte-badge :rte="true" class="ml-1" />
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
