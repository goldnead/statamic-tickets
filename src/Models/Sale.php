<?php

namespace Goldnead\Tickets\Models;

use Carbon\CarbonImmutable;
use Goldnead\BrandContext\Concerns\HasBrand;
use Goldnead\BrandContext\Scopes\BrandScope;
use Goldnead\Events\Models\Occurrence;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Support\Seats;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * The ticket sale for one date.
 *
 * @property int $id
 * @property int $brand_id
 * @property string $uuid
 * @property int $occurrence_id
 * @property int $seller_id
 * @property int $capacity
 * @property int $taken
 * @property int|null $max_per_order
 * @property bool $is_open
 * @property string|null $note
 * @property int $door_version
 * @property Occurrence $occurrence
 * @property Seller $seller
 */
class Sale extends Model
{
    use HasBrand;

    protected $table = 'ticket_sales';

    protected $attributes = ['taken' => 0, 'is_open' => true, 'door_version' => 1];

    protected $casts = [
        'capacity' => 'integer',
        'taken' => 'integer',
        'max_per_order' => 'integer',
        'is_open' => 'boolean',
        'door_version' => 'integer',
    ];

    /** Before HasBrand looks at who is signed in: a sale belongs where its date does. */
    protected static function booting(): void
    {
        static::creating(function (Sale $sale): void {
            $sale->brand_id ??= $sale->occurrence->brand_id;
        });
    }

    protected static function booted(): void
    {
        static::creating(function (Sale $sale): void {
            $sale->uuid ??= (string) Str::uuid();
        });
    }

    /** @return BelongsTo<Occurrence, $this> */
    public function occurrence(): BelongsTo
    {
        // A public page and a queued mail have no brand in context. Whoever may
        // see the sale may see its date, and the date needs its event for the
        // time zone.
        return $this->belongsTo(Occurrence::class)->withoutGlobalScope(BrandScope::class)
            ->with(['event' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)]);
    }

    /** @return BelongsTo<Seller, $this> */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class)->withoutGlobalScope(BrandScope::class);
    }

    /** @return HasMany<TicketType, $this> */
    public function types(): HasMany
    {
        return $this->hasMany(TicketType::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** @return HasMany<Ticket, $this> */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function title(): string
    {
        return (string) $this->occurrence->event?->title;
    }

    /** "Samstag, 12. Dezember 2026, 19:00 Uhr", at the place of the concert. */
    public function when(?CarbonImmutable $at = null): string
    {
        return ($at ?? $this->occurrence->starts_at)
            ->setTimezone($this->occurrence->effectiveTimezone())
            ->locale(app()->getLocale())
            ->translatedFormat(__($this->occurrence->all_day ? 'tickets::public.date_format' : 'tickets::public.datetime_format'));
    }

    public function free(): int
    {
        return max(0, $this->capacity - $this->taken);
    }

    /**
     * What one browser has reserved counts as free for it, or going back from
     * the payment page would say that the last seats are gone. For display;
     * {@see Seats} decides.
     */
    public function seenBy(string $session): self
    {
        $own = $this->tickets()->where('status', TicketStatus::Held->value)
            ->whereHas('order', fn ($query) => $query->where('buyer_key', Order::buyerKey($session)))
            ->pluck('type_id')->countBy();

        foreach ([$this, ...$this->types->each->setRelation('sale', $this)] as $counter) {
            $counter->taken -= $counter === $this ? $own->sum() : $own->get($counter->id, 0);
            // Not a change anybody may save.
            $counter->syncOriginalAttribute('taken');
        }

        return $this;
    }

    public function maxPerOrder(): int
    {
        return max(1, $this->max_per_order ?: (int) config('tickets.max_per_order', 10));
    }

    /** Whether anybody can buy right now, whatever the type. */
    public function isOnSale(): bool
    {
        $presale = $this->occurrence->presale_starts_at;

        return $this->is_open
            && ! $this->occurrence->isCancelled()
            && $this->occurrence->starts_at->isFuture()
            && ($presale === null || $presale->isPast());
    }

    public function url(array $query = []): string
    {
        return route('tickets.sale', ['ticketSale' => $this->uuid] + $query);
    }

    /**
     * The link for the people at the door. It is the key: whoever has it can
     * check guests in, without an account. `door_version` in it is what makes
     * an old link stop working.
     */
    public function doorUrl(string $route = 'tickets.door'): string
    {
        return url(URL::signedRoute($route, [
            'ticketSale' => $this->uuid,
            'version' => $this->door_version,
        ], absolute: false));
    }

    /** Until a day after the end, so a late cloakroom still works and a forwarded link does not for ever. */
    public function doorIsOpen(): bool
    {
        return ($this->occurrence->ends_at ?? $this->occurrence->starts_at)->addDay()->isFuture();
    }
}
