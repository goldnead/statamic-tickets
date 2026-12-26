<?php

namespace Goldnead\Tickets\Models;

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Money;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One purchase, free ones included.
 *
 * @property int $id
 * @property string $uuid
 * @property int $sale_id
 * @property OrderStatus $status
 * @property string|null $open_key
 * @property string|null $buyer_key
 * @property int|null $payment_id
 * @property string|null $problem
 * @property string|null $name
 * @property string|null $email
 * @property string|null $locale
 * @property int $total_cent
 * @property string $currency
 * @property Carbon|null $expires_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $mailed_at
 * @property Carbon|null $erased_at
 * @property Carbon|null $created_at
 * @property Sale $sale
 */
class Order extends Model
{
    /** What can be wrong with an order, from bad to worse. */
    private const PROBLEMS = ['not_told', 'used_and_refunded', 'refund_failed', 'refund_came_back', 'rest_owed', 'paid_twice'];

    protected $table = 'ticket_orders';

    protected $casts = [
        'status' => OrderStatus::class,
        'total_cent' => 'integer',
        'expires_at' => 'datetime',
        'paid_at' => 'datetime',
        'mailed_at' => 'datetime',
        'erased_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (Order $order): void {
            $order->uuid ??= (string) Str::uuid();
        });
    }

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withoutGlobalScopes();
    }

    /** @return HasMany<Ticket, $this> */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class)->orderBy('id');
    }

    /** @return HasMany<Ticket, $this> */
    public function validTickets(): HasMany
    {
        return $this->tickets()->where('status', TicketStatus::Valid->value);
    }

    public function payment(): ?Payment
    {
        return $this->payment_id === null ? null : Payment::query()->withoutGlobalScopes()->find($this->payment_id);
    }

    /**
     * Which order a payment is for. Null when it is for something else.
     *
     * Checked, because Postgres throws when it is asked for a uuid that is none.
     */
    public static function uuidIn(Payment $payment): ?string
    {
        $uuid = $payment->meta['ticket_order'] ?? null;

        return Str::isUuid($uuid) ? $uuid : null;
    }

    /**
     * Says in the Control Panel that somebody has to look: a key of `cp.problem`.
     * Null when it is done.
     *
     * There is room for one, and the worse one has it.
     */
    public function flag(?string $problem): void
    {
        $worse = array_slice(self::PROBLEMS, 1 + (int) array_search($problem, self::PROBLEMS, true));

        self::query()->whereKey($this->id)
            ->when($problem !== null, fn ($query) => $query->where(fn ($query) => $query->whereNull('problem')->orWhereNotIn('problem', $worse)))
            ->update(['problem' => $problem]);

        $this->refresh();
    }

    /** Recognises the browser of a buyer without keeping its session. */
    public static function buyerKey(string $session): string
    {
        return hash('sha256', $session);
    }

    /**
     * Takes the person out of orders and leaves the numbers.
     *
     * @param  Builder<Order>  $orders
     * @return int How many.
     */
    public static function forget(Builder $orders): int
    {
        return $orders->whereNull('erased_at')
            ->update(['name' => null, 'email' => null, 'buyer_key' => null, 'erased_at' => self::now()]);
    }

    /** What people read out on the phone. The first block of the uuid. */
    public function number(): string
    {
        return strtoupper(substr($this->uuid, 0, 8));
    }

    public function total(): string
    {
        return $this->total_cent === 0 ? __('tickets::public.free') : Money::display($this->total_cent, $this->currency);
    }

    public function url(): string
    {
        return route('tickets.order', ['ticketOrder' => $this->uuid]);
    }
}
