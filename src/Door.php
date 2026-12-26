<?php

namespace Goldnead\Tickets;

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Sale;
use Goldnead\Tickets\Models\Ticket;
use Illuminate\Support\Facades\DB;

/**
 * Lets people in. Every ticket once.
 */
class Door
{
    public function __construct(private Refunds $refunds) {}

    /** @return array<string, mixed> What the phone at the door shows. */
    public function scan(Sale $sale, string $scanned): array
    {
        // Whatever the code sits in: bare, or at the end of an address.
        preg_match('/(?<![0-9a-f])[0-9a-f]{32}(?![0-9a-f])/', strtolower($scanned), $match);

        $ticket = $match === [] ? null : Ticket::query()->with('order.sale', 'type')->where('code', $match[0])->first();

        if ($ticket === null) {
            return ['result' => 'unknown'];
        }

        if ($ticket->sale_id !== $sale->id) {
            return ['result' => 'other_date', 'detail' => $ticket->order->sale->title().', '.$ticket->order->sale->when()];
        }

        return $this->admit($ticket);
    }

    /** @return array<string, mixed> */
    public function admit(Ticket $ticket): array
    {
        $admitted = DB::transaction(function () use ($ticket): bool {
            // A refund asked for a second ago on the payments screen counts. The
            // payment is held until the ticket is used, so none can slip in.
            if ($ticket->order->payment_id !== null) {
                $this->refunds->follow($ticket->order->payment_id);
            }

            // Two phones at two doors, one ticket: the database lets one of them win.
            return Ticket::query()->whereKey($ticket->id)
                ->where('status', TicketStatus::Valid->value)
                ->whereNull('refund_requested_at')->whereNull('checked_in_at')
                ->update(['checked_in_at' => Order::now()]) === 1;
        }, 3);

        $ticket->refresh();

        return [
            'result' => match (true) {
                $admitted => 'ok',
                ! $ticket->admits() => 'cancelled',
                default => 'used',
            },
        ] + $this->describe($ticket);
    }

    /** For the wrong tap in the list. */
    public function undo(Ticket $ticket): void
    {
        DB::transaction(function () use ($ticket): void {
            $payment = Payment::query()->withoutGlobalScopes()->lockForUpdate()->find($ticket->order->payment_id);
            $ticket->forceFill(['checked_in_at' => null])->save();

            // A used ticket outlives its refund. This one is not used any more.
            if ($payment !== null) {
                $this->refunds->catchUp($payment);
            }
        }, 3);
    }

    /**
     * Tickets by the buyer's name, e-mail address or order number, for when the camera is no help.
     *
     * @return list<array<string, mixed>>
     */
    public function search(Sale $sale, string $term): array
    {
        $term = trim($term);

        // Two letters at least, so the link cannot be used to page through
        // everybody. What SQL reads as "anything" is not a letter.
        if (mb_strlen(str_replace(['\\', '%', '_', ' '], '', $term)) < 2) {
            return [];
        }

        $like = '%'.str_replace(['\\', '%'], '', $term).'%';
        $number = preg_match('/^[0-9a-f]{6,8}$/i', $term) === 1 ? strtolower($term).'%' : null;

        return $sale->tickets()->with('order.sale', 'type')
            ->where('status', TicketStatus::Valid->value)
            ->whereHas('order', fn ($query) => $query
                ->whereLike('name', $like)
                ->orWhereLike('email', $like)
                ->when($number, fn ($query) => $query->orWhere('uuid', 'like', $number)))
            ->orderBy('order_id')->orderBy('id')->limit(30)->get()
            ->map(fn (Ticket $ticket) => $this->describe($ticket))->all();
    }

    /** @return array{in: int, all: int} */
    public function count(Sale $sale): array
    {
        $valid = $sale->tickets()->where('status', TicketStatus::Valid->value);

        return ['in' => (clone $valid)->whereNotNull('checked_in_at')->count(), 'all' => $valid->count()];
    }

    /** @return array<string, mixed> */
    private function describe(Ticket $ticket): array
    {
        $sale = $ticket->order->sale;

        return [
            'id' => $ticket->id,
            'name' => $ticket->order->name ?? '',
            'type' => $ticket->type->name,
            'code' => $ticket->shortCode(),
            'admits' => $ticket->admits(),
            'checked_in' => $ticket->checked_in_at?->copy()->setTimezone($sale->occurrence->effectiveTimezone())->format('H:i'),
        ];
    }
}
