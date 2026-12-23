<?php

namespace Goldnead\Tickets\Tests\Fakes;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mollie\Api\Fake\MockMollieClient;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Http\PendingRequest;
use Mollie\Api\Http\Requests\CancelPaymentRequest;
use Mollie\Api\Http\Requests\CreatePaymentRefundRequest;
use Mollie\Api\Http\Requests\CreatePaymentRequest;
use Mollie\Api\Http\Requests\GetOnboardingStatusRequest;
use Mollie\Api\Http\Requests\GetOrganizationRequest;
use Mollie\Api\Http\Requests\GetPaginatedPaymentRefundsRequest;
use Mollie\Api\Http\Requests\GetPaginatedProfilesRequest;
use Mollie\Api\Http\Requests\GetPaymentRequest;
use Mollie\Api\MollieApiClient;

/**
 * Mollie with more than one account in it. A key opens one of them, and what is
 * in the others does not exist for it, as in real life.
 *
 * Behind Mollie's own client, so that everything up to the request is real.
 */
class FakeMollie
{
    /** @var array<string, array{verified: bool, receives: bool, revoked: bool}> */
    public array $accounts = [];

    /** @var array<string, array{account: string, status: string, payload: array<string, mixed>}> */
    public array $payments = [];

    /** @var list<array{account: string, payment: string, value: string}> */
    public array $refunds = [];

    /** @var list<string> */
    public array $revoked = [];

    /** How often somebody asked for a key. */
    public int $keysGiven = 0;

    /** What the key server answers instead of a key. */
    public ?int $keysFailWith = null;

    /** @var array<string, list<array<string, mixed>>> as Mollie answers them, by payment */
    private array $refundsOf = [];

    /** @var array<string, string> key → account */
    private array $keys = [];

    public static function install(): self
    {
        $mollie = new self;
        config()->set('tickets.mollie', ['client_id' => 'app_site', 'client_secret' => 'secret', 'test' => false]);
        app()->bind(MollieApiClient::class, fn () => new MockMollieClient([
            CreatePaymentRequest::class => $mollie->answer(...),
            GetPaymentRequest::class => $mollie->answer(...),
            CancelPaymentRequest::class => $mollie->answer(...),
            CreatePaymentRefundRequest::class => $mollie->answer(...),
            GetPaginatedPaymentRefundsRequest::class => $mollie->answer(...),
            GetPaginatedProfilesRequest::class => $mollie->answer(...),
            GetOnboardingStatusRequest::class => $mollie->answer(...),
            GetOrganizationRequest::class => $mollie->answer(...),
        ], true));
        Http::fake(['https://api.mollie.com/oauth2/tokens' => $mollie->giveKey(...)]);

        return $mollie;
    }

    public function account(string $name, bool $verified = true, bool $receives = true): self
    {
        $this->accounts[$name] = ['verified' => $verified, 'receives' => $receives, 'revoked' => false];

        return $this;
    }

    /** All keys given out so far stop working. The next one is asked for with the refresh token. */
    public function forgetKeys(): void
    {
        $this->keys = [];
    }

    public function lastId(): string
    {
        return (string) array_key_last($this->payments);
    }

    private function giveKey(Request $request): mixed
    {
        if (! $request->hasHeader('Authorization', 'Basic '.base64_encode('app_site:secret'))) {
            return Http::response(['error' => 'invalid_client'], 401);
        }

        if ($request->method() === 'DELETE') {
            $this->revoked[] = $request['token'];

            return Http::response(null, 204);
        }

        $this->keysGiven++;

        if ($this->keysFailWith !== null) {
            return Http::response(['error' => 'server_error'], $this->keysFailWith);
        }

        // "code-Klangfarben" or "refresh-Klangfarben"
        $account = substr(strstr($request['code'] ?? $request['refresh_token'], '-'), 1);

        if (! isset($this->accounts[$account]) || $this->accounts[$account]['revoked']) {
            return Http::response(['error' => 'invalid_grant'], 400);
        }

        $key = 'access_'.$account.$this->keysGiven.str_repeat('x', 30);
        $this->keys[$key] = $account;

        return Http::response(['access_token' => $key, 'refresh_token' => 'refresh-'.$account, 'expires_in' => 3600, 'token_type' => 'bearer']);
    }

    private function answer(PendingRequest $request): MockResponse
    {
        $account = $this->keys[str_replace('Bearer ', '', (string) $request->headers()->get('Authorization'))] ?? null;

        if ($account === null) {
            return MockResponse::error(401, 'Unauthorized Request', 'Missing authentication, or failed to authenticate');
        }

        $path = explode('/', substr((string) strstr(strtok($request->url(), '?') ?: '', '/v2/'), 4));
        $payload = $request->payload()?->all() ?? [];

        if ($path[0] === 'organizations') {
            return MockResponse::ok(['resource' => 'organization', 'id' => 'org_'.$account, 'name' => $account]);
        }

        if ($path[0] === 'onboarding') {
            return MockResponse::ok(['resource' => 'onboarding', 'status' => 'completed', 'canReceivePayments' => $this->accounts[$account]['receives']]);
        }

        if ($path[0] === 'profiles') {
            return $this->list('profiles', [
                ['resource' => 'profile', 'id' => 'pfl_'.$account, 'status' => $this->accounts[$account]['verified'] ? 'verified' : 'unverified'],
            ]);
        }

        if (count($path) === 1) {
            $id = 'tr_'.bin2hex(random_bytes(6));
            $this->payments[$id] = ['account' => $account, 'status' => 'open', 'payload' => $payload];

            return $this->payment($id);
        }

        // Test payments and real ones do not know each other either.
        $isTest = (bool) ($payload['testmode'] ?? $request->query()->get('testmode') ?? false);

        if (($this->payments[$path[1]]['account'] ?? null) !== $account || ($this->payments[$path[1]]['payload']['testmode'] ?? false) !== $isTest) {
            return MockResponse::notFound('No payment exists with token '.$path[1].'.');
        }

        if (count($path) === 2) {
            if ($request->method() === 'DELETE') {
                $this->payments[$path[1]]['status'] = 'canceled';
            }

            return $this->payment($path[1]);
        }

        if ($request->method() === 'POST') {
            $this->refunds[] = ['account' => $account, 'payment' => $path[1], 'value' => $payload['amount']['value']];
            $this->refundsOf[$path[1]][] = $refund = [
                'resource' => 'refund', 'id' => 're_'.count($this->refunds), 'status' => 'refunded', 'paymentId' => $path[1],
                'amount' => $payload['amount'], 'metadata' => $payload['metadata'],
            ];

            return MockResponse::created($refund);
        }

        return $this->list('refunds', $this->refundsOf[$path[1]] ?? []);
    }

    private function payment(string $id): MockResponse
    {
        $payment = $this->payments[$id];

        return MockResponse::ok([
            'resource' => 'payment', 'id' => $id, 'mode' => 'live', 'status' => $payment['status'],
            'amount' => $payment['payload']['amount'], 'metadata' => $payment['payload']['metadata'] ?? null,
            '_links' => ['checkout' => ['href' => 'https://pay.test/'.$id, 'type' => 'text/html']],
        ]);
    }

    /** @param list<array<string, mixed>> $items */
    private function list(string $name, array $items): MockResponse
    {
        return MockResponse::ok(['count' => count($items), '_embedded' => [$name => $items], '_links' => ['next' => null, 'previous' => null]]);
    }
}
