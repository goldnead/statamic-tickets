<?php

namespace Goldnead\Tickets\Exceptions;

use Goldnead\Tickets\Models\Order;
use RuntimeException;

/** An order that did not happen. The message is a sentence for the buyer. */
class OrderRefused extends RuntimeException
{
    public ?string $link = null;

    public static function because(string $reason, array $replace = []): self
    {
        return new self(__('tickets::public.refused.'.$reason, $replace));
    }

    /** The buyer has another order for this date that is in the way; `$link` leads to it. */
    public static function earlier(string $reason, Order $order): self
    {
        $refused = self::because($reason);
        $refused->link = $order->url();

        return $refused;
    }
}
