@extends('tickets::mail.layout')

@section('content')
    <p style="margin:0 0 12px">{{ trans_choice('tickets::mail.tickets.body', $tickets->count(), ['event' => $sale->title()]) }}</p>
    <p style="margin:0 0 12px"><strong>{{ $sale->when() }}</strong>@if ($place = $sale->occurrence->locationLine())<br>{{ $place }}@endif</p>
    @if ($sale->note)<p style="margin:0 0 12px">{!! nl2br(e($sale->note)) !!}</p>@endif

    @foreach ($tickets as $ticket)
        <div style="margin:16px 0;padding:16px;border:1px solid #d4d4d8;border-radius:8px;text-align:center">
            <img src="{{ $message->embedData(\Goldnead\Tickets\Support\Qr::png($ticket->code), 'ticket-'.$ticket->shortCode().'.png', 'image/png') }}" width="240" height="240" alt="{{ __('tickets::mail.tickets.alt', ['type' => $ticket->type->name]) }}" style="display:block;margin:0 auto 8px">
            <strong>{{ $ticket->type->name }}</strong><br>
            <span style="color:#52525b;font-size:14px">{{ $ticket->shortCode() }}</span>
        </div>
    @endforeach

    <p style="margin:0 0 12px;color:#52525b;font-size:14px">{{ __('tickets::mail.tickets.keep') }} {{ __('tickets::mail.tickets.no_images') }}</p>
@endsection
