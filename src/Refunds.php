<?php

namespace Goldnead\Tickets;

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\RefundRequests;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Exceptions\RefundFailed;
use Goldnead\Tickets\Jobs\SendNotice;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Support\Seats;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Takes tickets back: the money first, then the ticket, then the seat.
 *
 * The transfer itself is done by statamic-payments. This class decides which
 * tickets belong to it, also when somebody refunds from the payments screen.
 */
class Refunds
{
    public function __construct(private Seats $seats) {}

    /**
     * Cancels tickets of one order and refunds what they cost.
     *
     * @param  list<int>|null  $ticketIds  Null for every ticket nobody has used.
     * @return int How many tickets were cancelled.
     *
     * @throws RefundFailed
     */
    public function cancel(Order $order, ?array $ticketIds = null): int
    {
        // Closed at the door from here on, so nobody walks in on a ticket whose
        // money is on its way back.
        $tickets = DB::transaction(function () use ($order, $ticketIds): Collection {
            Order::query()->whereKey($order->id)->lockForUpdate()->first();

            $tickets = $order->validTickets()->whereNull('checked_in_at')->whereNull('refund_requested_at')
                ->when($ticketIds !== null, fn ($query) => $query->whereKey($ticketIds))
                ->lockForUpdate()->get();

            Ticket::query()->whereKey($tickets->modelKeys())->update(['refund_requested_at' => Order::now()]);

            return $tickets;
        }, 3);

        // An overbooked order has no valid ticket, only money to give back.
        $everything = $order->status === OrderStatus::Overbooked;

        if ($tickets->isEmpty() && ! $everything) {
            return 0;
        }

        $payment = $order->payment();
        $paid = $everything
            ? $order->tickets()->where('price_cent', '>', 0)->get()->countBy('type_id')
            : $tickets->where('price_cent', '>', 0)->countBy('type_id');

        if ($paid->isNotEmpty()) {
            try {
                $this->giveMoneyBack($order, $payment, $paid->all());
            } catch (RefundFailed $e) {
                // Refused for certain: the tickets are good again. Otherwise
                // the provider may have sent the money, and they stay closed
                // until somebody has looked.
                if ($payment === null || ! app(RefundRequests::class)->pending($payment)) {
                    Ticket::query()->whereKey($tickets->modelKeys())->update(['refund_requested_at' => null]);
                }

                throw $e;
            }
        }

        $this->void($order, $tickets->modelKeys(), $paid->isEmpty() ? 'cancelled' : 'refunded');

        return $everything ? $order->tickets()->count() : $tickets->count();
    }

    /** @param array<int, int> $quantities type id => number */
    private function giveMoneyBack(Order $order, ?Payment $payment, array $quantities): void
    {
        $requests = app(RefundRequests::class);

        if ($payment === null || ! $requests->enabled($payment)) {
            throw new RefundFailed(__('tickets::cp.refund.not_possible'));
        }

        $uuids = DB::table('ticket_types')->whereIn('id', array_keys($quantities))->pluck('uuid', 'id');
        $selection = [];

        foreach ($quantities as $typeId => $quantity) {
            $item = $payment->items->firstWhere('product', BoxOffice::HANDLE.$uuids[$typeId]);

            if ($item === null) {
                throw new RefundFailed(__('tickets::cp.refund.not_possible'));
            }

            $selection[] = ['payment_item_id' => $item->id, 'quantity' => $quantity];
        }

        try {
            // Payments checks that the reader's brand owns the payment, and a
            // queued job reads for nobody.
            app('brand-context')->runFor($order->sale->brand_id, function () use ($requests, $payment, $selection): void {
                $requests->confirm($payment, $requests->preview($payment, $selection)['token']);
            });
        } catch (ValidationException|HttpException $e) {
            Log::error('statamic-tickets: a refund did not go through.', [
                'order' => $order->uuid, 'payment' => $payment->getKey(), 'exception' => $e->getMessage(),
            ]);

            throw new RefundFailed(__($requests->pending($payment)
                ? 'tickets::cp.refund.unclear'
                : 'tickets::cp.refund.refused'), previous: $e);
        }
    }

    /**
     * A refund that is booked, wherever it was started.
     *
     * From the ticket screen it names the tickets already marked. From the
     * payments screen it only knows how many of each kind, so the newest
     * unused ones go.
     *
     * @param  list<array{payment_item_id:int,quantity:int,amount_cent:int}>|null  $lines
     */
    public function refunded(Payment $payment, bool $isFull, ?array $lines): void
    {
        $order = $this->orderOf($payment);

        if ($order === null) {
            return;
        }

        if ($isFull) {
            if ($order->status === OrderStatus::Overbooked) {
                $order->forceFill(['status' => OrderStatus::Refunded])->save();
            }

            $this->void($order, $order->validTickets()->pluck('id')->all(), 'refunded');

            return;
        }

        if ($lines === null) {
            // An amount without a ticket, from the provider's own dashboard. A
            // goodwill gesture is possible, so the tickets stay good.
            Log::notice('statamic-tickets: part of an order was refunded without naming tickets; they stay valid.', ['order' => $order->uuid]);

            return;
        }

        // Counted over all refunds of the item and not only this one: the same
        // notice can arrive twice and must not cancel a second ticket.
        $refunded = DB::table('payment_refunds')->where('payment_id', $payment->getKey())
            ->whereNull('reversed_at')->whereNotNull('lines')->pluck('lines')
            ->flatMap(fn (string $json): array => (array) json_decode($json, true, flags: JSON_THROW_ON_ERROR))
            ->groupBy('payment_item_id')->map(fn (Collection $rows) => $rows->sum('quantity'));

        foreach ($refunded as $itemId => $quantity) {
            $uuid = str_replace(BoxOffice::HANDLE, '', (string) $payment->items->firstWhere('id', $itemId)?->product);
            $tickets = $order->tickets()->whereHas('type', fn ($query) => $query->where('uuid', $uuid))->get();
            $missing = $quantity - $tickets->where('status', TicketStatus::Cancelled)->where('cancel_reason', 'refunded')->count();

            if ($missing > 0) {
                $this->void($order, $tickets->where('status', TicketStatus::Valid)
                    ->sortByDesc(fn (Ticket $ticket) => [$ticket->refund_requested_at !== null, $ticket->checked_in_at === null, $ticket->id])
                    ->take($missing)->modelKeys(), 'refunded');
            }
        }
    }

    /** The bank took the money back. The tickets go with it. */
    public function chargedBack(Payment $payment): void
    {
        if ($order = $this->orderOf($payment)) {
            $this->void($order, $order->validTickets()->pluck('id')->all(), 'chargeback');
        }
    }

    private function orderOf(Payment $payment): ?Order
    {
        $uuid = $payment->meta['ticket_order'] ?? null;

        return is_string($uuid) ? Order::query()->where('uuid', $uuid)->first() : null;
    }

    /**
     * Makes tickets worthless and puts their seats back on sale. Tickets that
     * already are stay as they are, so it can run twice.
     *
     * @param  list<int>  $ticketIds
     */
    private function void(Order $order, array $ticketIds, string $reason): void
    {
        $count = DB::transaction(function () use ($order, $ticketIds, $reason): int {
            Order::query()->whereKey($order->id)->lockForUpdate()->first();

            $tickets = $order->validTickets()->whereKey($ticketIds)->lockForUpdate()->get();

            if ($tickets->isEmpty()) {
                return 0;
            }

            Ticket::query()->whereKey($tickets->modelKeys())->update([
                'status' => TicketStatus::Cancelled->value,
                'cancelled_at' => Order::now(),
                'cancel_reason' => $reason,
                'refund_requested_at' => null,
            ]);

            $this->seats->give($order->sale_id, $tickets->countBy('type_id')->all());

            return $tickets->count();
        }, 3);

        if ($count > 0) {
            SendNotice::dispatch($order->id, $reason, null, ['count' => $count]);
        }
    }
}
