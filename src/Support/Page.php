<?php

namespace Goldnead\Tickets\Support;

use Illuminate\Http\Response;
use Statamic\View\View;

/** The public pages: the addon's content inside its own layout or the site's. */
class Page
{
    /** @param array<string, mixed> $data */
    public static function show(string $view, string $title, array $data = [], int $status = 200): Response
    {
        $content = view('tickets::public.'.$view, $data + ['title' => $title])->render();
        $layout = config('tickets.layout');

        $html = is_string($layout) && $layout !== ''
            // Statamic only puts a layout around an Antlers template, hence the wrapper.
            ? View::make('tickets::public.wrapper', ['title' => $title, 'tickets_page' => $content])->layout($layout)->render()
            : view('tickets::public.layout', ['title' => $title, 'content' => $content])->render();

        return response($html, $status)->withHeaders([
            // Seat numbers, names and codes. Not for the static cache, not for a
            // proxy, not for the browser's back button on a shared computer.
            'X-Statamic-Uncacheable' => 'true',
            'Cache-Control' => 'private, no-store',
            // The address of an order is its key.
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
