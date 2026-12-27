<?php

namespace Goldnead\Tickets;

use Goldnead\Events\Enums\OccurrenceStatus;
use Goldnead\Events\Models\Occurrence;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\ProviderUnavailable;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Exceptions\MollieRefused;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Sale;
use Goldnead\Tickets\Models\Seller;
use Goldnead\Tickets\Support\ConnectedMollie;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mollie\Api\Exceptions\MollieException;
use Mollie\Api\MollieApiClient;
use Throwable;

/**
 * Lets a seller connect their own Mollie account, so that the money for their
 * tickets goes to them and never through this site.
 *
 * Works the same from the Control Panel and from a site with screens of its
 * own: send the person to {@see self::url()}, they come back to where you say.
 * Whoever calls it has to make sure first that they may act for the seller.
 *
 * @see https://docs.mollie.com/docs/authentication-via-oauth
 */
class MollieConnect
{
    private const AUTHORIZE = 'https://my.mollie.com/oauth2/authorize';

    private const TOKENS = 'https://api.mollie.com/oauth2/tokens';

    /** Everything at once: a scope added later means asking every seller again. */
    private const SCOPES = 'payments.read payments.write refunds.read refunds.write profiles.read organizations.read onboarding.read';

    private const SESSION = 'tickets.mollie';

    /** Whether this site is registered with Mollie as an app sellers can connect to. */
    public function isAvailable(): bool
    {
        return filled(config('tickets.mollie.client_id')) && filled(config('tickets.mollie.client_secret'));
    }

    /**
     * Where the seller agrees, on Mollie's site.
     *
     * The state ties the answer to this browser. Without it somebody could make
     * a choir's browser finish a connection to an account of their own, and the
     * choir's money would go there.
     *
     * @param  string  $returnTo  Where they land afterwards. `success` or `error` in the session says how it went.
     */
    public function url(Seller $seller, string $returnTo): string
    {
        $state = Str::random(40);
        session()->put(self::SESSION, ['state' => $state, 'seller' => $seller->id, 'return' => $returnTo]);

        return self::AUTHORIZE.'?'.http_build_query([
            'client_id' => config('tickets.mollie.client_id'),
            'redirect_uri' => route('tickets.mollie.callback'),
            'state' => $state,
            'scope' => self::SCOPES,
            'response_type' => 'code',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The seller is back from Mollie.
     *
     * @return array{Seller, string} the seller, and where they want to go
     */
    public function pending(Request $request): array
    {
        $pending = $request->session()->pull(self::SESSION);
        $state = $request->query('state');

        abort_unless(is_array($pending) && is_string($state) && hash_equals($pending['state'], $state), 403);

        return [Seller::query()->withoutGlobalScopes()->findOrFail($pending['seller']), $pending['return']];
    }

    /** @throws MollieRefused */
    public function connect(Seller $seller, string $code): void
    {
        $answer = $this->ask(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => route('tickets.mollie.callback')]);

        if (! $answer->successful()) {
            throw MollieRefused::because('not_connected');
        }

        $keys = $this->keys($answer);
        $client = $this->client($keys['access_token']);
        $organization = $client->organizations->current();
        $account = $keys + $this->look($client) + [
            'organization' => (string) $organization->id,
            'name' => (string) $organization->name,
            'lost' => false,
        ];

        DB::transaction(function () use ($seller, $account): void {
            $known = $this->hold($seller)->mollie;

            // The payments of the old account could neither be confirmed nor
            // refunded with the keys of the new one.
            if ($known !== null && $known['organization'] !== $account['organization'] && $this->isInUse($seller)) {
                throw MollieRefused::because('other_account', ['name' => $known['name']]);
            }

            $this->remember($seller, $account);
        });
    }

    /** @throws MollieRefused */
    public function disconnect(Seller $seller): void
    {
        $key = DB::transaction(function () use ($seller): ?string {
            $current = $this->hold($seller);

            if ($this->isInUse($seller)) {
                throw MollieRefused::because('in_use');
            }

            $key = $current->mollie['refresh_token'] ?? null;
            $current->update(['mollie' => null]);

            return $key;
        });

        $seller->refresh();

        if ($key === null) {
            return;
        }

        // Ours is gone either way. Mollie forgetting it as well is a courtesy.
        try {
            $this->http()->delete(self::TOKENS, ['token_type_hint' => 'refresh_token', 'token' => $key])->throw();
        } catch (Throwable $e) {
            Log::notice('statamic-tickets: Mollie did not revoke the access of a seller who disconnected.', ['seller' => $seller->id, 'exception' => $e->getMessage()]);
        }
    }

    /**
     * Asks again whether Mollie pays out to this seller, and which profile to use.
     *
     * Mollie checks new customers for days, and nobody is told when it is done.
     */
    public function check(Seller $seller): void
    {
        $this->remember($seller, $this->look($this->signIn($seller)));
    }

    /**
     * Mollie, with the key of this seller.
     *
     * @throws ProviderUnavailable
     */
    public function signIn(Seller $seller): MollieApiClient
    {
        try {
            $client = $this->client($this->key($seller));
        } catch (ProviderUnavailable $e) {
            throw $e;
        } catch (Throwable $e) {
            // Trouble on this side: a key that cannot be read, a busy database.
            // It says nothing about the payment, so Mollie has to call again.
            report($e);

            throw new ProviderUnavailable("statamic-tickets: seller {$seller->id} could not be signed in at Mollie.", 0, $e);
        }

        // Refused although it should still work: the seller has withdrawn the
        // access. Asking for a new key next time brings that to light.
        $client->middleware()->onFatal(function (MollieException $e) use ($seller): void {
            if ($e->getCode() === 401) {
                $this->remember($seller, ['expires_at' => 0]);
            }
        });

        return $client;
    }

    /**
     * A key for this seller's account that works for the next minutes.
     *
     * @throws ProviderUnavailable
     */
    public function key(Seller $seller): string
    {
        if ($this->isFresh($seller)) {
            return $seller->mollie['access_token'];
        }

        // One at a time: two requests must not both ask for a new key and then
        // keep the older answer.
        $key = DB::transaction(function () use ($seller): ?string {
            $current = $this->hold($seller);

            if (! $this->isFresh($current)) {
                if (! isset($current->mollie['refresh_token'])) {
                    return null;
                }

                $answer = $this->ask(['grant_type' => 'refresh_token', 'refresh_token' => $current->mollie['refresh_token']]);

                // Only this answer is about the seller. Every other refusal is
                // about this site, and must not cut off all of them.
                if ($answer->json('error') === 'invalid_grant') {
                    Log::error('statamic-tickets: a seller has withdrawn the access to their Mollie account. They cannot sell until they connect again.', ['seller' => $current->id]);
                    $current->update(['mollie' => ['lost' => true] + $current->mollie]);

                    return null;
                }

                if (! $answer->successful()) {
                    Log::error('statamic-tickets: Mollie gave no key for a connected account. Check TICKETS_MOLLIE_CLIENT_ID and TICKETS_MOLLIE_CLIENT_SECRET.', ['seller' => $current->id, 'status' => $answer->status(), 'error' => $answer->json('error')]);

                    throw new ProviderUnavailable("statamic-tickets: Mollie answered {$answer->status()} instead of a key.");
                }

                $current->update(['mollie' => ['lost' => false] + $this->keys($answer) + $current->mollie]);
            }

            return $current->mollie['access_token'];
        });

        $seller->refresh();

        return $key ?? throw new ProviderUnavailable("statamic-tickets: seller {$seller->id} has no working connection to Mollie.");
    }

    private function client(string $key): MollieApiClient
    {
        return app(MollieApiClient::class)->setAccessToken($key)->test($this->isTest());
    }

    public static function isTest(): bool
    {
        return (bool) config('tickets.mollie.test', false);
    }

    /** @return array{profile: string, can_receive: bool} */
    private function look(MollieApiClient $client): array
    {
        $profiles = collect(iterator_to_array($client->profiles->iterator(), false));

        // ponytail: the first verified website profile. Let the seller choose
        // once somebody has several and minds which one it is.
        $profile = $profiles->firstWhere('status', 'verified') ?? $profiles->first() ?? throw MollieRefused::because('no_profile');

        return [
            'profile' => (string) $profile->id,
            'can_receive' => $profile->status === 'verified' && (bool) $client->onboarding->status()->canReceivePayments,
        ];
    }

    /**
     * Whether money may still arrive in the connected account or have to go back from it.
     *
     * Asks the payments whose it is. A sale only says who sells now.
     */
    private function isInUse(Seller $seller): bool
    {
        $payments = Payment::query()->withoutGlobalScopes()
            ->where('provider', ConnectedMollie::PROVIDER)->where('meta->ticket_seller', $seller->id);

        // On its way back, whatever became of the tickets and however old the payment is.
        if ((clone $payments)->whereIn('id', DB::table('payment_refund_requests')->where('created_at', '>', now()->subYear())->select('payment_id'))->exists()) {
            return true;
        }

        // "Refund validity: 365 days", https://docs.mollie.com/docs/cards
        // After that the account is of no use, whatever is still noted here.
        $payments->where('created_at', '>', now()->subYear());

        $isUnsettled = (clone $payments)->where(fn ($query) => $query
            // A bank transfer stays open for 12 (+2) days, long after its seats
            // are back on sale: https://docs.mollie.com/docs/bank-transfer
            ->where(fn ($query) => $query->whereIn('status', [Payment::STATUS_INITIATED, Payment::STATUS_OPEN])->where('created_at', '>', now()->subDays(30)))
            // Paid, but the tickets did not go out. Mollie calls again.
            ->orWhere(fn ($query) => $query->where('status', Payment::STATUS_PAID)
                ->whereNull('fulfilled_at')->whereNull('charged_back_at')->whereColumn('refunded_cent', '<', 'amount_cent')))
            ->exists();

        if ($isUnsettled) {
            return true;
        }

        // Tickets that can still be used, or that were for nothing. As long as the door is open.
        $dates = Occurrence::query()->withoutGlobalScopes()
            ->whereRaw('coalesce(ends_at, starts_at) > ?', [Order::now()->subDay()->toDateTimeString()])->orWhere('status', OccurrenceStatus::Cancelled->value);
        $sales = Sale::query()->withoutGlobalScopes()->whereIn('occurrence_id', $dates->select('id'));

        return Order::query()->whereIn('payment_id', $payments->select('id'))->where(fn ($query) => $query
            // Held as well: the tickets may be going out at this moment.
            ->whereIn('status', [OrderStatus::Held->value, OrderStatus::Overbooked->value])
            // Every problem but this one is about money.
            ->orWhere('problem', '!=', 'not_told')
            ->orWhereHas('tickets', fn ($query) => $query->where('status', TicketStatus::Valid->value)->where(fn ($query) => $query
                ->whereNotNull('refund_requested_at')->orWhereIn('sale_id', $sales->select('id')))))
            ->exists();
    }

    /** The account as it is now. Nobody else changes it until the transaction is over. */
    private function hold(Seller $seller): Seller
    {
        return Seller::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($seller->id);
    }

    private function isFresh(Seller $seller): bool
    {
        return ($seller->mollie['expires_at'] ?? 0) > now()->getTimestamp() + 300;
    }

    /**
     * @param  Seller  $seller  As they were when Mollie was asked.
     * @param  array<string, mixed>  $facts
     */
    private function remember(Seller $seller, array $facts): void
    {
        DB::transaction(function () use ($seller, $facts): void {
            $current = $this->hold($seller);

            // Disconnected while Mollie was being asked, or connected to another
            // account. One without keys would look connected and could not be
            // used or removed, and what is true of the old one is not of the new.
            if (! isset($facts['refresh_token'])
                && ($current->mollie === null || $current->mollie['organization'] !== ($seller->mollie['organization'] ?? null))) {
                return;
            }

            $current->update(['mollie' => $facts + ($current->mollie ?? [])]);
        });

        $seller->refresh();
    }

    /** @return array{access_token: string, refresh_token: string, expires_at: int} */
    private function keys(Response $answer): array
    {
        return [
            'access_token' => (string) $answer->json('access_token'),
            'refresh_token' => (string) $answer->json('refresh_token'),
            'expires_at' => now()->getTimestamp() + (int) $answer->json('expires_in'),
        ];
    }

    /** @param array<string, string> $grant */
    private function ask(array $grant): Response
    {
        try {
            $answer = $this->http()->post(self::TOKENS, $grant);
        } catch (ConnectionException $e) {
            throw new ProviderUnavailable('statamic-tickets: Mollie could not be asked for a key: '.$e->getMessage(), 0, $e);
        }

        return $answer;
    }

    private function http(): PendingRequest
    {
        return Http::asForm()->timeout(10)
            ->withBasicAuth((string) config('tickets.mollie.client_id'), (string) config('tickets.mollie.client_secret'));
    }
}
