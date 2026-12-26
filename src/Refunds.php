<?php

namespace Goldnead\Tickets;

use Closure;
use Goldnead\StatamicPayments\Contracts\RefundGateway;
use Goldnead\StatamicPayments\Contracts\RefundHistory;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Brands;
use Goldnead\StatamicPayments\Support\Gateways;
use Goldnead\StatamicPayments\Support\RefundRequests;
use Goldnead\StatamicPayments\Support\Refunds as Bookings;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Exceptions\RefundFailed;
use Goldnead\Tickets\Jobs\SendNotice;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Support\Seats;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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

    /** Why a ticket is cancelled whose money is here again, and the mark on its order. */
    private const CAME_BACK = 'refund_came_back';

    /** The money is gone and the guest is inside. */
    private const USED = 'used_and_refunded';

    /** The bank took back a part, the tickets are gone, and the seller still has the rest. */
    private const REST = 'rest_owed';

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
        [$payment, $tickets] = DB::transaction(function () use ($order, $ticketIds): array {
            Order::query()->whereKey($order->id)->lockForUpdate()->first();

            // One at a time. Payments does not take a second one either, and
            // this way every ticket that is marked belongs to the same refund.
            if ($this->isUnderWay($order)) {
                throw new RefundFailed(__('tickets::cp.refund.under_way'));
            }

            // Looked at before the tickets, and not again. If somebody refunds
            // on the payments screen from here on, payments sees that ours is
            // out of date and refuses, instead of sending the money twice.
            $payment = $order->payment();

            $tickets = $order->validTickets()->whereNull('checked_in_at')
                ->when($ticketIds !== null, fn ($query) => $query->whereKey($ticketIds))
                ->lockForUpdate()->get();

            Ticket::query()->whereKey($tickets->modelKeys())->update(['refund_requested_at' => Order::now()]);

            return [$payment, $tickets];
        }, 3);

        // An overbooked order has no valid ticket, only money to give back.
        $isOverbooked = $order->status === OrderStatus::Overbooked;
        $concerned = $isOverbooked ? $order->tickets()->get() : $tickets;
        $paid = $concerned->where('price_cent', '>', 0)->countBy('type_id')->all();

        if ($isOverbooked && $payment !== null) {
            // A part of it may be back already, from the payments screen.
            $back = $this->perType($order, $payment, $this->bookedLines($payment));
            $paid = array_filter(Arr::map($paid, fn (int $quantity, int $typeId): int => $quantity - $back->get($typeId, 0)), fn (int $quantity) => $quantity > 0);
        }

        if ($paid === []) {
            $this->void($order, $tickets->modelKeys(), 'cancelled');

            return $tickets->count();
        }

        $token = null;

        try {
            // The tickets are cancelled by refunded(), which payments calls when
            // the money is booked: before this returns, or in a day or two.
            $this->giveMoneyBack($order, $payment, $paid, $token);
        } catch (Throwable $e) {
            // The money is booked and the tickets are gone. Whatever failed came
            // after that, or somebody else refunded them in the same moment.
            if ($order->refresh()->status === OrderStatus::Refunded
                || ($tickets->isNotEmpty() && $order->validTickets()->whereKey($tickets->modelKeys())->doesntExist())) {
                report($e);

                return $concerned->count();
            }

            // With a request at the provider the money may have moved, and the
            // tickets stay closed until it answers or somebody asks again.
            $unclear = $token !== null && DB::table('payment_refund_requests')->where('token', $token)->exists();
            // Without one it has not. If payments refused because of another
            // refund, that one is still open and nobody has to look.
            $isOther = ! $unclear && $this->takeMarksOff($tickets, $payment);

            Log::error('statamic-tickets: a refund did not go through.', [
                'order' => $order->uuid, 'payment' => $order->payment_id, 'unclear' => $unclear, 'exception' => $e->getMessage(),
            ]);

            if (! $unclear && ! $isOther) {
                $order->flag('refund_failed');
            }

            throw match (true) {
                $unclear => new RefundFailed(__('tickets::cp.refund.unclear'), previous: $e),
                $isOther => new RefundFailed(__('tickets::cp.refund.under_way'), previous: $e),
                $e instanceof RefundFailed => $e,
                default => new RefundFailed(__('tickets::cp.refund.refused'), previous: $e),
            };
        }

        return $concerned->count();
    }

    /**
     * These tickets were chosen for a refund that never got to the provider.
     *
     * @param  Collection<int, Ticket>  $tickets  As they were before they were marked.
     * @return bool Whether another refund of the same payment is open. Marks from before belong to that one and stay.
     */
    private function takeMarksOff(Collection $tickets, ?Payment $payment): bool
    {
        return DB::transaction(function () use ($tickets, $payment): bool {
            if ($payment !== null) {
                Payment::query()->withoutGlobalScopes()->whereKey($payment->getKey())->lockForUpdate()->value('id');
            }

            $isOther = $this->isAsked($payment);

            foreach ($tickets as $ticket) {
                Ticket::query()->whereKey($ticket->id)->where('status', TicketStatus::Valid->value)
                    ->update(['refund_requested_at' => $isOther ? $ticket->refund_requested_at : null]);
            }

            if ($isOther && $payment !== null) {
                $this->follow($payment->id);
            }

            return $isOther;
        }, 3);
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

    /**
     * @param  array<int, int>  $quantities  type id => number
     * @param  string|null  $token  Set to what payments knows this refund by, before it is asked for.
     */
    private function giveMoneyBack(Order $order, ?Payment $payment, array $quantities, ?string &$token): void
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
        app('brand-context')->runFor($order->sale->brand_id, function () use ($requests, $payment, $selection, &$token): void {
            $token = $requests->preview($payment, $selection)['token'];
            $requests->confirm($payment, $token);
        });
    }

    /**
     * What has become of the money by now, for tickets that have just become
     * good. The caller holds the payment.
     */
    public function catchUp(Payment $payment): void
    {
        $this->refunded($payment);

        if ($payment->charged_back_at !== null) {
            $this->chargedBack($payment);
        }
    }

    /**
     * Closes the door for every ticket of this payment whose money is gone or
     * on its way back, as of now.
     *
     * Payments notes a refund or a chargeback first and tells us afterwards, so
     * there is a moment in between, and a server can break off in it. Inside a
     * transaction the payment is held until its end: nothing slips in before
     * the ticket is used.
     */
    public function closeDoor(int $paymentId): void
    {
        DB::transaction(function () use ($paymentId): void {
            $payment = Payment::query()->withoutGlobalScopes()->lockForUpdate()->find($paymentId);

            if ($payment === null) {
                return;
            }

            if ($payment->charged_back_at !== null || ($payment->refunded_cent > 0 && $payment->refunded_cent >= $payment->amount_cent)) {
                $this->catchUp($payment);
            }

            $this->follow($paymentId);
        }, 3);
    }

    /** Every minute: tickets still open although all of their money is gone, because nobody told us. */
    public function recover(): void
    {
        $gone = Payment::query()->withoutGlobalScopes()->where(fn ($query) => $query->whereNotNull('charged_back_at')
            ->orWhere(fn ($query) => $query->where('refunded_cent', '>', 0)->whereColumn('refunded_cent', '>=', 'amount_cent')));

        // A free ticket may outlive the refund of the others.
        Order::query()->where('status', OrderStatus::Paid->value)->whereIn('payment_id', $gone->select('id'))
            ->whereHas('tickets', fn ($query) => $query->where('status', TicketStatus::Valid->value)->whereNull('checked_in_at')->where('price_cent', '>', 0))
            ->eachById(function (Order $order): void {
                try {
                    $this->closeDoor((int) $order->payment_id);
                } catch (Throwable $e) {
                    // One that fails must not keep the others waiting.
                    report($e);
                }
            });
    }

    /**
     * The wrong tap at the door is taken back. A used ticket outlives its
     * refund, but this one was never used, so it goes the way of its money.
     */
    public function undone(Ticket $ticket): void
    {
        DB::transaction(function () use ($ticket): void {
            $this->seats->hold($ticket->sale_id);
            $order = Order::query()->whereKey($ticket->order_id)->lockForUpdate()->firstOrFail();
            Ticket::query()->whereKey($ticket->id)->update(['checked_in_at' => null]);
            $reason = Ticket::query()->whereKey($ticket->id)->lockForUpdate()->value('cancel_reason');

            if ($reason === null) {
                return;
            }

            $this->void($order, [$ticket->id], $reason);

            if ($order->validTickets()->whereNotNull('cancel_reason')->doesntExist()) {
                $this->settle($order, self::USED);
            }
        }, 3);
    }

    /**
     * Cancels what has been refunded so far, wherever the refund was started.
     *
     * Looks at all refunds of the payment and not only at the latest: the same
     * notice can arrive twice and must not cancel a second ticket.
     */
    public function refunded(Payment $payment): void
    {
        if ($payment->refunded_cent > 0) {
            $this->withOrderOf($payment, fn (Order $order) => $this->cancelRefunded($order, $payment));
        }
    }

    private function cancelRefunded(Order $order, Payment $payment): void
    {
        $isFull = $payment->refunded_cent >= $payment->amount_cent;

        if (! $this->paysFor($payment, $order)) {
            // Paid twice, and this is the payment that was one too many.
            if ($isFull) {
                $this->settle($order, 'paid_twice');
            }

            return;
        }

        if ($order->status === OrderStatus::Overbooked) {
            if ($isFull) {
                $this->isRepaid($order);
            }

            return;
        }

        $lines = $this->bookedLines($payment);
        $isNamed = $lines->sum('amount_cent') >= $payment->refunded_cent;

        if (! $isNamed && ! $isFull) {
            // An amount without a ticket, from the provider's own dashboard. A
            // goodwill gesture is possible, so the tickets stay good.
            Log::notice('statamic-tickets: part of an order was refunded without naming tickets; they stay valid.', ['order' => $order->uuid]);
        }

        $ids = $isFull && ! $isNamed
            ? $order->tickets()->pluck('id')->all()
            : $this->ticketsFor($order, $this->perType($order, $payment, $lines));

        $paidOut = $order->tickets()->whereKey($ids)->where('cancel_reason', self::CAME_BACK)->update(['cancel_reason' => 'refunded']);
        $this->void($order, $ids, 'refunded');
        // An amount without a ticket that came back is on no ticket. Only a
        // person knows when that one is dealt with.
        $this->settle($order, 'refund_failed', $paidOut > 0 ? self::CAME_BACK : '');
    }

    /** Somebody has dealt with the problem by hand. */
    public function done(Order $order): void
    {
        if ($order->problem === self::CAME_BACK) {
            // Paid some other way. Not "refunded": the next refund of the
            // payment is for another ticket and must not find this one counted.
            $order->tickets()->where('cancel_reason', self::CAME_BACK)->update(['cancel_reason' => 'cancelled']);
        }

        $this->settle($order, (string) $order->problem);
    }

    /**
     * The tickets behind refunded items, minus those that went for it before.
     *
     * From the ticket screen they are marked. From the payments screen it is only
     * known how many of each kind: first come those that are still owed because
     * an earlier refund came back, then the newest unused ones.
     *
     * @param  Collection<int, int>  $refunded  type id => number
     * @return list<int>
     */
    private function ticketsFor(Order $order, Collection $refunded): array
    {
        $all = $order->tickets()->lockForUpdate()->get();
        $gone = collect();

        foreach ($refunded as $typeId => $quantity) {
            $ofType = $all->where('type_id', $typeId);

            $gone = $gone->concat($ofType
                ->filter(fn (Ticket $ticket) => $ticket->cancel_reason === self::CAME_BACK
                    || ($ticket->status === TicketStatus::Valid && $ticket->cancel_reason === null))
                ->sortByDesc(fn (Ticket $ticket) => [
                    $ticket->refund_requested_at?->getTimestamp() ?? 0,
                    $ticket->cancel_reason === self::CAME_BACK,
                    $ticket->checked_in_at === null,
                    $ticket->id,
                ])
                ->take(max(0, $quantity - $ofType->where('cancel_reason', 'refunded')->count())));
        }

        // Free tickets are on no refund. The ones chosen together with these go
        // with them.
        $mark = $gone->max('refund_requested_at');

        return $gone->concat($mark === null ? [] : $all
            ->filter(fn (Ticket $ticket) => $ticket->price_cent === 0 && $ticket->refund_requested_at?->equalTo($mark)))
            ->pluck('id')->all();
    }

    /** @return Collection<int, array{payment_item_id: int, quantity: int, amount_cent: int}> what every booked refund says it was for */
    private function bookedLines(Payment $payment): Collection
    {
        return DB::table('payment_refunds')->where('payment_id', $payment->getKey())
            ->whereNull('reversed_at')->whereNotNull('lines')->pluck('lines')
            ->flatMap(fn (string $json): array => (array) json_decode($json, true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * @param  Collection<int, array{payment_item_id: int, quantity: int, amount_cent: int}>  $lines
     * @return Collection<int, int> type id => number
     */
    private function perType(Order $order, Payment $payment, Collection $lines): Collection
    {
        $types = DB::table('ticket_types')->where('sale_id', $order->sale_id)->pluck('id', 'uuid');

        return $lines->groupBy('payment_item_id')->mapWithKeys(fn (Collection $rows, int|string $itemId): array => [
            (int) $types->get(Str::after((string) $payment->items->firstWhere('id', $itemId)?->product, BoxOffice::HANDLE)) => (int) $rows->sum('quantity'),
        ]);
    }

    /**
     * A refund that was booked has failed after all, a closed account for
     * example. The tickets are cancelled and their seats perhaps sold again, so
     * a person has to decide how the money gets back.
     */
    public function reversed(Payment $payment): void
    {
        $this->withOrderOf($payment, function (Order $order) use ($payment): void {
            if (! $this->paysFor($payment, $order)) {
                return;
            }

            if ($order->status === OrderStatus::Refunded) {
                $order->forceFill(['status' => OrderStatus::Overbooked])->save();
            }

            // More tickets are cancelled now than money has gone back for. Those
            // are remembered, or the next refund would count them as its own.
            $paidFor = $this->perType($order, $payment, $this->bookedLines($payment));

            foreach ($order->tickets()->where('cancel_reason', 'refunded')->where('price_cent', '>', 0)->get()->groupBy('type_id') as $typeId => $tickets) {
                $unpaid = $tickets->sortByDesc('cancelled_at')->take(max(0, $tickets->count() - $paidFor->get($typeId, 0)))->pluck('id');
                Ticket::query()->whereKey($unpaid)->where('status', TicketStatus::Cancelled->value)->update(['cancel_reason' => self::CAME_BACK]);
                // The guest was there and the seller has the money again.
                Ticket::query()->whereKey($unpaid)->where('status', TicketStatus::Valid->value)->update(['cancel_reason' => null]);
            }

            $this->report($order, self::CAME_BACK);
        });
    }

    /** The bank took the money back. The tickets go with it. */
    public function chargedBack(Payment $payment): void
    {
        $this->withOrderOf($payment, function (Order $order) use ($payment): void {
            if (! $this->paysFor($payment, $order)) {
                return;
            }

            // A bank can take back a part. The rest is still owed.
            $taken = (int) DB::table('payment_chargebacks')->where('payment_id', $payment->getKey())->sum('amount_cent');
            $rest = $payment->amount_cent - $payment->refunded_cent - $taken;

            if ($order->status === OrderStatus::Overbooked && $rest <= 0) {
                $this->isRepaid($order);
            }

            $cancelled = $this->void($order, $order->validTickets()->pluck('id')->all(), 'chargeback');

            if ($rest <= 0) {
                $this->settle($order, self::REST);
            } elseif ($cancelled > 0 && $taken > 0 && $rest > (int) $order->validTickets()->sum('price_cent')) {
                // Payments refunds nothing after a chargeback, so a person has to.
                $order->flag(self::REST);
            }
        });
    }

    /** An overbooked order whose money is with the buyer again. */
    private function isRepaid(Order $order): void
    {
        $order->forceFill(['status' => OrderStatus::Refunded])->save();
        $this->settle($order, 'refund_failed', self::CAME_BACK);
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

    /**
     * A refund asked for on the payments screen closes the door for its tickets
     * as well. Every minute for all of them, so that the lists say so, and at
     * the door for the one that is being scanned.
     *
     * Tickets marked before count as its own, and only what is missing is added.
     *
     * @param  int|null  $only  The payment to look at.
     */
    public function follow(?int $only = null): void
    {
        foreach ($only === null ? DB::table('payment_refund_requests')->pluck('payment_id') : [$only] as $paymentId) {
            DB::transaction(function () use ($paymentId): void {
                // Held, so that the refund is not booked between the two looks
                // and then counted in both.
                $payment = Payment::query()->withoutGlobalScopes()->lockForUpdate()->find($paymentId);
                $lines = DB::table('payment_refund_requests')->where('payment_id', $paymentId)->value('lines');
                $order = Order::query()->where('payment_id', $paymentId)->where('status', OrderStatus::Paid->value)->first();

                if ($payment === null || $lines === null || $order === null) {
                    return;
                }

                $lines = $this->bookedLines($payment)->concat((array) json_decode($lines, true, flags: JSON_THROW_ON_ERROR));

                $order->validTickets()->whereKey($this->ticketsFor($order, $this->perType($order, $payment, $lines)))
                    ->whereNull('refund_requested_at')->whereNull('checked_in_at')
                    ->update(['refund_requested_at' => Order::now()]);
            }, 3);
        }
    }

    /**
     * Every hour: asks the provider what became of open refunds.
     *
     * Its notices tell most of the time. One that is lost must not leave a
     * ticket closed for ever.
     *
     * @return int How many.
     */
    public function ask(): int
    {
        $asked = 0;
        $open = DB::table('payment_refund_requests')->where('created_at', '<', now()->subMinutes(self::PATIENCE))
            ->whereIn('payment_id', Order::query()->whereNotNull('payment_id')->select('payment_id'))->get();

        foreach ($open as $request) {
            try {
                $payment = Payment::query()->withoutGlobalScopes()->findOrFail($request->payment_id);
                $gateway = app(Gateways::class)->for($payment);

                if (! $gateway instanceof RefundGateway || ! $gateway instanceof RefundHistory) {
                    continue;
                }

                $history = $gateway->refundsFor($gateway->refundTarget((string) $payment->provider_id), true);
                $bookings = app(Bookings::class);

                // Under the brand of the payment, like a notice from the provider:
                // others on this site listen as well.
                Brands::runFor((int) $payment->brand_id, function () use ($history, $bookings, $payment): void {
                    foreach ($history as $refund) {
                        match (true) {
                            $refund['failed'] ?? false => $bookings->releaseFailed($payment, $refund),
                            $refund['pending'] ?? false => null,
                            default => $bookings->fromProvider($payment, $refund),
                        };
                    }
                });

                // The provider never heard of it, so no money has moved. Payments
                // drops such a request as well, but only when somebody tries again.
                if (! in_array($request->token, array_column($history, 'token'), true)) {
                    DB::table('payment_refund_requests')->where('token', $request->token)->whereNull('reference')->delete();
                }

                $asked++;
            } catch (Throwable $e) {
                // One that fails must not keep the others waiting.
                report($e);
            }
        }

        return $asked;
    }

    /**
     * Takes a mark off the order when it was one of these, and puts it back
     * while a refund that came back is still owed.
     */
    private function settle(Order $order, string ...$problems): void
    {
        if (! in_array($order->problem, $problems, true)) {
            return;
        }

        $order->flag(null);

        if ($order->tickets()->where('cancel_reason', self::CAME_BACK)->exists()) {
            $order->flag(self::CAME_BACK);
        }
    }

    /** Shown in the Control Panel until somebody has dealt with it, and sent to the seller. */
    private function report(Order $order, string $problem): void
    {
        $order->flag($problem);
        SendNotice::tell($order->id, $problem.'_seller', $order->sale->seller->email);
    }

    /**
     * Does something with the order a payment is for, if there is one.
     *
     * The sale is held first, then the order, then its tickets: the same way
     * round as everywhere else, or two would wait for each other.
     *
     * @param  Closure(Order): void  $do
     */
    private function withOrderOf(Payment $payment, Closure $do): void
    {
        $uuid = Order::uuidIn($payment);
        $saleId = $uuid === null ? null : Order::query()->where('uuid', $uuid)->value('sale_id');

        if ($saleId === null) {
            return;
        }

        DB::transaction(function () use ($uuid, $saleId, $do): void {
            $this->seats->hold($saleId);
            $do(Order::query()->where('uuid', $uuid)->lockForUpdate()->firstOrFail());
        }, 3);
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
     * So does a ticket somebody has come in on. The seat is not free, whatever
     * became of the money. The ticket remembers the reason, and a person has to
     * know: once, so that a mark somebody has taken off does not come back.
     *
     * @param  list<int>  $ticketIds
     * @return int How many are cancelled.
     */
    private function void(Order $order, array $ticketIds, string $reason): int
    {
        $count = DB::transaction(function () use ($order, $ticketIds, $reason): int {
            $this->seats->hold($order->sale_id);
            Order::query()->whereKey($order->id)->lockForUpdate()->first();

            [$used, $tickets] = $order->validTickets()->whereKey($ticketIds)->lockForUpdate()->get()
                ->partition(fn (Ticket $ticket) => $ticket->checked_in_at !== null);

            if (Ticket::query()->whereKey($used->modelKeys())->whereNull('cancel_reason')
                ->update(['cancel_reason' => $reason, 'refund_requested_at' => null]) > 0) {
                $order->flag(self::USED);
            }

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
            SendNotice::tell($order->id, $reason, null, ['count' => $count]);
        }

        return $count;
    }
}
