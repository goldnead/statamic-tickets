<?php

namespace Goldnead\Tickets\Listeners;

use Goldnead\StatamicPayments\Events\PaymentChargedBack;
use Goldnead\StatamicPayments\Events\PaymentFailed;
use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Events\PaymentRefunded;
use Goldnead\Tickets\BoxOffice;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Refunds;

/**
 * What a payment does to the tickets it paid for.
 *
 * Nothing is caught here. An error reaches statamic-payments, which keeps the
 * payment as not delivered and tries again; swallowed, it would be a buyer who
 * paid and got nothing.
 */
class FollowPayments
{
    public function __construct(private BoxOffice $office, private Refunds $refunds) {}

    public function handlePaid(PaymentPaid $event): void
    {
        $this->office->confirm($event->payment);
    }

    public function handleFailed(PaymentFailed $event): void
    {
        $uuid = $event->payment->meta['ticket_order'] ?? null;

        if (is_string($uuid) && $order = Order::query()->where('uuid', $uuid)->first()) {
            $this->office->release($order);
        }
    }

    public function handleRefunded(PaymentRefunded $event): void
    {
        $this->refunds->refunded($event->payment, $event->isFull, $event->lines);
    }

    public function handleChargedBack(PaymentChargedBack $event): void
    {
        $this->refunds->chargedBack($event->payment);
    }
}
