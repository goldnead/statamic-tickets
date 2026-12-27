<?php

namespace Goldnead\Tickets\Jobs;

use Goldnead\BrandContext\Sending\BrandMailer;
use Goldnead\Tickets\Mail\TicketsMail;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Refunds;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends the tickets of a paid order, and remembers that it did.
 *
 * `mailed_at` is written after the mail server took the message. An order that
 * is paid and has none is marked in the Control Panel.
 */
class SendTickets implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public int $orderId)
    {
        $this->afterCommit();
    }

    public function handle(BrandMailer $mailer, Refunds $refunds): void
    {
        $order = Order::query()->findOrFail($this->orderId);
        $refunds->closeDoor($order->payment_id);

        // Everything cancelled or about to be, or the address is gone: nothing left to send.
        if ($order->email === null || $order->goodTickets()->isEmpty()) {
            return;
        }

        $sent = $mailer->send($order->sale->brand_id, $order->email, $order->name, (new TicketsMail($order))
            ->locale($order->locale ?? app()->getLocale()));

        // False: the brand has no sender address. The mailer has logged it, and
        // the order stays marked as not sent.
        if ($sent) {
            $order->forceFill(['mailed_at' => Order::now()])->save();
        }
    }
}
