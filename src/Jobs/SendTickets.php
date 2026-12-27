<?php

namespace Goldnead\Tickets\Jobs;

use Goldnead\BrandContext\Sending\BrandMailer;
use Goldnead\Tickets\Mail\TicketsMail;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Refunds;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Sends the tickets of a paid order, and remembers which ones.
 *
 * `mailed_at` is written after the mail server took the message. An order with
 * a good ticket that has none is marked in the Control Panel.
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

        $tickets = $order->goodTickets();

        // Everything cancelled or about to be, or the address is gone: nothing
        // left to send.
        if ($order->email === null || $tickets->isEmpty()) {
            return;
        }

        $sent = $mailer->send($order->sale->brand_id, $order->email, $order->name, (new TicketsMail($order, $tickets))
            ->locale($order->locale ?? app()->getLocale()));

        // The brand has no sender address. The mailer has logged it, and the
        // order stays marked as not sent.
        if (! $sent) {
            return;
        }

        DB::transaction(function () use ($order, $tickets): void {
            // So it does when somebody has corrected the address while the mail
            // server took its time.
            if (Order::query()->whereKey($order->id)->lockForUpdate()->value('email') === $order->email) {
                Ticket::query()->whereKey($tickets->pluck('id'))->update(['mailed_at' => Order::now()]);
            }
        }, 3);
    }
}
