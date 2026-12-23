<?php

namespace Goldnead\Tickets\Enums;

enum TicketStatus: string
{
    case Held = 'held';

    case Valid = 'valid';

    case Released = 'released';

    case Cancelled = 'cancelled';
}
