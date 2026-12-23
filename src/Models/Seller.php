<?php

namespace Goldnead\Tickets\Models;

use Goldnead\BrandContext\Concerns\HasBrand;
use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\Tickets\MollieConnect;
use Goldnead\Tickets\Support\ConnectedMollie;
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
 * @property array<string, mixed>|null $mollie their own account, see {@see MollieConnect}
 * @property string|null $owner_type
 * @property string|null $owner_id
 */
class Seller extends Model
{
    use HasBrand;

    /** The payment account of this site belongs to this seller. */
    public const PAYOUT_SITE = 'site';

    protected $table = 'ticket_sellers';

    /** The keys to their money. Nothing that prints a seller may print them. */
    protected $hidden = ['mollie'];

    protected $casts = ['mollie' => 'encrypted:array'];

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
     * The account this seller's money goes to, or null when there is none that
     * can take any right now.
     *
     * The one place that decides it. A seller without an account of their own
     * must never fall back to the site's: the money would land with somebody
     * else.
     */
    public function gateway(): ?PaymentGateway
    {
        return match ($this->accountState()) {
            'site' => app(PaymentGateway::class),
            'ready' => new ConnectedMollie(app(MollieConnect::class), $this),
            default => null,
        };
    }

    /**
     * `site`: the site's account is theirs. `ready`: their own at Mollie is
     * connected and can take money. `waiting`: Mollie is still checking them.
     * `lost`: they took the access back at Mollie. `none`: no account.
     */
    public function accountState(): string
    {
        return match (true) {
            $this->payout === self::PAYOUT_SITE => 'site',
            $this->mollie === null => 'none',
            $this->mollie['lost'] ?? false => 'lost',
            ($this->mollie['can_receive'] ?? false) || MollieConnect::isTest() => 'ready',
            default => 'waiting',
        };
    }
}
