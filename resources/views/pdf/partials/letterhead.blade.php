{{--
    The letterhead at the top of every printed PDF (App\Support\Printing\
    Letterhead): the school's own print header image when it has uploaded
    one, else a header made from its details. $letterhead, $aside (optional,
    printed at the right of the made header).
--}}
@if ($letterhead['image'])
    <div style="margin-bottom: 8px; text-align: center;">
        <img src="{{ $letterhead['image'] }}" style="width: 100%; max-height: 120px;" alt="{{ $letterhead['name'] }}">
    </div>
@else
    <table style="width: 100%; border-collapse: collapse; border-bottom: 2px solid #8a4b1f; margin-bottom: 8px;">
        <tr>
            @if ($letterhead['logo'])
                <td style="width: 76px; padding: 0 10px 8px 0; vertical-align: middle;">
                    <img src="{{ $letterhead['logo'] }}" style="max-width: 68px; max-height: 68px;" alt="">
                </td>
            @endif
            <td style="padding-bottom: 8px; vertical-align: middle; text-align: {{ $letterhead['logo'] ? 'left' : 'center' }};">
                <div style="font-size: 19px; font-weight: bold; letter-spacing: .02em; color: #1f2328;">{{ $letterhead['name'] }}</div>
                @foreach ($letterhead['lines'] as $line)
                    <div style="font-size: 9.5px; color: #5f6770; margin-top: 2px;">{{ $line }}</div>
                @endforeach
            </td>
            @isset($aside)
                <td style="padding-bottom: 8px; vertical-align: top; text-align: right; font-size: 9.5px; color: #5f6770; white-space: nowrap;">{{ $aside }}</td>
            @endisset
        </tr>
    </table>
@endif
