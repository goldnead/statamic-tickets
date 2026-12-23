<?php

namespace Goldnead\Tickets\Jobs;

use Goldnead\Tickets\Exceptions\RefundFailed;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Refunds;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One order of a cancelled concert. One job each, so that a refund that fails
 * does not stop the others.
 *
 * Once only. A refund whose outcome is unclear must not be tried again by a
 * machine; the order stays on the screen until somebody has looked.
 */
class RefundOrder implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $orderId) {}

    public function handle(Refunds $refunds): void
    {
        try {
            $refunds->cancel(Order::query()->findOrFail($this->orderId));
        } catch (RefundFailed $e) {
            report($e);
        }
    }
}
