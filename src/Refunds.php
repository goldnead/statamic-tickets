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
use Throwable;

/**
 * Takes tickets back: the money first, then the ticket, then the seat.
 *
 * The transfer itself is done by statamic-payments. This class decides which
 * tickets belong to it, also when somebody refunds from the payments screen.
 *
 * Between "please refund" and "refunded" lie days with most providers. In that
 * time a ticket carries `refund_requested_at`: it no longer opens the door, and
 * its seat is not sold again. One of two things ends it. The refund is booked
 * and {@see self::refunded()} cancels the ticket, or it comes to nothing and
 * {@see self::reopen()} makes it good again.
 */
class Refunds
{
    /** Minutes. As long as payments waits for an answer before it allows another try. */
    private const PATIENCE = 15;

    public function __construct(private Seats $seats) {}

    /**
     * Cancels tickets of one order and refunds what they cost.
     *
     * @param  list<int>|null  $ticketIds  Null for every ticket nobody has used.
     * @return int How many tickets are cancelled, or will be once the money is back.
     *
     * @throws RefundFailed
     */
    public function cancel(Order $order, ?array $ticketIds = null): int
    {
        // Closed at the door from here on, so nobody walks in on a ticket whose
        // money is on its way back.
        $tickets = DB::transaction(function () use ($order, $ticketIds): Collection {
            Order::query()->whereKey($order->id)->lockForUpdate()->first();

            // One at a time. Payments does not take a second one either, and
            // this way every ticket that is marked belongs to the same refund.
            if ($this->isUnderWay($order)) {
                throw new RefundFailed(__('tickets::cp.refund.under_way'));
            }

            $tickets = $order->validTickets()->whereNull('checked_in_at')
                ->when($ticketIds !== null, fn ($query) => $query->whereKey($ticketIds))
                ->lockForUpdate()->get();

            Ticket::query()->whereKey($tickets->modelKeys())->update(['refund_requested_at' => Order::now()]);

            return $tickets;
        }, 3);

        // An overbooked order has no valid ticket, only money to give back.
        $concerned = $order->status === OrderStatus::Overbooked ? $order->tickets()->get() : $tickets;
        $paid = $concerned->where('price_cent', '>', 0)->countBy('type_id')->all();

        if ($paid === []) {
            $this->void($order, $tickets->modelKeys(), 'cancelled');

            return $tickets->count();
        }

        $payment = $order->payment();

        try {
            // The tickets are cancelled by refunded(), which payments calls when
            // the money is booked: before this returns, or in a day or two.
            $this->giveMoneyBack($order, $payment, $paid);
        } catch (Throwable $e) {
            $unclear = $this->isAsked($payment);

            Log::error('statamic-tickets: a refund did not go through.', [
                'order' => $order->uuid, 'payment' => $order->payment_id, 'unclear' => $unclear, 'exception' => $e->getMessage(),
            ]);

            // Without a request at the provider no money has moved, and the
            // tickets are good again. With one it may have, and they stay
            // closed until the provider answers or somebody asks again.
            if (! $unclear) {
                Ticket::query()->whereKey($tickets->modelKeys())->update(['refund_requested_at' => null]);
                $order->flag('refund_failed');
            }

            throw $e instanceof RefundFailed ? $e
                : new RefundFailed(__($unclear ? 'tickets::cp.refund.unclear' : 'tickets::cp.refund.refused'), previous: $e);
        }

        return $concerned->count();
    }

    /** Whether a refund of this order has been asked for and not been answered yet. */
    public function isUnderWay(Order $order): bool
    {
        $payment = $order->payment();

        return ($payment !== null && app(RefundRequests::class)->pending($payment))
            || $order->tickets()->where('refund_requested_at', '>=', Order::now()->subMinutes(self::PATIENCE))->exists();
    }

    /** Whether payments has a request open, however old. While it has, the money may be gone. */
    private function isAsked(?Payment $payment): bool
    {
        return $payment !== null && DB::table('payment_refund_requests')->where('payment_id', $payment->getKey())->exists();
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

        // Payments checks that the reader's brand owns the payment, and a
        // queued job reads for nobody.
        app('brand-context')->runFor($order->sale->brand_id, function () use ($requests, $payment, $selection): void {
            $requests->confirm($payment, $requests->preview($payment, $selection)['token']);
        });
    }

    /**
     * Cancels what has been refunded so far, wherever the refund was started.
     *
     * Looks at all refunds of the payment and not only at the latest: the same
     * notice can arrive twice and must not cancel a second ticket.
     */
    public function refunded(Payment $payment): void
    {
        $order = $this->orderOf($payment);

        if ($order === null || $payment->refunded_cent <= 0) {
            return;
        }

        $isFull = $payment->refunded_cent >= $payment->amount_cent;

        if (! $this->paysFor($payment, $order)) {
            // Paid twice, and this is the payment that was one too many.
            if ($isFull && $order->problem === 'paid_twice') {
                $order->flag(null);
            }

            return;
        }

        if (str_starts_with((string) $order->problem, 'refund_')) {
            $order->flag(null);
        }

        if ($order->status === OrderStatus::Overbooked) {
            if ($isFull) {
                $order->forceFill(['status' => OrderStatus::Refunded])->save();
            }

            return;
        }

        $named = DB::table('payment_refunds')->where('payment_id', $payment->getKey())
            ->whereNull('reversed_at')->whereNotNull('lines')->pluck('lines')
            ->flatMap(fn (string $json): array => (array) json_decode($json, true, flags: JSON_THROW_ON_ERROR));

        if ($named->sum('amount_cent') < $payment->refunded_cent) {
            if ($isFull) {
                $this->void($order, $order->validTickets()->pluck('id')->all(), 'refunded');

                return;
            }

            // An amount without a ticket, from the provider's own dashboard. A
            // goodwill gesture is possible, so the tickets stay good.
            Log::notice('statamic-tickets: part of an order was refunded without naming tickets; they stay valid.', ['order' => $order->uuid]);
        }

        $this->void($order, $this->ticketsFor($order, $payment, $named->groupBy('payment_item_id')
            ->map(fn (Collection $rows): int => (int) $rows->sum('quantity'))), 'refunded');
    }

    /**
     * The tickets behind refunded items of a payment, minus those cancelled before.
     *
     * From the ticket screen they are marked. From the payments screen it is only
     * known how many of each kind, so the newest unused ones go.
     *
     * @param  Collection<int|string, int>  $refunded  payment item id => number
     * @return list<int>
     */
    private function ticketsFor(Order $order, Payment $payment, Collection $refunded): array
    {
        $all = $order->tickets()->with('type')->get();
        $valid = $all->where('status', TicketStatus::Valid);
        $gone = collect();

        foreach ($refunded as $itemId => $quantity) {
            $product = $payment->items->firstWhere('id', $itemId)?->product;
            $isMeant = fn (Ticket $ticket): bool => BoxOffice::HANDLE.$ticket->type->uuid === $product;
            $missing = $quantity - $all->filter($isMeant)->where('cancel_reason', 'refunded')->count();

            $gone = $gone->concat($valid->filter($isMeant)
                ->sortByDesc(fn (Ticket $ticket) => [$ticket->refund_requested_at?->getTimestamp() ?? 0, $ticket->checked_in_at === null, $ticket->id])
                ->take(max(0, $missing)));
        }

        // Free tickets are on no refund. The ones chosen together with these go
        // with them.
        $mark = $gone->max('refund_requested_at');

        return $gone->concat($mark === null ? [] : $valid
            ->filter(fn (Ticket $ticket) => $ticket->price_cent === 0 && $ticket->refund_requested_at?->equalTo($mark)))
            ->pluck('id')->all();
    }

    /**
     * A refund that was booked has failed after all, a closed account for
     * example. The tickets are cancelled and their seats perhaps sold again, so
     * a person has to decide how the money gets back.
     */
    public function reversed(Payment $payment): void
    {
        $order = $this->orderOf($payment);

        if ($order === null || ! $this->paysFor($payment, $order)) {
            return;
        }

        if ($order->status === OrderStatus::Refunded) {
            $order->forceFill(['status' => OrderStatus::Overbooked])->save();
        }

        $this->report($order, 'refund_came_back');
    }

    /** The bank took the money back. The tickets go with it. */
    public function chargedBack(Payment $payment): void
    {
        $order = $this->orderOf($payment);

        if ($order !== null && $this->paysFor($payment, $order)) {
            $this->void($order, $order->validTickets()->pluck('id')->all(), 'chargeback');
        }
    }

    /**
     * Every minute: tickets whose refund came to nothing are good again.
     *
     * Payments drops its request when the provider says no, and says nothing
     * about it. A request that is gone without the ticket being cancelled is
     * one that failed.
     *
     * @return int How many orders.
     */
    public function reopen(): int
    {
        $isOld = fn ($query) => $query->where('status', TicketStatus::Valid->value)
            ->where('refund_requested_at', '<', Order::now()->subMinutes(self::PATIENCE));
        $reopened = 0;

        Order::query()->whereHas('tickets', $isOld)->eachById(function (Order $order) use ($isOld, &$reopened): void {
            if (! $this->isAsked($order->payment()) && $order->tickets()->where($isOld)->update(['refund_requested_at' => null]) > 0) {
                $this->report($order, 'refund_failed');
                $reopened++;
            }
        });

        return $reopened;
    }

    /** Shown in the Control Panel until somebody has dealt with it, and sent to the seller. */
    private function report(Order $order, string $problem): void
    {
        $order->flag($problem);
        SendNotice::dispatch($order->id, $problem.'_seller', $order->sale->seller->email);
    }

    private function orderOf(Payment $payment): ?Order
    {
        $uuid = $payment->meta['ticket_order'] ?? null;

        return is_string($uuid) ? Order::query()->where('uuid', $uuid)->first() : null;
    }

    /** False for the second payment of an order that was paid twice. */
    private function paysFor(Payment $payment, Order $order): bool
    {
        return $order->payment_id === null || (int) $order->payment_id === (int) $payment->getKey();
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
            $this->seats->hold($order->sale_id);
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
