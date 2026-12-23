@include('tickets::public.style')
@php($errors ??= new \Illuminate\Support\ViewErrorBag)
<div class="tickets">
    <h1>{{ $sale->title() }}</h1>
    @include('tickets::public.event')

    @if (session('tickets.problem'))
        <p class="notice problem" role="alert">{{ session('tickets.problem') }}
            @if (session('tickets.link'))<a href="{{ session('tickets.link') }}">{{ __('tickets::public.to_order') }}</a>@endif
        </p>
    @endif

    <form method="post" action="{{ route('tickets.sale.order', ['ticketSale' => $sale->uuid]) }}">
        @csrf
        <input type="hidden" name="total" value="{{ $quote->totalCent }}">
        @foreach ($quote->query() as $uuid => $quantity)
            <input type="hidden" name="t[{{ $uuid }}]" value="{{ $quantity }}">
        @endforeach

        @foreach (['name' => 'name', 'email' => 'email'] as $field => $autocomplete)
            <label for="tickets-{{ $field }}">{{ __('tickets::public.'.$field) }}</label>
            <input id="tickets-{{ $field }}" name="{{ $field }}" type="{{ $field === 'email' ? 'email' : 'text' }}" autocomplete="{{ $autocomplete }}" maxlength="191" required value="{{ old($field) }}"
                @if ($errors->has($field)) aria-invalid="true" aria-describedby="tickets-{{ $field }}-error" @endif>
            @if ($errors->has($field))<p class="error" id="tickets-{{ $field }}-error">{{ $errors->first($field) }}</p>@endif
        @endforeach
        <p class="small soft" style="margin-top:.5rem">{{ __('tickets::public.email_hint') }}</p>

        {{-- § 312j (2) BGB: what is ordered and what it costs, directly above the button. --}}
        <h2>{{ __('tickets::public.order_title') }}</h2>
        <ul class="lines" style="margin-top:.5rem">
            @foreach ($quote->lines as $line)
                <li>
                    <span class="grow">{{ $line['quantity'] }} × {{ $line['type']->name }}
                        @if ($line['type']->description)<small>{{ $line['type']->description }}</small>@endif
                        @if ($line['quantity'] > 1 && $line['type']->price_cent > 0)<small>{{ __('tickets::public.each', ['price' => $line['type']->price()]) }}</small>@endif
                    </span>
                    <span class="num">{{ $quote->lineTotal($line) }}</span>
                </li>
            @endforeach
        </ul>
        <p class="total"><span>{{ __('tickets::public.total') }}</span><span class="num">{{ $quote->total() }}</span></p>
        <p class="small soft">
            @if ($quote->totalCent > 0){{ $seller->tax_note ?: __('tickets::public.tax_included') }} {{ __('tickets::public.no_fees') }}@endif
            <a href="{{ $sale->url(['t' => $quote->query(), 'change' => 1]) }}">{{ __('tickets::public.change') }}</a>
        </p>

        <p class="small">{{ __('tickets::public.sold_by') }}: <strong>{{ $seller->name }}</strong>, {{ str_replace(["\r\n", "\n"], ', ', trim($seller->address)) }},
            <a href="mailto:{{ $seller->email }}">{{ $seller->email }}</a>@if ($seller->phone), {{ $seller->phone }}@endif</p>
        @if ($quote->totalCent > 0)<p class="small">{{ __('tickets::public.no_withdrawal') }}</p>@endif
        @if (config('tickets.terms_url') || config('tickets.privacy_url'))
            <p class="small">
                @if (config('tickets.terms_url'))<a href="{{ config('tickets.terms_url') }}" target="_blank" rel="noopener">{{ __('tickets::public.terms') }}</a>@endif
                @if (config('tickets.privacy_url'))<a href="{{ config('tickets.privacy_url') }}" target="_blank" rel="noopener">{{ __('tickets::public.privacy') }}</a>@endif
            </p>
        @endif

        {{-- § 312j (3) BGB: nothing but these words on the button of a paid order. --}}
        <button class="button" type="submit">{{ $quote->totalCent > 0 ? __('tickets::public.buy') : __('tickets::public.reserve') }}</button>
    </form>
</div>
