<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
</head>
<body style="margin:0;padding:24px 12px;background:#f4f4f5;color:#18181b;font-family:-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:16px;line-height:1.5">
<div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:12px;padding:28px 24px">
    <p style="margin:0 0 12px">{{ $name ? __('tickets::mail.hello', ['name' => $name]) : __('tickets::mail.hello_nobody') }}</p>
    @yield('content')
    <p style="margin:24px 0">
        <a href="{{ $order->url() }}" style="display:inline-block;background:#18181b;color:#ffffff;text-decoration:none;font-weight:700;padding:12px 20px;border-radius:8px">{{ __('tickets::mail.to_order') }}</a>
    </p>
    @unless ($isForSeller ?? false)<p style="margin:0 0 12px">{{ __('tickets::mail.questions') }}</p>@endunless
    <p style="margin:20px 0 0;padding-top:16px;border-top:1px solid #e4e4e7;color:#52525b;font-size:14px">
        {{ __('tickets::public.your_order') }} {{ $order->number() }}, {{ __('tickets::public.total') }}: {{ $order->total() }}@if ($order->total_cent > 0). {{ $seller->tax_note ?: __('tickets::public.tax_included') }}@endif<br>
        {{ __('tickets::public.sold_by') }}: {{ $seller->name }}, {{ str_replace(["\r\n", "\n"], ', ', trim($seller->address)) }}, {{ $seller->email }}@if ($seller->phone), {{ $seller->phone }}@endif
    </p>
</div>
</body>
</html>
