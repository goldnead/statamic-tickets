<?php

namespace Goldnead\Tickets\Models;

use Closure;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Money;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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
 * @property int $settled_cent
 * @property string $currency
 * @property Carbon|null $expires_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $erased_at
 * @property Carbon|null $created_at
 * @property Sale $sale
 */
class Order extends Model
{
    /** What can be wrong with an order, the worst first. Kept in this order, with commas. */
    private const PROBLEMS = ['paid_twice', 'rest_owed', 'refund_came_back', 'refund_failed', 'used_and_refunded', 'not_told'];

    protected $table = 'ticket_orders';

    protected $casts = [
        'status' => OrderStatus::class,
        'total_cent' => 'integer',
        'settled_cent' => 'integer',
        'expires_at' => 'datetime',
        'paid_at' => 'datetime',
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
        // Every ticket asks for its date, and a page has hundreds.
        return $this->hasMany(Ticket::class)->chaperone('order')->orderBy('id');
    }

    /** @return HasMany<Ticket, $this> */
    public function validTickets(): HasMany
    {
        return $this->tickets()->where('status', TicketStatus::Valid->value);
    }

    /** @return Collection<int, Ticket> The ones whose code may be handed out. Up to date after {@see Refunds::closeDoor()}. */
    public function goodTickets(): Collection
    {
        return $this->tickets()->with('type')->get()->filter(fn (Ticket $ticket) => $ticket->isGood())->values();
    }

    /** @return Collection<int, Ticket> The ones somebody wanted to refund and could not, until it works or somebody has seen to it. */
    public function failedRefunds(): Collection
    {
        return $this->validTickets()->where('refund_failed', true)->whereNull('cancel_reason')->with('type')->get();
    }

    public function payment(): ?Payment
    {
        return $this->payment_id === null ? null : Payment::query()->withoutGlobalScopes()->find($this->payment_id);
    }

    /**
     * All payments that were started for this order, paid or not.
     *
     * @return Builder<Payment>
     */
    public function payments(): Builder
    {
        return Payment::query()->withoutGlobalScopes()->where('meta->ticket_order', $this->uuid);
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
     * What somebody has to look at: a key of `cp.problem`. The worst one, the
     * others come up when it is done.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function problem(): Attribute
    {
        return Attribute::get(fn (?string $all) => $all === null ? null : Str::before($all, ','));
    }

    /**
     * A fingerprint of what somebody sees who looks at this order: its problems,
     * its tickets and its money. Another one as soon as anything happens to them.
     *
     * The problems as they were loaded, because those are the ones on the screen.
     */
    public function state(): string
    {
        $payments = $this->payments()->orderBy('id')->toBase()->get(['id', 'status', 'refunded_cent']);

        return hash('sha256', (string) json_encode([
            $this->getRawOriginal('problem'),
            $this->tickets()->toBase()->get(['id', 'status', 'cancel_reason', 'refund_id', 'refund_failed']),
            $payments,
            DB::table('payment_chargebacks')->whereIn('payment_id', $payments->pluck('id'))->orderBy('id')->pluck('amount_cent', 'id'),
            // While one is under way the screen does not say how much is owed.
            DB::table('payment_refund_requests')->whereIn('payment_id', $payments->pluck('id'))->orderBy('payment_id')->pluck('token'),
        ]));
    }

    /** Says in the Control Panel that somebody has to look. */
    public function flag(string $problem): void
    {
        $this->problems(fn (array $problems) => [...$problems, $problem]);
    }

    /** These are done, if they were there. */
    public function settle(string ...$done): void
    {
        $this->problems(fn (array $problems) => array_diff($problems, $done));
    }

    /** @param Closure(list<string>): array<string> $change */
    private function problems(Closure $change): void
    {
        DB::transaction(function () use ($change): void {
            $all = explode(',', (string) self::query()->whereKey($this->id)->lockForUpdate()->toBase()->value('problem'));
            $problems = array_intersect(self::PROBLEMS, $change($all));

            self::query()->whereKey($this->id)->update(['problem' => $problems === [] ? null : implode(',', $problems)]);
        }, 3);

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
