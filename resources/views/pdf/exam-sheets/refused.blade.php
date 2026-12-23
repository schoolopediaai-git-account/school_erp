{{-- Why a sheet could not be printed - a sentence, never a stack trace. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Sheet not printed') }}</title>
    <style>
        body { margin: 0; padding: 48px 16px; background: #faf8f5; color: #1f2328; font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; }
        main { max-width: 560px; margin: 0 auto; border-top: 2px solid #8a4b1f; padding-top: 16px; }
        h1 { margin: 0 0 8px; font-size: 13px; letter-spacing: .08em; text-transform: uppercase; font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; }
        p { margin: 0 0 16px; font-size: 16px; line-height: 1.5; }
        small { color: #5f6770; }
    </style>
</head>
<body>
<main>
    <h1>{{ __('This sheet was not printed') }}</h1>
    <p>{{ $message }}</p>
    <small>{{ __('Go back to Exam reports, change the choices and print again.') }}</small>
</main>
</body>
</html>
