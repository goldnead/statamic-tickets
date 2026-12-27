<?php

namespace Goldnead\Tickets;

use Closure;
use Goldnead\StatamicPayments\Contracts\RefundGateway;
use Goldnead\StatamicPayments\Contracts\RefundHistory;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Brands;
use Goldnead\StatamicPayments\Support\Gateways;
use Goldnead\StatamicPayments\Support\Money;
use Goldnead\StatamicPayments\Support\RefundRequests;
use Goldnead\StatamicPayments\Support\Refunds as Bookings;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Exceptions\RefundFailed;
use Goldnead\Tickets\Jobs\SendNotice;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Sale;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Support\Seats;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use stdClass;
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

    /** Why a ticket is gone, or was used for nothing: the bank took the money. */
    private const BANK = 'chargeback';

    /** The money is gone and the guest is inside. */
    private const USED = 'used_and_refunded';

    /** The bank took back a part, the tickets are gone, and the seller still has the rest. */
    private const REST = 'rest_owed';

    /** The seller has the money of a payment that was one too many. */
    private const TWICE = 'paid_twice';

    public function __construct(private Seats $seats) {}

    /**
     * Cancels tickets of one order and refunds what they cost.
     *
     * @param  list<int>|null  $ticketIds  Null for every ticket nobody has used.
     * @return int How many tickets are cancelled, or will be once the money is back.
     *
     * @throws RefundFailed Also when one of the chosen tickets has been used or cancelled in the meantime. Then none of them is touched.
     */
    public function cancel(Order $order, ?array $ticketIds = null): int
    {
        $count = $this->lock($order)->get(fn (): int => $this->cancelNow($order, $ticketIds));

        return $count === false ? throw new RefundFailed(__('tickets::cp.refund.under_way')) : $count;
    }

    /**
     * Held while a refund is on its way to the provider. Payments notes it down
     * only after it has read the provider's list, and until then nobody may say
     * that they have paid the same money by hand.
     *
     * Two minutes, longer than those requests can take. After a crash it opens
     * by itself.
     *
     * ponytail: as good as the cache. Several servers need one they share.
     */
    private function lock(Order $order): Lock
    {
        return Cache::lock('statamic-tickets.refund.'.$order->uuid, 120);
    }

    /** @param list<int>|null $ticketIds */
    private function cancelNow(Order $order, ?array $ticketIds): int
    {
        $this->clearUp($order);

        // Closed at the door from here on, so nobody walks in on a ticket whose
        // money is on its way back.
        [$order, $payment, $tickets] = DB::transaction(function () use ($order, $ticketIds): array {
            // Looked at before the tickets, and not again. If somebody refunds
            // on the payments screen from here on, payments sees that ours is
            // out of date and refuses, instead of sending the money twice.
            $payment = $this->hold($order->payment_id);
            // As it is now. In a refund for many orders it was loaded long ago,
            // and somebody may have paid it by hand since.
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            // One at a time, however old the other one is. Payments does not
            // take a second one either, and this way every ticket that is
            // marked belongs to the same refund.
            if ($this->hasToWait($order)) {
                throw new RefundFailed(__('tickets::cp.refund.'.($this->isUnderWay($order) ? 'under_way' : 'unclear')));
            }

            $tickets = $order->validTickets()->whereNull('checked_in_at')
                ->when($ticketIds !== null, fn ($query) => $query->whereKey($ticketIds))
                ->lockForUpdate()->get();

            // Somebody has come in on one of them since they were chosen, or it
            // is cancelled. All or nothing, so that nobody has to guess.
            if ($ticketIds !== null && $tickets->count() < count(array_unique($ticketIds))) {
                throw new RefundFailed(__('tickets::cp.refund.changed'));
            }

            Ticket::query()->whereKey($tickets->modelKeys())->update(['refund_requested_at' => Order::now()]);

            return [$order, $payment, $tickets];
        }, 3);

        // An overbooked order has no valid ticket, only money to give back.
        $isOverbooked = $order->status === OrderStatus::Overbooked;
        $concerned = $isOverbooked ? $order->tickets()->get() : $tickets;
        $paid = $concerned->where('price_cent', '>', 0)->countBy('type_id')->all();

        if ($isOverbooked && $payment !== null) {
            // A part of it may be back already, from the payments screen.
            $back = $this->perType($order, $payment, $this->bookings($payment)->flatten(1));
            $paid = array_filter(Arr::map($paid, fn (int $quantity, int $typeId): int => $quantity - $back->get($typeId, 0)), fn (int $quantity) => $quantity > 0);
        }

        if ($paid === []) {
            $this->void($order, $tickets->modelKeys(), 'cancelled');
            ! $tickets->contains('refund_failed', true) || $this->settleFailed($order);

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
            $isOther = ! $unclear && $this->takeMarksOff($order, $tickets, $payment);

            Log::error('statamic-tickets: a refund did not go through.', [
                'order' => $order->uuid, 'payment' => $order->payment_id, 'unclear' => $unclear, 'exception' => $e->getMessage(),
            ]);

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
     * An earlier refund nobody got an answer to is looked up before anybody
     * chooses again. Its money belongs to the tickets that were chosen then.
     *
     * @throws RefundFailed
     */
    private function clearUp(Order $order): void
    {
        $open = $order->payment_id === null ? null : DB::table('payment_refund_requests')->where('payment_id', $order->payment_id)
            ->whereNull('reference')->where('created_at', '<', now()->subMinutes(self::PATIENCE))->first();

        if ($open === null) {
            return;
        }

        try {
            $this->askAbout($open);
        } catch (Throwable $e) {
            throw new RefundFailed(__('tickets::cp.refund.unclear'), previous: $e);
        }

        $order->refresh();
    }

    /** The payment, for as long as the transaction lasts. Always before the sale, the order and the tickets. */
    private function hold(?int $paymentId): ?Payment
    {
        return $paymentId === null ? null : Payment::query()->withoutGlobalScopes()->lockForUpdate()->find($paymentId);
    }

    /**
     * These tickets were chosen for a refund that never got to the provider.
     * With their marks goes the only trace of it, so the order says so at once.
     *
     * @param  Collection<int, Ticket>  $tickets  As they were before they were marked.
     * @return bool Whether another refund of the same payment is open. Marks from before belong to that one and stay, and nobody has to look.
     */
    private function takeMarksOff(Order $order, Collection $tickets, ?Payment $payment): bool
    {
        return DB::transaction(function () use ($order, $tickets, $payment): bool {
            $isOther = $this->isAsked($this->hold($payment?->id));

            if (! $isOther) {
                $order->flag('refund_failed');
            }

            foreach ($tickets as $ticket) {
                Ticket::query()->whereKey($ticket->id)->where('status', TicketStatus::Valid->value)
                    ->update($isOther ? ['refund_requested_at' => $ticket->refund_requested_at] : ['refund_requested_at' => null, 'refund_failed' => true]);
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

    /** Whether an earlier refund of this order keeps the next one waiting. */
    public function hasToWait(Order $order): bool
    {
        return $this->isUnderWay($order) || $this->isAsked($order->payment());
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

        if ($payment === null || $this->isChargedBack($payment) || ! $requests->enabled($payment)) {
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

        if ($this->isChargedBack($payment)) {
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
    public function closeDoor(?int $paymentId): void
    {
        DB::transaction(function () use ($paymentId): void {
            $payment = $this->hold($paymentId);

            if ($payment === null) {
                return;
            }

            if ($this->isChargedBack($payment) || ($payment->refunded_cent > 0 && $payment->refunded_cent >= $payment->amount_cent)) {
                $this->catchUp($payment);
            }

            $this->follow($paymentId);
        }, 3);
    }

    /** Every minute: orders that have not heard that all of their money is gone, or the rest of it, because nobody told us. */
    public function recover(): void
    {
        $gone = Payment::query()->withoutGlobalScopes()->where(fn ($query) => $query
            ->whereIn('id', DB::table('payment_chargebacks')->select('payment_id'))
            ->orWhere(fn ($query) => $query->where('refunded_cent', '>', 0)->whereColumn('refunded_cent', '>=', 'amount_cent')));

        Order::query()->whereLike('problem', '%'.self::TWICE.'%')->eachById(fn (Order $order) => $this->settlePaidTwice($order));

        Order::query()->whereIn('payment_id', $gone->select('id'))->where(fn ($query) => $query
            ->where('status', OrderStatus::Overbooked->value)
            ->orWhereNotNull('problem')
            // A refund that was under way when the bank came may have come to
            // nothing, and then its money is owed after all.
            ->orWhereHas('tickets', fn ($query) => $query->where('status', TicketStatus::Cancelled->value)->where('cancel_reason', self::BANK)->where('price_cent', '>', 0))
            // Without a reason nobody has dealt with it. A free ticket may
            // outlive the refund of the others.
            ->orWhereHas('tickets', fn ($query) => $query->where('status', TicketStatus::Valid->value)->whereNull('cancel_reason')->where('price_cent', '>', 0)))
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
     *
     * Only the tap that was there when the ticket was loaded. If another phone
     * was quicker, the guest may have come in since.
     */
    public function undone(Ticket $ticket): void
    {
        DB::transaction(function () use ($ticket): void {
            $payment = $this->hold($ticket->order->payment_id);
            // A refund that names no ticket is for one nobody was inside on.
            // Settled first, or it would find this one as soon as it is free.
            $this->closeDoor($payment?->id);
            $this->seats->hold($ticket->sale_id);
            $order = Order::query()->whereKey($ticket->order_id)->lockForUpdate()->firstOrFail();
            $now = Ticket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

            if ($now->checked_in_at === null || $now->checked_in_at->getTimestamp() !== $ticket->checked_in_at?->getTimestamp()) {
                return;
            }

            Ticket::query()->whereKey($ticket->id)->update(['checked_in_at' => null]);

            if ($now->cancel_reason === null || $payment === null) {
                return;
            }

            $this->void($order, [$now->id], $now->cancel_reason, $now->refund_id);
            $this->settleUsed($order);
            $this->balance($order, $payment);
        }, 3);
    }

    /** The refund that has just worked may have been for other tickets than the one that failed. */
    private function settleFailed(Order $order): void
    {
        if ($order->failedRefunds()->isEmpty()) {
            $order->settle('refund_failed');
        }
    }

    /** Nobody is inside any more on a ticket whose money is gone. */
    private function settleUsed(Order $order): void
    {
        if ($order->validTickets()->whereNotNull('cancel_reason')->where('price_cent', '>', 0)->doesntExist()) {
            $order->settle(self::USED);
        }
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
            $this->settlePaidTwice($order);

            return;
        }

        if ($order->status === OrderStatus::Overbooked) {
            // A part of it may have been paid by hand.
            if ($this->owed($order, $payment) <= 0) {
                $this->isRepaid($order);
            }

            return;
        }

        $bookings = $this->bookings($payment);
        $isNamed = $bookings->flatten(1)->sum('amount_cent') >= $payment->refunded_cent;
        $paidOut = 0;

        foreach ($bookings as $refundId => $lines) {
            $paidOut += $this->payOut($order, $this->ticketsFor($order, $this->perType($order, $payment, collect($lines)), $refundId), $refundId);
        }

        if (! $isNamed && $isFull) {
            $last = DB::table('payment_refunds')->where('payment_id', $payment->getKey())->whereNull('reversed_at')->whereNull('lines')->max('id');
            $paidOut += $this->payOut($order, $order->tickets()->pluck('id')->all(), $last === null ? null : (int) $last);
        } elseif (! $isNamed) {
            // An amount without a ticket, from the provider's own dashboard. A
            // goodwill gesture is possible, so the tickets stay good.
            Log::notice('statamic-tickets: part of an order was refunded without naming tickets; they stay valid.', ['order' => $order->uuid]);
        }

        $this->settleFailed($order);

        // An amount without a ticket that came back is on no ticket. Only a
        // person knows when that one is dealt with, unless all of it is back.
        if (($paidOut > 0 || $isFull) && $order->tickets()->where('cancel_reason', self::CAME_BACK)->doesntExist()) {
            $order->settle(self::CAME_BACK);
        }
    }

    /**
     * The money for these tickets has gone back with this refund.
     *
     * @param  list<int>  $ticketIds
     * @return int How many of them were still owed, because an earlier refund came back.
     */
    private function payOut(Order $order, array $ticketIds, ?int $refundId): int
    {
        $paidOut = $order->tickets()->whereKey($ticketIds)->where('cancel_reason', self::CAME_BACK)
            ->update(['cancel_reason' => 'refunded', 'refund_id' => $refundId]);
        $this->void($order, $ticketIds, 'refunded', $refundId);

        return $paidOut;
    }

    /**
     * Somebody has dealt with the problem by hand.
     *
     * @param  string|null  $seen  {@see Order::state()} when they looked.
     * @return bool False when something has happened since, or a refund is under way that decides what is owed. They have to look again.
     */
    public function done(Order $order, ?string $seen): bool
    {
        return DB::transaction(function () use ($order, $seen): bool {
            $payment = $this->hold($order->payment_id);
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $problem = $order->problem;

            if ($problem === null || $order->state() !== $seen || $this->isUndecided($order) || ! $this->lock($order)->get(fn () => true)) {
                return false;
            }

            if ($payment !== null && ($problem === self::CAME_BACK || $problem === self::REST)) {
                // Paid some other way: the amount problem() names, which is all
                // of it. Not "refunded": the next refund of the payment is for
                // another ticket and must not find this one.
                Order::query()->whereKey($order->id)->increment('settled_cent', max(0, $this->owed($order, $payment)));
                $order->tickets()->where('cancel_reason', self::CAME_BACK)->update(['cancel_reason' => 'cancelled']);

                if ($order->status === OrderStatus::Overbooked) {
                    $this->isRepaid($order);
                }
            }

            if ($problem === 'refund_failed') {
                $order->tickets()->update(['refund_failed' => false]);
            }

            $order->settle($problem);

            return true;
        }, 3);
    }

    /**
     * Whether a refund is open that decides what becomes of the problem on top.
     * Nobody should pay by hand until then: the money may be on its way, or the
     * refund may come to nothing.
     */
    public function isUndecided(Order $order): bool
    {
        return match ($order->problem) {
            self::TWICE => $order->payments()->whereKeyNot($order->payment_id)->get()->contains(fn (Payment $extra) => $this->isAsked($extra)),
            self::REST, self::CAME_BACK, 'refund_failed' => $this->isAsked($order->payment()),
            default => false,
        };
    }

    /**
     * The orders with a refund nobody knows the end of yet, whichever of their
     * payments and tickets it is for. For a whole page at once.
     *
     * @param  Collection<int, Order>  $orders  With their tickets.
     * @return array<int, bool> order id => true while it is under way, false when no answer came and nobody knows
     */
    public function open(Collection $orders): array
    {
        $requests = DB::table('payment_refund_requests')->get(['payment_id', 'reference', 'created_at'])->keyBy('payment_id');
        $payments = Payment::query()->withoutGlobalScopes()->whereKey($requests->keys())->get()
            ->groupBy(fn (Payment $payment) => (string) Order::uuidIn($payment));

        return $orders->mapWithKeys(function (Order $order) use ($requests, $payments): array {
            // As payments sees it, and see isUnderWay().
            $isUnderWay = $requests->only($payments->get($order->uuid)?->modelKeys() ?? [])
                ->map(fn (stdClass $request): bool => $request->reference !== null || now()->subMinutes(self::PATIENCE)->lte($request->created_at))
                ->concat($order->tickets->whereNotNull('refund_requested_at')
                    ->map(fn (Ticket $ticket): bool => Order::now()->subMinutes(self::PATIENCE)->lte($ticket->refund_requested_at)));

            return $isUnderWay->isEmpty() ? [] : [$order->id => $isUnderWay->contains(true)];
        })->all();
    }

    /**
     * The tickets behind refunded items.
     *
     * From the ticket screen they are marked. From the payments screen it is only
     * known how many of each kind: first come those that are still owed because
     * an earlier refund came back, then those whose refund failed, then the
     * newest unused ones. When a try on the ticket screen has just broken off,
     * its tickets are the ones: somebody chose them, and has asked for their
     * money again on the other screen.
     *
     * @param  Collection<int, int>  $refunded  type id => number
     * @param  int|null  $refundId  The booking, once there is one. What went with it before counts.
     * @return list<int>
     */
    private function ticketsFor(Order $order, Collection $refunded, ?int $refundId = null): array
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
                    $ticket->refund_failed,
                    $ticket->checked_in_at === null,
                    $ticket->id,
                ])
                ->take(max(0, $quantity - ($refundId === null ? 0 : $ofType->where('refund_id', $refundId)->count()))));
        }

        // Free tickets are on no refund. The ones chosen together with these go
        // with them.
        $mark = $gone->max('refund_requested_at');

        return $gone->concat($mark === null ? [] : $all
            ->filter(fn (Ticket $ticket) => $ticket->price_cent === 0 && $ticket->refund_requested_at?->equalTo($mark)))
            ->pluck('id')->all();
    }

    /** @return Collection<int, list<array{payment_item_id: int, quantity: int, amount_cent: int}>> what every booked refund says it was for, by its id */
    private function bookings(Payment $payment): Collection
    {
        return DB::table('payment_refunds')->where('payment_id', $payment->getKey())
            ->whereNull('reversed_at')->whereNotNull('lines')->orderBy('id')->get()
            ->mapWithKeys(fn (stdClass $row): array => [(int) $row->id => $this->lines($row->lines)]);
    }

    /** @return list<array{payment_item_id: int, quantity: int, amount_cent: int}> */
    private function lines(string $json): array
    {
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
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
    public function reversed(Payment $payment, ?int $refundId): void
    {
        $this->withOrderOf($payment, function (Order $order) use ($payment, $refundId): void {
            if (! $this->paysFor($payment, $order)) {
                // The payment that was one too many is here again.
                $order->flag(self::TWICE);
                $this->settlePaidTwice($order);

                return;
            }

            if ($order->status === OrderStatus::Refunded) {
                // Somebody had paid by hand before this one was sent.
                if ($this->owed($order, $payment) <= 0) {
                    return;
                }

                $order->forceFill(['status' => OrderStatus::Overbooked])->save();
            }

            $tickets = $order->tickets()->where('refund_id', $refundId)->lockForUpdate()->get();
            [$used, $gone] = $tickets->whereNotNull('refund_id')->partition(fn (Ticket $ticket) => $ticket->status === TicketStatus::Valid);

            // The guest was there and the seller has the money again: as if
            // nothing had happened.
            Ticket::query()->whereKey($used->modelKeys())->update(['cancel_reason' => null, 'refund_id' => null, 'refund_failed' => false]);
            $this->settleUsed($order);

            // Remembered, so that the next refund pays these first.
            $isOwed = Ticket::query()->whereKey($gone->where('price_cent', '>', 0)->modelKeys())
                ->update(['cancel_reason' => self::CAME_BACK, 'refund_id' => null]) > 0;

            // Once the bank has taken money, balance() says what is owed.
            if (($isOwed || $used->isEmpty()) && ! $this->isChargedBack($payment)) {
                $this->report($order, self::CAME_BACK);
            }
        });
    }

    /** The bank took the money back. The tickets go with it. */
    public function chargedBack(Payment $payment): void
    {
        $this->withOrderOf($payment, function (Order $order) use ($payment): void {
            if (! $this->paysFor($payment, $order)) {
                $this->settlePaidTwice($order);

                return;
            }

            $this->void($order, $order->validTickets()->pluck('id')->all(), self::BANK);
        });
    }

    /**
     * A bank can take back a part. The tickets are gone then, or there have
     * never been any, and the seller still has the rest. Payments refunds
     * nothing after a chargeback, so a person has to.
     *
     * Worked out from the money and the tickets as they are now, every time one
     * of the two changes.
     */
    private function balance(Order $order, Payment $payment): void
    {
        $isOverbooked = $order->status === OrderStatus::Overbooked;

        if (! $this->isChargedBack($payment) || (! $isOverbooked && $order->status !== OrderStatus::Paid) || ! $this->paysFor($payment, $order)) {
            return;
        }

        // One debt, one mark. What an earlier refund did not bring back is a
        // part of the rest, or the bank has taken it.
        $order->tickets()->where('cancel_reason', self::CAME_BACK)->update(['cancel_reason' => self::BANK]);
        $order->settle('refund_failed', self::CAME_BACK);

        $isOwed = $this->owed($order, $payment) > 0;

        if ($isOverbooked && ! $isOwed) {
            $this->isRepaid($order);
        }

        // While a refund is under way nobody knows the rest, and what is on its
        // way must not be sent again by hand. recover() looks again.
        $isOwed && ! $this->isAsked($payment)
            ? $order->flag(self::REST)
            : $order->settle(self::REST);
    }

    /**
     * What the seller still has and nobody has a ticket for. What was used is
     * paid for, and what was paid back by hand is not owed any more.
     */
    private function owed(Order $order, Payment $payment): int
    {
        return $this->left($payment) - $order->settled_cent - (int) $this->paidFor($order->tickets()->getQuery())->sum('price_cent');
    }

    /** What somebody still has to give back for this order. */
    public function outstanding(Order $order): int
    {
        $payment = $order->payment();

        return $payment === null ? 0 : max(0, $this->owed($order, $payment));
    }

    /**
     * What somebody has to look at, in words. With the amount when it is about
     * money, because that is what {@see self::done()} takes as paid.
     *
     * ponytail: a handful of queries for each order that is owed money, and
     * there are only a few of those. Fetch them for the whole page like open()
     * and returned() if a list ever has hundreds.
     */
    public function problem(Order $order): ?string
    {
        if ($order->problem === null) {
            return null;
        }

        $words = __('tickets::cp.problem.'.$order->problem);
        $owed = in_array($order->problem, [self::CAME_BACK, self::REST], true) ? $this->outstanding($order) : 0;

        if ($owed === 0
            // What is on its way must not be sent again by hand.
            || $this->isUndecided($order)
            // An amount without a ticket: a part of this, or a goodwill gesture
            // for one that is still good. Only a person knows.
            || (DB::table('payment_refunds')->where('payment_id', $order->payment_id)->whereNull('reversed_at')->whereNull('lines')->exists()
                && $this->paidFor($order->tickets()->getQuery())->exists())) {
            return $words;
        }

        return __('tickets::cp.problem_owed', ['problem' => $words, 'amount' => Money::display($owed, $order->currency)]);
    }

    /**
     * What the buyers have back by now, whoever sent it: the seller, somebody
     * in the provider's dashboard, or the bank.
     *
     * @param  Collection<int, Order>  $orders
     * @return array<int, int> order id => cent
     */
    public function returned(Collection $orders): array
    {
        $payments = $this->touched()->whereIn('id', $orders->pluck('payment_id')->filter())->get()->keyBy('id');
        $taken = DB::table('payment_chargebacks')->whereIn('payment_id', $payments->keys())->get(['payment_id', 'amount_cent'])->groupBy('payment_id');

        return $orders->mapWithKeys(function (Order $order) use ($payments, $taken): array {
            $payment = $payments->get($order->payment_id);

            return [$order->id => $order->settled_cent + ($payment === null ? 0
                : $payment->amount_cent - $this->left($payment, $taken->get($payment->id, collect())->pluck('amount_cent')))];
        })->all();
    }

    /** @return Builder<Payment> The ones some money has gone back of. */
    private function touched(): Builder
    {
        return Payment::query()->withoutGlobalScopes()->where(fn ($query) => $query->where('refunded_cent', '>', 0)
            ->orWhereIn('id', DB::table('payment_chargebacks')->select('payment_id')));
    }

    /**
     * Tickets somebody has paid for, or nobody would be inside on them.
     *
     * @param  Builder<Ticket>  $tickets
     * @return Builder<Ticket>
     */
    private function paidFor(Builder $tickets): Builder
    {
        return $tickets->where('status', TicketStatus::Valid->value)->where('price_cent', '>', 0)
            ->where(fn ($query) => $query->whereNull('cancel_reason')->orWhere('cancel_reason', '!=', 'refunded'));
    }

    /** What the tickets of a sale have brought in, as far as the seller still has it. */
    public function revenue(Sale $sale): int
    {
        $cent = (int) $this->paidFor($sale->tickets()->getQuery())->sum('price_cent');

        // Only where money has gone back can there be less than the tickets cost.
        Order::query()->where('sale_id', $sale->id)
            ->where(fn ($query) => $query->whereIn('payment_id', $this->touched()->select('id'))->orWhere('settled_cent', '>', 0))
            ->whereHas('tickets', fn (Builder $query) => $this->paidFor($query))
            ->eachById(function (Order $order) use (&$cent): void {
                $payment = $order->payment();

                if ($payment === null) {
                    return;
                }

                $price = (int) $this->paidFor($order->tickets()->getQuery())->sum('price_cent');
                $cent -= min($price, max(0, -$this->owed($order, $payment)));
            });

        return $cent;
    }

    /**
     * This order had been paid before, so the money of this payment has to go
     * back. Said once: a mark somebody has taken off does not come back because
     * the provider repeats itself. The caller holds the payment.
     */
    public function paidTwice(Order $order, Payment $payment): void
    {
        if (DB::table('ticket_extra_payments')->insertOrIgnore(['payment_id' => $payment->getKey()]) === 0) {
            return;
        }

        Log::error('statamic-tickets: an order was paid twice. The second payment has to be refunded.', [
            'order' => $order->uuid, 'first_payment' => $order->payment_id, 'second_payment' => $payment->getKey(),
        ]);

        // Two payments of nothing are no problem.
        if ($this->left($payment) > 0) {
            $order->flag(self::TWICE);
        }
    }

    /** The mark goes as soon as the seller has nothing left of any payment that was one too many. */
    private function settlePaidTwice(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            // Before the look at the money, or a refund that comes back in
            // between sets the mark and this takes it off again.
            Order::query()->whereKey($order->id)->lockForUpdate()->first();

            $extra = $order->payments()->whereKeyNot($order->payment_id)->where(fn ($query) => $query
                ->where('status', Payment::STATUS_PAID)
                ->orWhereIn('id', DB::table('payment_chargebacks')->select('payment_id')))->get();

            if ($extra->every(fn (Payment $payment) => $this->left($payment) <= 0)) {
                $order->settle(self::TWICE);
            }
        }, 3);
    }

    /**
     * Whether the bank has taken any of it. Not `charged_back_at`: when a
     * listener throws, payments takes that off again until the provider repeats
     * itself, and the money is gone all the same.
     */
    private function isChargedBack(Payment $payment): bool
    {
        return DB::table('payment_chargebacks')->where('payment_id', $payment->getKey())->exists();
    }

    /**
     * What the seller still has of a payment. A bank that does not say how much
     * it took has taken all of it, as far as anybody knows. Payments writes that
     * down as zero.
     *
     * @param  Collection<int, int>|null  $taken  The amounts, when somebody has fetched them for many payments at once.
     */
    private function left(Payment $payment, ?Collection $taken = null): int
    {
        $taken ??= DB::table('payment_chargebacks')->where('payment_id', $payment->getKey())->pluck('amount_cent');

        return $taken->contains(0) ? 0 : $payment->amount_cent - $payment->refunded_cent - (int) $taken->sum();
    }

    /** An overbooked order whose money is with the buyer again. */
    private function isRepaid(Order $order): void
    {
        $order->forceFill(['status' => OrderStatus::Refunded])->save();
        $order->settle('refund_failed', self::CAME_BACK, self::REST);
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
            // Together, or a server that breaks off in between takes the only
            // trace of it along.
            $reopened += (int) DB::transaction(function () use ($order, $isOld): bool {
                $payment = $this->hold($order->payment_id);
                Order::query()->whereKey($order->id)->lockForUpdate()->first();
                // By now another refund may be open, for other tickets.
                $onTheirWay = $payment === null ? [] : $this->onTheirWay($order, $payment);
                $tickets = $order->tickets()->where($isOld)->whereKeyNot($onTheirWay)->lockForUpdate()->get();

                if ($tickets->isEmpty()) {
                    return false;
                }

                Ticket::query()->whereKey($tickets->modelKeys())->update(['refund_requested_at' => null, 'refund_failed' => true]);
                $this->report($order, 'refund_failed');

                return true;
            }, 3);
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
     * Used ones are marked as well. Nobody is kept out by it, but without a mark
     * {@see self::reopen()} would not notice that their refund came to nothing.
     *
     * @param  int|null  $only  The payment to look at.
     */
    public function follow(?int $only = null): void
    {
        foreach ($only === null ? DB::table('payment_refund_requests')->pluck('payment_id') : [$only] as $paymentId) {
            DB::transaction(function () use ($paymentId): void {
                // Held, so that the refund is not booked between the two looks
                // and then counted in both.
                $payment = $this->hold($paymentId);
                $order = Order::query()->where('payment_id', $paymentId)->where('status', OrderStatus::Paid->value)->first();

                if ($payment === null || $order === null) {
                    return;
                }

                $tickets = $order->validTickets()->whereKey($this->onTheirWay($order, $payment))->whereNull('cancel_reason')->get();
                // The same moment for all of them. By that the free ones that
                // were chosen with the first are known, see ticketsFor().
                Ticket::query()->whereKey($tickets->whereNull('refund_requested_at')->modelKeys())
                    ->update(['refund_requested_at' => $tickets->max('refund_requested_at') ?? Order::now()]);
            }, 3);
        }
    }

    /** @return list<int> The tickets whose money goes back with the refund that is open now. The caller holds the payment. */
    private function onTheirWay(Order $order, Payment $payment): array
    {
        $request = DB::table('payment_refund_requests')->where('payment_id', $payment->getKey())->first();

        if ($request === null) {
            return [];
        }

        $tickets = $this->ticketsFor($order, $this->perType($order, $payment, collect($this->lines($request->lines))));

        // The rest may have gone back without a name on it.
        return $payment->refunded_cent + $request->amount_cent < $payment->amount_cent
            ? $tickets
            : [...$tickets, ...$order->validTickets()->where('price_cent', '>', 0)->pluck('id')->all()];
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
            ->where(fn ($query) => $query->whereIn('payment_id', Order::query()->whereNotNull('payment_id')->select('payment_id'))
                ->orWhereIn('payment_id', DB::table('ticket_extra_payments')->select('payment_id')))->get();

        foreach ($open as $request) {
            try {
                $this->askAbout($request);
                $asked++;
            } catch (Throwable $e) {
                // One that fails must not keep the others waiting.
                report($e);
            }
        }

        return $asked;
    }

    /**
     * Fetches the provider's own list and books what is on it.
     *
     * @param  stdClass  $request  A row of `payment_refund_requests`.
     */
    private function askAbout(stdClass $request): void
    {
        $payment = Payment::query()->withoutGlobalScopes()->findOrFail($request->payment_id);
        $gateway = app(Gateways::class)->for($payment);

        if (! $gateway instanceof RefundGateway || ! $gateway instanceof RefundHistory) {
            return;
        }

        $history = $gateway->refundsFor($gateway->refundTarget((string) $payment->provider_id), true);
        $bookings = app(Bookings::class);

        // Under the brand of the payment, like a notice from the provider:
        // others on this site listen as well.
        Brands::runFor((int) $payment->brand_id, function () use ($history, $bookings, $payment, $request): void {
            foreach ($history as $refund) {
                match (true) {
                    $refund['failed'] ?? false => $bookings->releaseFailed($payment, $refund),
                    // The answer that was lost: the provider has it. Payments
                    // writes that down in the same way when it gets one.
                    $refund['pending'] ?? false => ($refund['token'] ?? null) === $request->token
                        && DB::table('payment_refund_requests')->where('token', $request->token)->whereNull('reference')->update(['reference' => $refund['id']]),
                    default => $bookings->fromProvider($payment, $refund),
                };
            }
        });

        // The provider never heard of it, so no money has moved. Payments
        // drops such a request as well, but only when somebody tries again.
        if (! in_array($request->token, array_column($history, 'token'), true)) {
            DB::table('payment_refund_requests')->where('token', $request->token)->whereNull('reference')->delete();
        }
    }

    /** Shown in the Control Panel until somebody has dealt with it, and sent to the seller. */
    private function report(Order $order, string $problem): void
    {
        $order->flag($problem);
        SendNotice::tell($order->id, $problem.'_seller');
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

        DB::transaction(function () use ($uuid, $saleId, $do, $payment): void {
            $this->seats->hold($saleId);
            $order = Order::query()->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            $do($order);
            $this->balance($order, $payment);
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
     * @param  int|null  $refundId  The booking that paid for them.
     */
    private function void(Order $order, array $ticketIds, string $reason, ?int $refundId = null): void
    {
        $count = DB::transaction(function () use ($order, $ticketIds, $reason, $refundId): int {
            $this->seats->hold($order->sale_id);
            Order::query()->whereKey($order->id)->lockForUpdate()->first();

            [$used, $tickets] = $order->validTickets()->whereKey($ticketIds)->lockForUpdate()->get()
                ->partition(fn (Ticket $ticket) => $ticket->checked_in_at !== null);
            $used = $used->whereNull('cancel_reason');

            Ticket::query()->whereKey($used->modelKeys())
                ->update(['cancel_reason' => $reason, 'refund_id' => $refundId, 'refund_requested_at' => null]);

            // A free one costs nobody anything.
            if ($used->contains(fn (Ticket $ticket) => $ticket->price_cent > 0)) {
                $order->flag(self::USED);
            }

            if ($tickets->isEmpty()) {
                return 0;
            }

            Ticket::query()->whereKey($tickets->modelKeys())->update([
                'status' => TicketStatus::Cancelled->value,
                'cancelled_at' => Order::now(),
                'cancel_reason' => $reason,
                'refund_id' => $refundId,
                'refund_requested_at' => null,
            ]);

            $this->seats->give($order->sale_id, $tickets->countBy('type_id')->all());

            return $tickets->count();
        }, 3);

        if ($count > 0) {
            SendNotice::tell($order->id, $reason, array_filter(['count' => $count, 'refund_id' => $refundId]));
        }
    }
}
