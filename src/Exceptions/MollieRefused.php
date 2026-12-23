<?php

namespace Goldnead\Tickets\Exceptions;

use RuntimeException;

/** A Mollie account that was not connected or not let go. The message is a sentence for the seller. */
class MollieRefused extends RuntimeException
{
    /** @param array<string, string> $replace */
    public static function because(string $reason, array $replace = []): self
    {
        return new self(__('tickets::cp.mollie.'.$reason, $replace));
    }
}
