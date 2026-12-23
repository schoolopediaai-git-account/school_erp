{{--
    Late books as a PDF (L-14) - the list on Library -> Late books, as the
    filters leave it, to hand to a class teacher. Drawn from the same rows
    the screen shows (Livewire\Library\OverdueBooks::row()).
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Late books') }}</title>
    <style>
        @page { margin: 10mm 10mm 12mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 8.5px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }
        .school { text-align: center; }
        .school .name { font-size: 14px; font-weight: bold; }
        .school .line { font-size: 7.5px; color: #5f6770; margin-top: 1px; }
        .band { margin-top: 6px; padding: 4px 0; border-top: 1px solid #1f2328; border-bottom: 1px solid #1f2328; text-align: center; font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: .08em; }
        .period { text-align: center; font-size: 8px; color: #5f6770; margin-top: 3px; }
        .grid { margin-top: 10px; }
        .grid th { text-align: left; font-weight: bold; background: #faf8f5; padding: 4px; border-bottom: 1px solid #1f2328; }
        .grid td { padding: 4px; border-bottom: 1px solid #e6e2dc; vertical-align: top; }
        .grid .n { white-space: nowrap; }
        .grid .muted { color: #5f6770; }
        .alert { font-weight: bold; }
        .empty { margin-top: 14px; text-align: center; color: #5f6770; }
        .foot { margin-top: 8px; font-size: 7px; color: #8b9096; }
    </style>
</head>
<body>
{{-- The school's print header image (Settings → School details) when it has one, else the header made from the details. --}}
@if (! empty($letterheadImage))
    @include('pdf.partials.header-image', ['image' => $letterheadImage, 'width' => 277, 'max' => 30, 'alt' => $school?->name])
@else
    <div class="school">
        <div class="name">{{ $school?->name }}</div>
        @foreach ($letterhead as $line)
            <div class="line">{{ $line }}</div>
        @endforeach
    </div>
@endif

<div class="band">{{ __('Late books') }} · {{ $library->name }}</div>
<div class="period">{{ $filters }} · {{ __('as on :date', ['date' => $on->format('d/m/Y')]) }} · {{ trans_choice('{0}no books|{1}1 book|[2,*]:count books', count($rows), ['count' => count($rows)]) }}</div>

@if ($rows === [])
    <p class="empty">{{ __('No book is late.') }}</p>
@else
<table class="grid">
    <thead>
        <tr>
            <th>#</th>
            <th>{{ __('Name') }}</th>
            <th>{{ __('Member ID') }}</th>
            <th>{{ __('Class') }}</th>
            <th>{{ __('Book') }}</th>
            <th>{{ __('Book number') }}</th>
            <th>{{ __('Given on') }}</th>
            <th>{{ __('Return by') }}</th>
            <th>{{ __('Days late') }}</th>
            <th>{{ __('Phone') }}</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($rows as $row)
            <tr>
                <td class="n muted">{{ $loop->iteration }}</td>
                <td>{{ $row['name'] }}</td>
                <td class="n">{{ $row['member_id'] ?? '—' }}</td>
                <td class="n">{{ $row['class'] ?? '—' }}</td>
                <td>{{ $row['book'] }}</td>
                <td class="n">{{ $row['accession_no'] }}</td>
                <td class="n">{{ $row['issued_on'] }}</td>
                <td class="n">{{ $row['due_on'] }}</td>
                <td class="n {{ $row['band'] === 'alert' ? 'alert' : '' }}">{{ $row['days'] }} · {{ $row['band_label'] }}</td>
                <td class="n">{{ $row['phone'] ? '+91 '.$row['phone'] : '—' }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
@endif

<div class="foot">{{ __('Printed :when', ['when' => now()->timezone('Asia/Kolkata')->format('d/m/Y H:i')]) }}</div>
</body>
</html>
