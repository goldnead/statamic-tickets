<p>
    <strong>{{ $sale->when() }}</strong>
    @if ($place = $sale->occurrence->locationLine())<br>{{ $place }}@endif
</p>
@if ($sale->note)<p class="soft">{!! nl2br(e($sale->note)) !!}</p>@endif
