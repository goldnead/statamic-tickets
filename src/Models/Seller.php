<?php

namespace Goldnead\Tickets\Models;

use Goldnead\BrandContext\Concerns\HasBrand;
use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Who sells the tickets, and therefore whose money it is.
 *
 * @property int $id
 * @property int $brand_id
 * @property string $uuid
 * @property string $name
 * @property string $address
 * @property string $email
 * @property string|null $phone
 * @property string|null $tax_note
 * @property string|null $payout
 * @property string|null $owner_type
 * @property string|null $owner_id
 */
class Seller extends Model
{
    use HasBrand;

    /** The payment account of this site belongs to this seller. */
    public const PAYOUT_SITE = 'site';

    protected $table = 'ticket_sellers';

    protected static function booted(): void
    {
        static::creating(function (Seller $seller): void {
            $seller->uuid ??= (string) Str::uuid();
        });
    }

    /** @return HasMany<Sale, $this> */
    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    /**
     * The account this seller's money goes to, or null when there is none.
     *
     * The one place that decides it. A seller without an account of their own
     * must never fall back to the site's: the money would land with somebody
     * else. A connected account (Mollie Connect) becomes a second case here.
     */
    public function gateway(): ?PaymentGateway
    {
        return $this->payout === self::PAYOUT_SITE ? app(PaymentGateway::class) : null;
    }
}
