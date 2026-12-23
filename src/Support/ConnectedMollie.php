<?php

namespace Goldnead\Tickets\Support;

use Goldnead\StatamicPayments\Gateways\MollieGateway;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\CheckoutSession;
use Goldnead\StatamicPayments\Support\RemotePayment;
use Goldnead\Tickets\Models\Seller;
use Goldnead\Tickets\MollieConnect;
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

    /** Whose key the client has right now. */
    private ?Seller $signedIn = null;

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
        $seller = $this->seller ?? throw new LogicException('statamic-tickets: a payment needs a seller.');
        $this->signIn($seller);

        $payload['profileId'] = $seller->mollie['profile'];
        // What the site's account offers is not what this one does. Without a
        // list Mollie shows the methods the seller has switched on.
        unset($payload['method']);

        // Mollie sends only the id of the payment. The address says whose it is.
        // Host and port stay as configured, for a site behind a tunnel.
        if (isset($payload['webhookUrl']) && preg_match('#^https?://[^/]+#', $payload['webhookUrl'], $host) === 1) {
            $payload['webhookUrl'] = $host[0].route('tickets.mollie.webhook', ['ticketSeller' => $seller->uuid], false);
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

    protected function keyRejected(string $providerId, int $status): void
    {
        if ($this->signedIn !== null) {
            $this->connect->distrust($this->signedIn);
        }
    }

    private function signIn(Seller $seller): void
    {
        $this->signedIn = $seller;
        $this->client = $this->connect->client($this->connect->key($seller));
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
