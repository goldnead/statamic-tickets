<?php

namespace Goldnead\Tickets\Jobs;

use Goldnead\BrandContext\Sending\BrandMailer;
use Goldnead\Tickets\Mail\Notice;
use Goldnead\Tickets\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Every message about an order except the tickets themselves.
 *
 * `$kind` is a key in `lang/…/mail.php`.
 */
class SendNotice implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    /**
     * @param  string|null  $to  Null for the buyer.
     * @param  array<string, scalar>  $data
     */
    public function __construct(public int $orderId, public string $kind, public ?string $to = null, public array $data = [])
    {
        // A refund is booked inside a transaction. No mail about one that is
        // rolled back.
        $this->afterCommit();
    }

    public function handle(BrandMailer $mailer): void
    {
        $order = Order::query()->findOrFail($this->orderId);
        $to = $this->to ?? $order->email;

        // The buyer's address has been erased in the meantime.
        if ($to === null) {
            return;
        }

        $sent = $mailer->send($order->sale->brand_id, $to, $this->to === null ? $order->name : null, (new Notice($order, $this->kind, $this->data))
            ->locale($order->locale ?? app()->getLocale()));

        // The brand has no sender address. Trying again would not change that.
        if (! $sent) {
            $this->failed();
        }
    }

    /** Called by the queue as well, after the last try. */
    public function failed(): void
    {
        // Never in place of a problem with money.
        Order::query()->whereKey($this->orderId)->whereNull('problem')->update(['problem' => 'not_told']);
    }
}
