<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="#101012">
    <title>{{ __('tickets::public.door.title') }}: {{ $sale->title() }}</title>
    <style>
        :root { color-scheme: dark; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100dvh; background: #101012; color: #f4f4f5; font: 1.0625rem/1.4 system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; }
        main { max-width: 34rem; margin: 0 auto; padding: 1rem 1rem calc(2rem + env(safe-area-inset-bottom)); }
        header { display: flex; justify-content: space-between; gap: 1rem; align-items: start; }
        h1 { font-size: 1.125rem; margin: 0; }
        header p { margin: 0; color: #a1a1aa; font-size: .9rem; }
        #count { font-size: 1.5rem; font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap; text-align: right; }
        #count small { display: block; font-size: .8rem; font-weight: 400; color: #a1a1aa; }
        #camera { position: relative; margin: 1rem 0; aspect-ratio: 1; background: #1c1c1f; border-radius: 14px; overflow: hidden; display: grid; place-items: center; }
        #camera video { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
        #camera[data-on] #start { display: none; }
        #camera[data-on]::after { content: ''; position: absolute; inset: 18%; border: 3px solid rgb(255 255 255 / .8); border-radius: 14px; }
        /* The answer lies over the picture: whoever stands at the door looks
           there anyway. Colour, word and size all say the same. */
        #answer { position: absolute; inset: 0; z-index: 2; border: 0; padding: 1.25rem; display: grid; place-content: center; text-align: center; color: #fff; font: inherit; width: 100%; }
        #answer[hidden] { display: none; }
        #answer strong { font-size: 2.4rem; line-height: 1.1; display: block; }
        #answer span { display: block; font-size: 1.25rem; margin-top: .5rem; overflow-wrap: anywhere; }
        #answer[data-result=ok] { background: #15803d; }
        #answer[data-result=used] { background: #b45309; }
        #answer[data-result=unknown], #answer[data-result=other_date], #answer[data-result=cancelled], #answer[data-result=offline] { background: #b91c1c; }
        button { font: inherit; font-weight: 600; min-height: 48px; padding: .6rem 1.1rem; border-radius: 10px; border: 1px solid #52525b; background: #27272a; color: inherit; cursor: pointer; }
        button.go { background: #f4f4f5; color: #101012; border-color: #f4f4f5; }
        li button:disabled { opacity: .45; }
        :focus-visible { outline: 3px solid #fbbf24; outline-offset: 2px; }
        label { display: block; font-weight: 600; margin-bottom: .35rem; }
        input { width: 100%; font: inherit; min-height: 48px; padding: .6rem .8rem; border-radius: 10px; border: 1px solid #71717a; background: #1c1c1f; color: inherit; }
        ul { list-style: none; padding: 0; margin: .75rem 0 0; }
        li { display: flex; gap: 1rem; align-items: center; justify-content: space-between; padding: .75rem 0; border-bottom: 1px solid #2e2e33; }
        li span { min-width: 0; overflow-wrap: anywhere; }
        li small { display: block; color: #a1a1aa; }
        #hint { color: #a1a1aa; margin: .75rem 0 0; }
    </style>
</head>
<body>
<main id="door" data-urls="{{ json_encode($urls) }}" data-words="{{ json_encode(__('tickets::public.door')) }}">
    <header>
        <div>
            <h1>{{ $sale->title() }}</h1>
            <p>{{ $sale->when() }}</p>
            @if ($sale->occurrence->isCancelled())<p><strong>{{ __('tickets::public.cancelled') }}</strong></p>@endif
        </div>
        <div id="count" aria-live="polite"><span>{{ $count['in'] }} / {{ $count['all'] }}</span><small>{{ __('tickets::public.door.inside') }}</small></div>
    </header>

    <div id="camera">
        <video playsinline muted hidden></video>
        <button type="button" class="go" id="start">{{ __('tickets::public.door.start') }}</button>
        <button type="button" id="answer" role="alert" hidden></button>
    </div>

    <label for="term">{{ __('tickets::public.door.search') }}</label>
    <input id="term" type="search" autocomplete="off" autocapitalize="off" spellcheck="false">
    <p id="hint" role="status" hidden></p>
    <ul id="found"></ul>
    <noscript>{{ __('tickets::public.door.no_script') }}</noscript>
</main>
<script src="{{ $script }}" defer></script>
</body>
</html>
