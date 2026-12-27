<?php

namespace Goldnead\Tickets\Enums;

enum OrderStatus: string
{
    /** Seats are reserved, the payment is open. */
    case Held = 'held';

    case Paid = 'paid';

    /** Nobody paid. The seats are back on sale. */
    case Released = 'released';

    /** Money arrived after the seats were gone, or after the date was called off. Has to be refunded. */
    case Overbooked = 'overbooked';

    /** Was overbooked, and the money has gone back. */
    case Refunded = 'refunded';

    public function label(): string
    {
        return __('tickets::cp.order_status.'.$this->value);
    }
}
