<?php

namespace Goldnead\Tickets\Models;

use Goldnead\StatamicPayments\Support\Money;
use Goldnead\Tickets\Support\Seats;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * "Regular", "Reduced", "Children": what a ticket costs and how many there are.
 *
 * @property int $id
 * @property int $sale_id
 * @property string $uuid
 * @property string $name
 * @property string|null $description
 * @property int $price_cent
 * @property int|null $quota
 * @property int $taken
 * @property Carbon|null $available_from
 * @property Carbon|null $available_until
 * @property int $sort_order
 * @property bool $is_active
 * @property Sale $sale
 */
class TicketType extends Model
{
    protected $table = 'ticket_types';

    protected $attributes = ['taken' => 0, 'sort_order' => 0, 'is_active' => true];

    protected $casts = [
        'price_cent' => 'integer',
        'quota' => 'integer',
        'taken' => 'integer',
        'available_from' => 'datetime',
        'available_until' => 'datetime',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (TicketType $type): void {
            $type->uuid ??= (string) Str::uuid();
        });
    }

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withoutGlobalScopes();
    }

    /** What is left of this type, the room included. For display; {@see Seats} decides. */
    public function free(): int
    {
        $room = $this->sale->free();

        return $this->quota === null ? $room : max(0, min($room, $this->quota - $this->taken));
    }

    public function isOnSale(): bool
    {
        return $this->is_active
            && ($this->available_from === null || $this->available_from->isPast())
            && ($this->available_until === null || $this->available_until->isFuture())
            // A paid ticket needs somewhere for the money to go.
            && ($this->price_cent === 0 || $this->sale->seller->gateway() !== null);
    }

    public function price(): string
    {
        return $this->price_cent === 0
            ? __('tickets::public.free')
            : Money::display($this->price_cent, (string) config('statamic-payments.currency', 'EUR'));
    }
}
