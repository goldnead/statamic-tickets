<?php

namespace Goldnead\Tickets\Models;

use Goldnead\Tickets\Enums\TicketStatus;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One admission for one person.
 *
 * @property int $id
 * @property int $order_id
 * @property int $sale_id
 * @property int $type_id
 * @property string $code
 * @property TicketStatus $status
 * @property int $price_cent
 * @property Carbon|null $checked_in_at
 * @property Carbon|null $refund_requested_at
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason On a used ticket: it stays valid, but its money is gone.
 * @property int|null $refund_id The booking in statamic-payments it was paid back with.
 * @property bool $refund_failed {@see Order::failedRefunds()}
 * @property Carbon|null $mailed_at When its code was last sent, to the address the order has now.
 * @property Order $order
 * @property TicketType $type
 */
class Ticket extends Model
{
    // Not `tickets`: a support desk addon would want that name.
    protected $table = 'event_tickets';

    protected $casts = [
        'status' => TicketStatus::class,
        'price_cent' => 'integer',
        'checked_in_at' => 'datetime',
        'refund_requested_at' => 'datetime',
        'refund_failed' => 'boolean',
        'cancelled_at' => 'datetime',
        'mailed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // 128 random bits. Lowercase hex, because MySQL compares text without
        // regard to case and two codes must never look the same to it.
        static::creating(function (Ticket $ticket): void {
            $ticket->code ??= bin2hex(random_bytes(16));
        });
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<TicketType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(TicketType::class);
    }

    /**
     * Whether this ticket opens the door, or has. A refund under way already
     * closes it, and so does a date that has been called off, but nobody is
     * sent out again.
     */
    public function admits(): bool
    {
        return $this->status === TicketStatus::Valid
            && ($this->checked_in_at !== null || ($this->refund_requested_at === null && ! $this->order->sale->occurrence->isCancelled()));
    }

    /**
     * Whether its code may be handed out. Not when its date is called off, or
     * when its money is gone or on its way back, also if somebody is inside on
     * it: once the check-in is taken back, the ticket is worth nothing.
     */
    public function isGood(): bool
    {
        return $this->status === TicketStatus::Valid && $this->refund_requested_at === null && $this->cancel_reason === null
            && ! $this->order->sale->occurrence->isCancelled();
    }

    /** The end of the code, for lists. Enough to tell two apart, not enough to get in. */
    public function shortCode(): string
    {
        return strtoupper(substr($this->code, -6));
    }
}
