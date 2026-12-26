<?php

namespace Goldnead\Tickets\Tests\Fakes;

use Closure;
use Goldnead\StatamicPayments\Contracts\ClosesCheckout;
use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\StatamicPayments\Contracts\RefundGateway;
use Goldnead\StatamicPayments\Contracts\RefundHistory;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\CheckoutSession;
use Goldnead\StatamicPayments\Support\ProviderUnavailable;
use Goldnead\StatamicPayments\Support\RefundRejected;
use Goldnead\StatamicPayments\Support\RemotePayment;
use RuntimeException;

/** Stands in for Mollie: remembers payments and does what the test tells it. */
class FakeProvider implements ClosesCheckout, PaymentGateway, RefundGateway, RefundHistory
{
    /** @var array<string, array{status: string, payload: array<string, mixed>}> */
    public array $payments = [];

    /** @var list<array{id: string, amount: int, target: string, token: string, pending?: bool, failed?: bool}> */
    public array $refunds = [];

    public bool $isDown = false;

    /** Some methods cannot be cancelled, a bank transfer for example. */
    public bool $closes = true;

    /** "rejected": a clear no. "timeout": nobody knows. "down": not even reached. */
    public ?string $refundFails = null;

    /** Mollie's usual answer: accepted, and paid out on the next working day. */
    public bool $refundsLater = false;

    /** Happens once, while a payment is being created. */
    public ?Closure $meanwhile = null;

    public function provider(): string
    {
        return 'mollie';
    }

    public function createPayment(array $payload): CheckoutSession
    {
        if ($this->isDown) {
            throw new RuntimeException('The provider is down.');
        }

        [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
        $meanwhile?->__invoke();

        $id = 'tr_'.bin2hex(random_bytes(6));
        $this->payments[$id] = ['status' => Payment::STATUS_OPEN, 'payload' => $payload];

        return new CheckoutSession($id, 'https://pay.test/'.$id);
    }

    public function fetch(string $providerId): RemotePayment
    {
        if ($this->isDown) {
            throw new ProviderUnavailable('The provider is down.');
        }

        return new RemotePayment($providerId, $this->payments[$providerId]['status'], amountCent: null);
    }

    public function closeCheckout(string $providerId): void
    {
        if ($this->isDown) {
            throw new ProviderUnavailable('The provider is down.');
        }

        if ($this->closes && $this->payments[$providerId]['status'] === Payment::STATUS_OPEN) {
            $this->payments[$providerId]['status'] = Payment::STATUS_CANCELED;
        }
    }

    public function refundTarget(string $providerId): string
    {
        if ($this->refundFails === 'down') {
            throw new RuntimeException('Could not resolve host.');
        }

        return $providerId;
    }

    public function refund(string $target, int $amountCent, string $currency, string $token): array
    {
        if ($this->refundFails !== null) {
            throw $this->refundFails === 'rejected' ? new RefundRejected('No balance.', 422) : new RuntimeException('Timeout.');
        }

        $id = 're_'.bin2hex(random_bytes(4));
        $this->refunds[] = ['id' => $id, 'amount' => $amountCent, 'target' => $target, 'token' => $token]
            + ($this->refundsLater ? ['pending' => true] : []);

        return ['reference' => $id, 'completed' => ! $this->refundsLater];
    }

    /** The bank has done its work: the last refund is through, or it is not. */
    public function settleRefund(bool $failed = false): void
    {
        $last = array_key_last($this->refunds);
        unset($this->refunds[$last]['pending']);

        if ($failed) {
            $this->refunds[$last]['failed'] = true;
        }
    }

    public function refundsFor(string $target, bool $includeUnsettled = false): array
    {
        if ($this->isDown) {
            throw new ProviderUnavailable('The provider is down.');
        }

        return array_values(array_filter($this->refunds, fn (array $refund) => $refund['target'] === $target));
    }

    public function lastId(): string
    {
        return (string) array_key_last($this->payments);
    }
}
