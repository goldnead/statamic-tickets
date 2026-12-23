<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }}</title>
    <style>
        body { margin: 0; background: #f4f4f5; color: #18181b; font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; }
        main { max-width: 40rem; margin: 0 auto; padding: clamp(1rem, 5vw, 3.5rem) 1rem; }
        main > .tickets { background: #fff; border-radius: 12px; padding: clamp(1.25rem, 5vw, 2.5rem); }
        @media print { body { background: none; } main { padding: 0; } }
    </style>
</head>
<body>
<main>{!! $content !!}</main>
</body>
</html>
