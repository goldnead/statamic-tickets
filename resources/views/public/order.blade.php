@include('tickets::public.style')
@php($status = $order->status->value)
@php($zone = $sale->occurrence->effectiveTimezone())
@php($isOff = $sale->occurrence->isCancelled())
<div class="tickets">
    <h1>{{ $sale->title() }}</h1>
    @include('tickets::public.event')

    @if ($isOff)<p class="notice problem">{{ __('tickets::public.cancelled') }}</p>@endif

    @if ($status === 'paid')
        @if ($order->tickets->contains(fn ($ticket) => $ticket->isGood()))
            <p>{{ $order->email ? __('tickets::public.status.paid', ['email' => $order->email]) : '' }} {{ __('tickets::public.show_codes') }}</p>
        @endif
        <ul class="codes">
            @foreach ($order->tickets as $ticket)
                <li @class(['gone' => ! $ticket->admits()])>
                    @if ($ticket->isGood())<span role="img" aria-label="{{ __('tickets::public.code_for', ['type' => $ticket->type->name]) }}">{!! \Goldnead\Tickets\Support\Qr::svg($ticket->code) !!}</span>@endif
                    <span>
                        <strong>{{ $ticket->type->name }}</strong><br>
                        {{ $order->name }}<br>
                        <span class="soft num">{{ $ticket->shortCode() }}</span>
                        @if (! $ticket->admits())<br>{{ __('tickets::public.ticket_gone') }}
                        @elseif ($ticket->checked_in_at)<br>{{ __('tickets::public.checked_in', ['time' => $ticket->checked_in_at->copy()->setTimezone($zone)->format('H:i')]) }}@endif
                    </span>
                </li>
            @endforeach
        </ul>
        @if ($order->tickets->contains(fn ($ticket) => $ticket->isGood()))
            <button class="button plain" type="button" onclick="window.print()">{{ __('tickets::public.print') }}</button>
        @endif
        <p class="small no-print" style="margin-top:1rem"><a href="{{ route('statamic.events.occurrence', ['uuid' => $sale->occurrence->uuid]) }}">{{ __('tickets::public.calendar') }}</a></p>
    @else
        <p class="notice" role="status">{{ __('tickets::public.'.($isOff ? 'status_off.' : 'status.').$status, ['time' => $order->expires_at?->copy()->setTimezone($zone)->format('H:i')]) }}</p>
        @if ($status === 'held')
            {{-- The provider's notice can take a moment longer than the buyer's way back. --}}
            <meta http-equiv="refresh" content="5">
            @if ($payUrl && ! $isOff)<a class="button plain" href="{{ $payUrl }}">{{ __('tickets::public.pay') }}</a>@endif
        @elseif ($status === 'released' && ! $isOff)
            <a class="button" href="{{ $sale->url() }}">{{ __('tickets::public.again') }}</a>
        @endif
    @endif

    <h2>{{ __('tickets::public.your_order') }} {{ $order->number() }}</h2>
    <p>{{ __('tickets::public.total') }}: {{ $order->total() }}@if ($order->total_cent > 0). {{ $seller->tax_note ?: __('tickets::public.tax_included') }}@endif</p>
    <p class="small">{{ __('tickets::public.sold_by') }}: {{ $seller->name }}, {{ str_replace(["\r\n", "\n"], ', ', trim($seller->address)) }},
        <a href="mailto:{{ $seller->email }}">{{ $seller->email }}</a>@if ($seller->phone), {{ $seller->phone }}@endif</p>
</div>
