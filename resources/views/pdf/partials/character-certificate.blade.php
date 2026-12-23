{{--
    One character certificate, one A4 page (M14-04) - in the PDF and in the
    preview beside the template and the issue form.

    It prints $cert - the snapshot frozen when the certificate was issued, or
    a preview composed the same way - and nothing else: no model, no lookup,
    no "now". $images holds the photograph and the signatures, $letterhead the
    header (null when the school prints on its own letterhead paper).

    Every word of the school's wording arrives as runs of plain text and is
    escaped here; the only formatting the wording knows is a paragraph and
    bold (CharacterCertificateLayout::compose).
--}}
@php
    $signatures = $images['signatures'] ?? [];
    $labels = $cert['signatories'] ?? [];
    $paragraphs = [...($cert['body'] ?? []), ...($cert['closing'] ?? [])];
@endphp
<div class="ccx ccx-{{ $cert['font_size'] ?? 'normal' }}">
    <div class="ccx-frame ccx-border-{{ $cert['border'] ?? 'none' }}">
        @if (! empty($cert['show_letterhead']) && $letterhead)
            @include('pdf.partials.letterhead', ['letterhead' => $letterhead])
        @else
            <div class="ccx-blank-head"></div>
        @endif

        <table class="ccx-meta">
            <tr>
                <td>{{ __('Certificate No.') }} <b>{{ ($cert['number'] ?? '') !== '' ? $cert['number'] : '—' }}</b></td>
                <td style="text-align: right;">{{ __('Admission No.') }} <b>{{ ($cert['admission_no'] ?? '') !== '' ? $cert['admission_no'] : '—' }}</b></td>
            </tr>
        </table>

        <div class="ccx-title">{{ $cert['title'] }}</div>

        <div class="ccx-text">
            @if (! empty($cert['show_photo']))
                <div class="ccx-photo">
                    @if (! empty($images['photo']))
                        <img src="{{ $images['photo'] }}" alt="">
                    @else
                        <span>{{ __('Photograph') }}</span>
                    @endif
                </div>
            @endif

            @foreach ($paragraphs as $lines)
                {{-- Joined with nothing between the runs, or "Riya ," would
                     print a space before its comma. Every run is escaped
                     (e()); the <b> and <br> are the only markup, and they are
                     this file's, never the school's. --}}
                <p>{!! collect($lines)->map(fn (array $runs) => collect($runs)->map(fn (array $run) => $run['bold'] ? '<b>'.e($run['text']).'</b>' : e($run['text']))->implode(''))->implode('<br>') !!}</p>
            @endforeach
        </div>

        <div class="ccx-place">
            @if (($cert['place'] ?? '') !== '')
                {{ __('Place') }}: {{ $cert['place'] }}<br>
            @endif
            {{ __('Date') }}: {{ ($cert['issue_date'] ?? '') !== '' ? $cert['issue_date'] : '—' }}
        </div>

        <table class="ccx-sign">
            <tr>
                @if (count($labels) === 1)
                    <td></td>
                @endif
                @foreach ($labels as $i => $label)
                    <td style="text-align: {{ $loop->last ? 'right' : 'left' }};">
                        <div class="ccx-sig">
                            <div class="ccx-sig-image">
                                @if (! empty($signatures[$i]))
                                    <img src="{{ $signatures[$i] }}" alt="">
                                @endif
                            </div>
                            <div class="ccx-rule">{{ $label }}</div>
                        </div>
                    </td>
                @endforeach
            </tr>
        </table>
    </div>
</div>
