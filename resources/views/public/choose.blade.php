@include('tickets::public.style')
@php($open = $sale->isOnSale() && $sale->free() > 0)
<div class="tickets">
    <h1>{{ $sale->title() }}</h1>
    @include('tickets::public.event')

    @if ($problem ??= session('tickets.problem'))
        <p class="notice problem" role="alert">{{ $problem }}
            @if (session('tickets.link'))<a href="{{ session('tickets.link') }}">{{ __('tickets::public.to_order') }}</a>@endif
        </p>
    @endif

    @if ($sale->occurrence->isCancelled())
        <p class="notice">{{ __('tickets::public.cancelled') }}</p>
    @elseif (! $sale->isOnSale())
        <p class="notice">
            @if ($sale->is_open && $sale->occurrence->presale_starts_at?->isFuture())
                {{ __('tickets::public.presale_from', ['when' => $sale->occurrence->presale_starts_at->setTimezone($sale->occurrence->effectiveTimezone())->translatedFormat(__('tickets::public.datetime_format'))]) }}
            @else
                {{ __('tickets::public.refused.closed') }}
            @endif
        </p>
    @elseif ($sale->free() === 0)
        <p class="notice">{{ __('tickets::public.refused.sold_out') }}</p>
    @endif

    @if ($open)
        <form method="get" action="{{ $sale->url() }}">
            <ul class="lines">
                @foreach ($sale->types->where('is_active', true) as $type)
                    @php($most = $type->setRelation('sale', $sale)->isOnSale() ? min($type->free(), $sale->maxPerOrder()) : 0)
                    <li>
                        <span class="grow">
                            <strong id="type-{{ $type->id }}">{{ $type->name }}</strong>
                            @if ($type->description)<small>{{ $type->description }}</small>@endif
                            @if ($most > 0 && $type->free() <= 10)<small>{{ __('tickets::public.left', ['count' => $type->free()]) }}</small>@endif
                        </span>
                        <span class="num">{{ $type->price() }}</span>
                        @if ($most > 0)
                            <select name="t[{{ $type->uuid }}]" aria-labelledby="type-{{ $type->id }}">
                                @for ($i = 0; $i <= $most; $i++)
                                    <option @selected((int) (is_scalar($wanted[$type->uuid] ?? 0) ? ($wanted[$type->uuid] ?? 0) : 0) === $i)>{{ $i }}</option>
                                @endfor
                            </select>
                        @else
                            <span class="soft">{{ $type->free() === 0 ? __('tickets::public.sold_out') : __('tickets::public.not_now') }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>
            <p class="small soft" style="margin-top:.75rem">{{ __('tickets::public.prices_total') }}</p>
            <button class="button" type="submit">{{ __('tickets::public.continue') }}</button>
        </form>
    @endif
</div>
