<?php

namespace Goldnead\Tickets\Http\Controllers;

use Goldnead\BrandContext\Scopes\BrandScope;
use Goldnead\Tickets\Door;
use Goldnead\Tickets\Models\Sale;
use Goldnead\Tickets\Models\Ticket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Check-in on a phone. The signed address is checked by the route; that the
 * link has not been replaced and the concert is not long over is checked here.
 */
class DoorController extends Controller
{
    public function __construct(private Door $door) {}

    public function show(string $ticketSale, string $version): Response
    {
        $sale = $this->find($ticketSale, $version);

        // Not Page::show(): a camera page needs the whole screen and none of
        // the site's menu around it.
        return response()->view('tickets::public.door', [
            'sale' => $sale,
            'count' => $this->door->count($sale),
            'script' => route('tickets.door.script', ['v' => substr((string) md5_file(self::SCRIPT), 0, 8)]),
            'urls' => [
                'scan' => $sale->doorUrl('tickets.door.scan'),
                'search' => $sale->doorUrl('tickets.door.search'),
                'admit' => $sale->doorUrl('tickets.door.admit'),
                'undo' => $sale->doorUrl('tickets.door.undo'),
            ],
        ])->withHeaders([
            'X-Statamic-Uncacheable' => 'true',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    public function scan(Request $request, string $ticketSale, string $version): JsonResponse
    {
        $sale = $this->find($ticketSale, $version);

        return $this->answer($sale, $this->door->scan($sale, $request->string('code')->limit(500, '')->toString()));
    }

    public function admit(Request $request, string $ticketSale, string $version): JsonResponse
    {
        $sale = $this->find($ticketSale, $version);

        return $this->answer($sale, $this->door->admit($this->ticket($sale, $request)));
    }

    public function undo(Request $request, string $ticketSale, string $version): JsonResponse
    {
        $sale = $this->find($ticketSale, $version);
        $ticket = $this->ticket($sale, $request);

        // The check-in on the screen. Another phone may have taken it back
        // since, and the guest has come in for real.
        return $this->answer($sale, $ticket->checked_in_at?->getTimestamp() === $request->integer('since')
            ? $this->door->undo($ticket)
            : $this->door->now($ticket));
    }

    public function search(Request $request, string $ticketSale, string $version): JsonResponse
    {
        $sale = $this->find($ticketSale, $version);

        return $this->answer($sale, ['tickets' => $this->door->search($sale, $request->string('term')->limit(100, '')->toString())]);
    }

    private const SCRIPT = __DIR__.'/../../../resources/dist-door/door.js';

    public function script(): BinaryFileResponse
    {
        // The address carries a hash of the file, so it can be kept for long.
        return response()->file(self::SCRIPT, [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }

    /** @param array<string, mixed> $data */
    private function answer(Sale $sale, array $data): JsonResponse
    {
        return response()->json($data + ['count' => $this->door->count($sale)])->header('Cache-Control', 'no-store');
    }

    private function ticket(Sale $sale, Request $request): Ticket
    {
        // Through the sale: the link for one concert opens no other.
        return $sale->tickets()->with('order.sale', 'type')->findOrFail($request->integer('ticket'));
    }

    private function find(string $uuid, string $version): Sale
    {
        $sale = Sale::query()->withoutGlobalScope(BrandScope::class)->with('occurrence')->where('uuid', $uuid)->firstOrFail();

        abort_unless((int) $version === $sale->door_version && $sale->doorIsOpen(), 403, __('tickets::public.door.closed'));

        return $sale;
    }
}
