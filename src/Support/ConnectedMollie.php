<?php

namespace Goldnead\Tickets\Support;

use Goldnead\StatamicPayments\Gateways\MollieGateway;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\CheckoutSession;
use Goldnead\StatamicPayments\Support\RemotePayment;
use Goldnead\Tickets\Models\Seller;
use Goldnead\Tickets\MollieConnect;
use Illuminate\Support\Str;
use LogicException;
use Mollie\Api\MollieApiClient;
use RuntimeException;

/**
 * Mollie, on the account of a seller instead of the site's.
 *
 * It has a handle of its own, so that statamic-payments never asks the site's
 * account about a payment that is not there. One handle for all sellers: which
 * of them a payment belongs to is written on the payment.
 */
class ConnectedMollie extends MollieGateway
{
    public const PROVIDER = 'mollie-connect';

    /** @param Seller|null $seller Null: whoever the payment in question belongs to. */
    public function __construct(private MollieConnect $connect, private ?Seller $seller = null)
    {
        parent::__construct(app(MollieApiClient::class));
    }

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function supportsFollowUp(): bool
    {
        return false;
    }

    public function supportsMandateUpdate(): bool
    {
        return false;
    }

    public function supportsSubscriptions(): bool
    {
        return false;
    }

    public function createPayment(array $payload): CheckoutSession
    {
        $id = $this->seller->id ?? throw new LogicException('statamic-tickets: a payment needs a seller.');
        // The lock waits for somebody who is disconnecting the account right
        // now. This payment is written down here already, so either they have
        // seen it and leave the account, or it is gone and nothing is charged.
        $seller = Seller::query()->withoutGlobalScopes()->sharedLock()->findOrFail($id);
        $this->signIn($seller);

        $payload['profileId'] = $seller->mollie['profile'];
        // What the site's account offers is not what this one does. Without a
        // list Mollie shows the methods the seller has switched on.
        unset($payload['method']);

        // Mollie sends only the id of the payment. The address says whose it is.
        // What comes before the path stays: a tunnel, or the folder of the site.
        $url = $payload['webhookUrl'] ?? '';
        $path = strpos($url, route('statamic-payments.webhook', [], false));
        $base = $path === false ? Str::match('#^https?://[^/]+#', $url) : substr($url, 0, $path);

        if ($base !== '') {
            $payload['webhookUrl'] = $base.route('tickets.mollie.webhook', ['ticketSeller' => $seller->uuid], false);
        }

        return parent::createPayment($payload);
    }

    public function fetch(string $providerId): RemotePayment
    {
        $payment = $this->signInFor($providerId);
        $remote = parent::fetch($providerId);

        // An id nobody here knows is matched by the note on the payment, and
        // whoever owns the account can write there what they like. A note about
        // somebody else's order is not believed.
        if ($payment === null && $this->ownerOf(Payment::query()->withoutGlobalScopes()->find($remote->metadata['payment_id'] ?? null)) !== $this->seller?->id) {
            return new RemotePayment(...['metadata' => []] + get_object_vars($remote));
        }

        return $remote;
    }

    public function closeCheckout(string $providerId): void
    {
        $this->signInFor($providerId);

        parent::closeCheckout($providerId);
    }

    public function refund(string $target, int $amountCent, string $currency, string $token): array
    {
        $this->signInFor($target);

        return parent::refund($target, $amountCent, $currency, $token);
    }

    public function refundsFor(string $target, bool $includeUnsettled = false): array
    {
        $this->signInFor($target);

        return parent::refundsFor($target, $includeUnsettled);
    }

    /** Not the key of this site, so nobody is told to check that one. {@see MollieConnect::signIn()} gets a new one. */
    protected function keyRejected(string $providerId, int $status): void {}

    private function signIn(Seller $seller): void
    {
        $this->client = $this->connect->signIn($seller);
    }

    /** @return Payment|null the payment here with this id at Mollie */
    private function signInFor(string $providerId): ?Payment
    {
        $payment = Payment::query()->withoutGlobalScopes()
            ->where('provider', self::PROVIDER)->where('provider_id', $providerId)->first();
        $owner = $this->ownerOf($payment);

        if ($payment !== null && $this->seller !== null && $owner !== $this->seller->id) {
            throw new RuntimeException("statamic-tickets: payment {$providerId} is not on the account of seller {$this->seller->id}.");
        }

        $this->signIn($this->seller ?? Seller::query()->withoutGlobalScopes()->findOrFail($owner));

        return $payment;
    }

    private function ownerOf(?Payment $payment): ?int
    {
        $owner = $payment?->provider === self::PROVIDER ? $payment->meta['ticket_seller'] ?? null : null;

        return $owner === null ? null : (int) $owner;
    }
}
