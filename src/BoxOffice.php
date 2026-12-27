<?php

namespace Goldnead\Tickets;

use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Checkout;
use Goldnead\StatamicPayments\Support\ProviderUnavailable;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Exceptions\OrderRefused;
use Goldnead\Tickets\Exceptions\SoldOut;
use Goldnead\Tickets\Jobs\SendNotice;
use Goldnead\Tickets\Jobs\SendTickets;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Sale;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Support\ConnectedMollie;
use Goldnead\Tickets\Support\Quote;
use Goldnead\Tickets\Support\Seats;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Sells tickets: reserve, pay, hand out, or let go.
 *
 * The seats are taken before anybody is sent to a payment page and given back
 * only when nobody can pay for them any more. Every step in between can be
 * repeated without harm, because payment providers repeat themselves.
 */
class BoxOffice
{
    /** Prefix of a ticket type in the payment catalogue. */
    public const HANDLE = 'ticket:';

    /**
     * What is being paid for right now, for the payment catalogue.
     *
     * Filled only while {@see self::pay()} runs. A ticket has no price outside
     * of it, so no other checkout on the site can sell one past the seat count.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $counter = [];

    public function __construct(private Seats $seats, private Refunds $refunds) {}

    /** @return array<string, mixed>|null */
    public function priceOf(string $handle): ?array
    {
        return $this->counter[$handle] ?? null;
    }

    /**
     * Reserves the seats and answers with the address to pay at. For a free
     * order that is the page with the tickets.
     *
     * @param  string  $session  Whatever tells this browser from others.
     *
     * @throws OrderRefused
     */
    public function order(Quote $quote, string $name, string $email, string $session): string
    {
        return app('brand-context')->runFor(
            $quote->sale->brand_id,
            fn (): string => $this->pay($this->reserve($quote, $name, $email, Order::buyerKey($session)), $quote),
        );
    }

    private function reserve(Quote $quote, string $name, string $email, string $buyerKey): Order
    {
        $sale = $quote->sale;
        $openKey = hash('sha256', json_encode([
            $buyerKey, $sale->id, $quote->seen(), mb_strtolower($email), $name,
        ], JSON_THROW_ON_ERROR));

        // One open order per browser and date. Without this, going back and
        // choosing again would hold twice the seats.
        foreach ($sale->orders()->where('status', OrderStatus::Held->value)->where('buyer_key', $buyerKey)->get() as $earlier) {
            if ($earlier->open_key === $openKey) {
                return $earlier;
            }

            if (! $this->close($earlier)) {
                throw OrderRefused::earlier('still_open', $earlier);
            }

            if ($earlier->refresh()->status === OrderStatus::Paid) {
                throw OrderRefused::earlier('already_paid', $earlier);
            }
        }

        try {
            return DB::transaction(function () use ($quote, $sale, $name, $email, $buyerKey, $openKey): Order {
                $this->seats->take($sale->id, $quote->quantities());

                // The seats hold the sale, and from the first order on it keeps
                // its seller. Until now it could get another one, and the money
                // would go to somebody the buyer has not seen.
                if ((int) DB::table('ticket_sales')->where('id', $sale->id)->lockForUpdate()->value('seller_id') !== $quote->sale->seller->id) {
                    throw OrderRefused::because('changed');
                }

                $order = Order::create([
                    'sale_id' => $sale->id,
                    'status' => OrderStatus::Held,
                    'open_key' => $openKey,
                    'buyer_key' => $buyerKey,
                    'name' => $name,
                    'email' => $email,
                    'locale' => app()->getLocale(),
                    'total_cent' => $quote->totalCent,
                    'currency' => Quote::currency(),
                    'expires_at' => Order::now()->addMinutes(max(1, (int) config('tickets.hold_minutes', 15))),
                ]);

                foreach ($quote->lines as $line) {
                    for ($i = 0; $i < $line['quantity']; $i++) {
                        Ticket::create([
                            'order_id' => $order->id,
                            'sale_id' => $sale->id,
                            'type_id' => $line['type']->id,
                            'status' => TicketStatus::Held,
                            'price_cent' => $line['type']->price_cent,
                        ]);
                    }
                }

                return $order;
            }, 3);
        } catch (SoldOut) {
            // Perhaps to the same buyer, who clicked twice.
            return Order::query()->where('open_key', $openKey)->first() ?? throw OrderRefused::because('just_gone');
        } catch (UniqueConstraintViolationException $e) {
            // The same click twice. The other request was faster, its order is
            // the order; the seats of this one went back with the rollback.
            return Order::query()->where('open_key', $openKey)->first() ?? throw $e;
        }
    }

    private function pay(Order $order, Quote $quote): string
    {
        $url = $order->payment()?->meta['checkout_url'] ?? null;

        if (is_string($url) && $url !== '') {
            return $url;
        }

        // Read again: the account of the seller may be another one than when
        // the quote was made.
        $seller = $order->sale->seller;
        $gateway = $seller->gateway();

        if ($quote->totalCent > 0 && $gateway === null) {
            $this->release($order);

            throw OrderRefused::because('closed');
        }

        $products = [];

        foreach ($quote->lines as $line) {
            $handle = self::HANDLE.$line['type']->uuid;
            $products[$handle] = $line['quantity'];
            $this->counter[$handle] = [
                'name' => Str::limit($line['type']->name.', '.$quote->sale->title(), 180),
                'amount_cent' => $line['type']->price_cent,
                'currency' => Quote::currency(),
                'digital' => false,
            ];
        }

        try {
            $checkout = app()->makeWith(Checkout::class, ['gateway' => $gateway ?? app(PaymentGateway::class)]);
            $result = $checkout->start(
                $products,
                ['email' => $order->email, 'name' => $order->name],
                $order->url(),
                details: ['meta' => ['ticket_order' => $order->uuid] + ($gateway instanceof ConnectedMollie ? [
                    // Whose account it is, for as long as the payment exists.
                    'ticket_seller' => $seller->id,
                    // Not a sale of this site: statamic-invoices writes no invoice in its name.
                    'sold_by' => $seller->name,
                ] : [])],
                cancelUrl: $quote->sale->url(['t' => $quote->query()]),
            );
        } catch (Throwable $e) {
            $this->giveUp($order);

            throw $e;
        } finally {
            $this->counter = [];
        }

        if ($result === null) {
            $this->giveUp($order);

            throw new OrderRefused($checkout->refusal() ?? __('tickets::public.refused.checkout'));
        }

        Order::query()->whereKey($order->id)->whereNull('payment_id')->where('status', '!=', OrderStatus::Released->value)
            ->update(['payment_id' => $result->payment->getKey()]);

        // The same click twice, and the first one gave up while this one was
        // with the provider. The seats are on sale again, so nobody pays for them.
        if ($order->refresh()->status === OrderStatus::Released) {
            throw OrderRefused::because('checkout');
        }

        // The same click twice, and the other one has a payment already. Both go
        // there; nobody gets to see this one, and it runs out.
        return $order->payment()?->meta['checkout_url'] ?? $result->checkoutUrl;
    }

    /** No address to pay at, so nobody will. Unless the same click went through a second time. */
    private function giveUp(Order $order): void
    {
        // The second click works on the order of the first, and that one may be
        // with the provider right now. If not, the reservation runs out.
        if ($order->wasRecentlyCreated) {
            $this->release($order, unlessItHasPayment: true);
        }
    }

    /** A payment that will not come any more. */
    public function failed(Payment $payment): void
    {
        $uuid = Order::uuidIn($payment);
        $order = $uuid === null ? null : Order::query()->where('uuid', $uuid)
            // The buyer may still be paying with the other one.
            ->where(fn ($query) => $query->whereNull('payment_id')->orWhere('payment_id', $payment->getKey()))->first();

        if ($order !== null) {
            $this->release($order);
        }
    }

    /**
     * The money is there: the tickets become valid and go out by e-mail.
     *
     * Runs for every notice of the same payment and acts on the first. What was
     * refunded or charged back before the tickets were ready is taken off right
     * away, so it does not matter who was quicker.
     */
    public function confirm(Payment $payment): void
    {
        $uuid = Order::uuidIn($payment);

        if ($uuid === null) {
            return;
        }

        $saleId = Order::query()->where('uuid', $uuid)->value('sale_id')
            // Thrown, so that payments keeps the payment as not delivered and
            // shows it, instead of taking money for nothing in silence.
            ?? throw new RuntimeException("statamic-tickets: payment {$payment->getKey()} is for an order that does not exist: {$uuid}.");

        [$order, $isNew, $owed] = DB::transaction(function () use ($uuid, $saleId, $payment): array {
            // The payment before the seats, like a refund that is being booked.
            // One that was quicker is seen here; one that comes later waits, and
            // finds valid tickets.
            $payment = Payment::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($payment->getKey());
            $this->seats->hold($saleId);
            $order = Order::query()->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            $isNew = in_array($order->status, [OrderStatus::Held, OrderStatus::Released], true);

            if ($isNew) {
                // Called off in the meantime. Whoever refunds everybody may be
                // done by now, so this one has to ask for its money itself.
                $isOff = $order->total_cent > 0 && $order->sale->occurrence->isCancelled();
                ! $isOff || $this->release($order);

                // Later than the reservation. Maybe there is still room.
                $seated = ! $isOff && ($order->status === OrderStatus::Held || $this->takeAgain($order));

                if ($seated) {
                    $order->tickets()->whereIn('status', [TicketStatus::Held->value, TicketStatus::Released->value])
                        ->update(['status' => TicketStatus::Valid->value]);
                }

                $order->forceFill([
                    'status' => $seated ? OrderStatus::Paid : OrderStatus::Overbooked,
                    'payment_id' => $payment->getKey(),
                    'paid_at' => Order::now(),
                    'open_key' => null,
                    'expires_at' => null,
                ])->save();
            }

            $this->refunds->catchUp($payment);

            if ((int) $order->payment_id !== (int) $payment->getKey()) {
                $this->refunds->paidTwice($order, $payment);
            }

            return [$order->refresh(), $isNew, $this->refunds->outstanding($order)];
        }, 3);

        if (! $isNew) {
            return;
        }

        if ($order->status === OrderStatus::Overbooked) {
            // What the buyer gets in all stays the same, however much of it is
            // back when the e-mail goes out. The seller is asked for the rest.
            SendNotice::tell($order->id, 'overbooked', ['owed_cent' => $owed]);
            SendNotice::tell($order->id, 'overbooked_seller');
        }

        if ($order->status !== OrderStatus::Paid) {
            return;
        }

        // The sale is done. A mail server that is down must not undo it: the
        // tickets are on the order page, and the Control Panel shows that the
        // e-mail is missing.
        try {
            SendTickets::dispatch($order->id);
        } catch (Throwable $e) {
            report($e);
        }

        // Called off in this very moment. Everybody else with a ticket has been
        // told already.
        if ($order->sale->occurrence->isCancelled()) {
            SendNotice::tell($order->id, 'called_off');
        }
    }

    /**
     * Puts the seats of an unpaid order back on sale. Once, however often it is called.
     *
     * @param  bool  $unlessItHasPayment  Leaves it alone when somebody can pay for it.
     */
    public function release(Order $order, bool $unlessItHasPayment = false): void
    {
        DB::transaction(function () use ($order, $unlessItHasPayment): void {
            $this->seats->hold($order->sale_id);
            $claimed = Order::query()->whereKey($order->id)->where('status', OrderStatus::Held->value)
                ->when($unlessItHasPayment, fn ($query) => $query->whereNull('payment_id'))
                ->update(['status' => OrderStatus::Released->value, 'open_key' => null, 'expires_at' => null]);

            if ($claimed === 0) {
                return;
            }

            $quantities = $this->count($order, TicketStatus::Held);
            $order->tickets()->where('status', TicketStatus::Held->value)->update(['status' => TicketStatus::Released->value]);
            $this->seats->give($order->sale_id, $quantities);
        }, 3);

        $order->refresh();
    }

    /**
     * Ends an open order, if its payment lets go of it.
     *
     * The provider is asked first. Somebody who is typing in a card number
     * right now keeps the seats.
     *
     * @return bool False while the order can still be paid.
     */
    public function close(Order $order): bool
    {
        $payment = $order->payment();

        // Without an address nobody can pay.
        if (is_string($payment?->meta['checkout_url'] ?? null)) {
            try {
                $closed = app(Checkout::class)->close($payment);
            } catch (ProviderUnavailable) {
                return false;
            }

            if (! $closed) {
                // Paid, and the server broke off before the order heard of it.
                // Without this the seats would go to somebody else.
                if ($order->refresh()->status === OrderStatus::Held && $payment->isPaid()) {
                    $this->confirm($payment);
                }

                // Paid in the meantime, or still open.
                return $order->refresh()->status !== OrderStatus::Held;
            }
        }

        $this->release($order);

        return true;
    }

    /**
     * Every minute: hands out what was paid for and never delivered.
     *
     * Payments notes the money and then tells us, once. A server that breaks
     * off in between leaves a buyer who has paid and an order that knows
     * nothing, released ones included. One whose money is gone again was paid as
     * well: the seats are free then, and the seller may still have a part of it.
     * The second payment of an order can be lost in the same way.
     */
    public function deliver(): void
    {
        Payment::query()->withoutGlobalScopes()->whereLike('product', self::HANDLE.'%')
            ->where(fn ($query) => $query->where('status', Payment::STATUS_PAID)
                ->orWhereIn('id', DB::table('payment_chargebacks')->select('payment_id')))
            ->whereNotIn('id', Order::query()->whereNotNull('payment_id')
                ->whereNotIn('status', [OrderStatus::Held->value, OrderStatus::Released->value])->select('payment_id'))
            ->whereNotIn('id', DB::table('ticket_extra_payments')->select('payment_id'))
            ->eachById(function (Payment $payment): void {
                try {
                    // Payments itself shows the ones whose order is not there.
                    if (Order::query()->where('uuid', Order::uuidIn($payment))->exists()) {
                        $this->confirm($payment);
                    }
                } catch (Throwable $e) {
                    // One order that fails must not keep the others waiting.
                    report($e);
                }
            });
    }

    /** Every minute: end the reservations whose time is up. Returns how many seats' orders ended. */
    public function sweep(): int
    {
        $ended = 0;
        $latest = max(1, (int) config('tickets.hold_max_hours', 24));

        Order::query()->where('status', OrderStatus::Held->value)->where('expires_at', '<', Order::now())
            ->eachById(function (Order $order) use (&$ended, $latest): void {
                try {
                    $overdue = $order->expires_at->copy()->addHours($latest)->isPast();

                    if ($this->close($order)) {
                        $ended++;
                    } elseif ($overdue) {
                        $this->release($order);
                        $ended++;
                    }
                } catch (Throwable $e) {
                    // One order that fails must not keep the others waiting.
                    report($e);
                }
            });

        return $ended;
    }

    private function takeAgain(Order $order): bool
    {
        try {
            $this->seats->take($order->sale_id, $this->count($order, TicketStatus::Released));

            return true;
        } catch (SoldOut) {
            return false;
        }
    }

    /** @return array<int, int> type id => number */
    private function count(Order $order, TicketStatus $status): array
    {
        return $order->tickets()->where('status', $status->value)->lockForUpdate()->get()->countBy('type_id')->all();
    }
}
