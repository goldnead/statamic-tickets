{{--
    Travels with the content, so the pages look right inside a site's own layout
    too. Everything hangs on `.tickets`, fonts and colours are inherited, and
    three variables are there to be set by the site:
    --tickets-accent, --tickets-on-accent, --tickets-radius.
--}}
<style>
    .tickets { --accent: var(--tickets-accent, #18181b); --on-accent: var(--tickets-on-accent, #fff); --radius: var(--tickets-radius, 8px); --line: color-mix(in srgb, currentColor 18%, transparent); --soft: color-mix(in srgb, currentColor 68%, transparent); line-height: 1.5; }
    .tickets *, .tickets *::before { box-sizing: border-box; }
    .tickets h1 { font-size: clamp(1.4rem, 5vw, 1.9rem); line-height: 1.2; margin: 0 0 .5rem; text-wrap: balance; }
    .tickets h2 { font-size: 1.1rem; margin: 2rem 0 .5rem; }
    .tickets p { margin: 0 0 .75rem; }
    .tickets a { color: inherit; }
    .tickets .soft { color: var(--soft); }
    .tickets .small { font-size: .875rem; }
    .tickets .num { font-variant-numeric: tabular-nums; white-space: nowrap; }
    .tickets .lines { list-style: none; margin: 1.5rem 0 0; padding: 0; border-top: 1px solid var(--line); }
    .tickets .lines li { display: flex; gap: 1rem; align-items: center; justify-content: space-between; padding: .85rem 0; border-bottom: 1px solid var(--line); }
    .tickets .lines .grow { flex: 1; min-width: 0; }
    .tickets .lines small { display: block; color: var(--soft); }
    .tickets .total { display: flex; justify-content: space-between; align-items: baseline; font-size: 1.25rem; font-weight: 700; padding: 1rem 0 0; margin: 0; }
    .tickets label { display: block; font-weight: 600; margin: 1rem 0 .35rem; }
    .tickets input, .tickets select { width: 100%; font: inherit; color: inherit; background: transparent; padding: .7rem .8rem; border: 1px solid color-mix(in srgb, currentColor 55%, transparent); border-radius: var(--radius); }
    .tickets select { width: auto; min-width: 5rem; }
    .tickets [aria-invalid=true] { border-color: #b91c1c; }
    .tickets .error { color: #b91c1c; font-size: .9rem; margin: .35rem 0 0; }
    .tickets .button { display: block; width: 100%; margin: 1.5rem 0 0; padding: .95rem 1rem; font: inherit; font-weight: 700; text-align: center; text-decoration: none; cursor: pointer; color: var(--on-accent); background: var(--accent); border: 1px solid var(--accent); border-radius: var(--radius); }
    .tickets .button.plain { color: inherit; background: transparent; border-color: color-mix(in srgb, currentColor 40%, transparent); font-weight: 600; }
    .tickets :is(a, button, input, select):focus-visible { outline: 3px solid var(--accent); outline-offset: 2px; }
    .tickets .notice { padding: .85rem 1rem; margin: 1.25rem 0; border: 1px solid var(--line); border-radius: var(--radius); }
    .tickets .notice.problem { color: #7f1d1d; background: #fef2f2; border-color: #fecaca; }
    .tickets .codes { display: grid; gap: 1rem; margin: 1.5rem 0 0; padding: 0; list-style: none; }
    .tickets .codes li { display: flex; flex-wrap: wrap; gap: 1rem 1.5rem; align-items: center; padding: 1rem; border: 1px solid var(--line); border-radius: var(--radius); break-inside: avoid; }
    .tickets .codes svg { width: 12rem; height: 12rem; background: #fff; border-radius: 4px; }
    .tickets .codes .gone { opacity: .55; }
    .tickets address { font-style: normal; white-space: pre-line; }
    @media print { .tickets .button, .tickets .no-print { display: none; } .tickets .codes svg { width: 5cm; height: 5cm; } }
</style>
