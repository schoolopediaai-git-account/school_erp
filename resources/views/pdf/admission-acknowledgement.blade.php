{{--
    The acknowledgement an applicant downloads after submitting: the
    application number, what was sent, and the document checklist. Aadhaar
    is masked (AdmissionPdfService::display).

    $letterhead, $application, $session, $rows, $documents, $resumeUrl
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Acknowledgement :no', ['no' => $application->application_no]) }}</title>
    <style>
        @page { margin: 12mm 14mm 16mm 14mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 9px; color: #1f2328; line-height: 1.35; }
        table { width: 100%; border-collapse: collapse; }
        .title { margin: 4px 0 8px; padding: 5px 0; border-top: 1px solid #1f2328; border-bottom: 1px solid #1f2328;
            text-align: center; font-size: 12.5px; font-weight: bold; letter-spacing: .14em; text-transform: uppercase; }
        .head td { width: 25%; padding: 3px 0; vertical-align: top; }
        .k { font-size: 7px; color: #5f6770; text-transform: uppercase; letter-spacing: .06em; }
        .v { font-weight: bold; font-size: 10px; }
        .no { font-size: 13px; }
        h2 { margin: 10px 0 3px; padding: 3px 6px; background: #362419; color: #ffffff; font-size: 8.5px; letter-spacing: .12em; text-transform: uppercase; }
        .rows td { padding: 2.5px 4px; border-bottom: 1px solid #e3e5e8; vertical-align: top; }
        .rows .l { width: 42%; color: #3a4048; }
        .docs th { text-align: left; font-size: 7px; letter-spacing: .08em; text-transform: uppercase; color: #5f6770; border-bottom: 1px solid #1f2328; padding: 3px 4px; }
        .docs td { border-bottom: 1px solid #e3e5e8; padding: 3px 4px; }
        .yes { color: #1b6e3a; font-weight: bold; }
        .no-doc { color: #b3261e; font-weight: bold; }
        .note { margin-top: 10px; padding: 6px; background: #f3efe6; font-size: 8.5px; color: #3a4048; }
        .link { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 7.5px; word-break: break-all; }
    </style>
</head>
<body>
    @include('pdf.partials.letterhead', ['letterhead' => $letterhead])

    <div class="title">{{ __('Admission application — acknowledgement') }}</div>

    <table class="head">
        <tr>
            <td><span class="k">{{ __('Application no.') }}</span><br><span class="v no">{{ $application->application_no }}</span></td>
            <td><span class="k">{{ __('Session') }}</span><br><span class="v">{{ $session ?? '—' }}</span></td>
            <td><span class="k">{{ __('Status') }}</span><br><span class="v">{{ \App\Models\AdmissionApplication::statusLabel($application->status) }}</span></td>
            <td><span class="k">{{ __('Submitted on') }}</span><br><span class="v">{{ ($application->submitted_at ?? $application->created_at)?->timezone('Asia/Kolkata')->format('d/m/Y H:i') }}</span></td>
        </tr>
    </table>

    @foreach ($rows as $heading => $items)
        <h2>{{ $heading }}</h2>
        <table class="rows">
            @foreach ($items as $item)
                <tr><td class="l">{{ $item['label'] }}</td><td>{{ $item['value'] }}</td></tr>
            @endforeach
        </table>
    @endforeach

    <div style="page-break-inside: avoid;">
    <h2>{{ __('Documents') }}</h2>
    <table class="docs">
        <tr><th>{{ __('Document') }}</th><th style="width: 18%;">{{ __('Needed') }}</th><th style="width: 18%;">{{ __('Received') }}</th></tr>
        @foreach ($documents as $doc)
            <tr>
                <td>{{ $doc['label'] }}</td>
                <td>{{ $doc['required'] ? __('Required') : __('Optional') }}</td>
                <td>@if ($doc['attached'])<span class="yes">{{ __('Yes') }}</span>@else<span class="no-doc">{{ __('No') }}</span>@endif</td>
            </tr>
        @endforeach
    </table>
    </div>

    <div class="note">
        {{ __('Keep this acknowledgement. Quote the application number when you contact the school. Bring the original documents when you are called.') }}
        @if ($resumeUrl)
            <br>{{ __('See the status of your application at:') }} <span class="link">{{ $resumeUrl }}</span>
        @endif
    </div>
</body>
</html>
