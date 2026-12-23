{{-- Why a report card could not be printed, as a plain page - never a stack trace. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ __('Report card') }}</title>
</head>
<body style="font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; margin: 40px; color: #1f2328;">
    <h1 style="font-size: 18px; margin: 0 0 8px;">{{ __('The report card could not be printed') }}</h1>
    <p style="font-size: 14px; margin: 0;">{{ $message }}</p>
</body>
</html>
