<?php

namespace Goldnead\Tickets\Tests;

use Carbon\CarbonImmutable;
use Goldnead\Events\Models\Event;
use Goldnead\Events\Models\Occurrence;
use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\Tickets\BoxOffice;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Sale;
use Goldnead\Tickets\Models\Seller;
use Goldnead\Tickets\Sales;
use Goldnead\Tickets\ServiceProvider;
use Goldnead\Tickets\Support\Quote;
use Goldnead\Tickets\Tests\Fakes\FakeProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Statamic\Addons\Manifest;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use Statamic\Testing\AddonTestCase;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

abstract class TestCase extends AddonTestCase
{
    use PreventsSavingStacheItemsToDisk;
    use RefreshDatabase;

    protected string $addonServiceProvider = ServiceProvider::class;

    protected FakeProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new FakeProvider;
        $this->app->instance(PaymentGateway::class, $this->provider);
    }

    protected function getPackageProviders($app): array
    {
        return [
            ...parent::getPackageProviders($app),
            \Goldnead\BrandContext\ServiceProvider::class,
            \Goldnead\Events\ServiceProvider::class,
            \Goldnead\StatamicPayments\ServiceProvider::class,
        ];
    }

    /**
     * Statamic boots only the addons in its manifest, and the test case puts
     * just this one in there. The two it is built on need theirs as well, or
     * their tables do not exist.
     */
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $manifest = $app->make(Manifest::class);

        foreach (['events' => \Goldnead\Events\ServiceProvider::class, 'payments' => \Goldnead\StatamicPayments\ServiceProvider::class] as $slug => $provider) {
            $manifest->manifest["goldnead/statamic-{$slug}"] = [
                'id' => "goldnead/statamic-{$slug}",
                'slug' => $slug === 'payments' ? 'statamic-payments' : $slug,
                'version' => 'dev-main',
                'namespace' => substr($provider, 0, (int) strrpos($provider, '\\')),
                'autoload' => 'src',
                'provider' => $provider,
            ];
        }
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', self::connection());
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('t', 32)));
        $app['config']->set('app.url', 'https://choir.test');
        // Neither UTC nor a zone the tests use, or a missing conversion would
        // look like a correct one.
        $app['config']->set('app.timezone', 'America/Chicago');
        $app['config']->set('statamic.system.multisite', false);
        // More than one user, for the permissions.
        $app['config']->set('statamic.editions.pro', true);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('mail.default', 'array');
        $app['config']->set('auth.providers.users.driver', 'statamic');
    }

    /** @return array<string, mixed> SQLite in memory, or the server `DB_DRIVER` names */
    public static function connection(): array
    {
        $driver = env('DB_DRIVER', 'sqlite');

        return $driver === 'sqlite'
            ? ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]
            : [
                'driver' => $driver,
                'host' => env('DB_HOST', '127.0.0.1'),
                'port' => env('DB_PORT'),
                'database' => env('DB_DATABASE', 'tickets_test'),
                'username' => env('DB_USERNAME'),
                'password' => env('DB_PASSWORD'),
                'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8',
                'prefix' => '',
            ] + ($driver === 'mysql' ? ['collation' => 'utf8mb4_unicode_ci', 'strict' => true] : []);
    }

    protected function date(array $attributes = []): Occurrence
    {
        $event = Event::query()->create([
            'title' => 'Winterkonzert', 'slug' => 'winterkonzert-'.uniqid(), 'type' => 'concert', 'status' => 'published',
            'visibility' => 'public', 'timezone' => 'Europe/Berlin',
        ]);

        return $event->occurrences()->create($attributes + [
            'starts_at' => CarbonImmutable::now('Europe/Berlin')->addMonth()->setTime(19, 0)->utc(),
            'venue_name' => 'Stadtkirche',
            'venue_city' => 'Karlsruhe',
        ]);
    }

    protected function seller(array $attributes = []): Seller
    {
        return Seller::query()->create($attributes + [
            'name' => 'Chor Klangfarben e. V.', 'address' => "Musterweg 1\n76131 Karlsruhe", 'email' => 'chor@example.test',
            'payout' => Seller::PAYOUT_SITE,
        ]);
    }

    /** Regular for 15 €, reduced for 9.50 €. */
    protected function sale(array $attributes = [], ?array $types = null, ?Occurrence $date = null): Sale
    {
        return app(Sales::class)->save(new Sale, $attributes + [
            'occurrence_id' => ($date ?? $this->date())->id,
            'seller_id' => $attributes['seller_id'] ?? $this->seller()->id,
            'capacity' => 100,
        ], $types ?? [
            ['name' => 'Normalpreis', 'price_cent' => 1500],
            ['name' => 'Ermäßigt', 'price_cent' => 950],
        ])->fresh();
    }

    /**
     * Orders without a browser.
     *
     * @param  list<int>  $quantities  by position of the type
     * @return string the address to go to next
     */
    protected function order(Sale $sale, array $quantities, string $session = 'browser-1', string $email = 'gast@example.test'): string
    {
        $sale = $sale->fresh();
        $wanted = [];

        foreach ($quantities as $position => $quantity) {
            $wanted[$sale->types[$position]->uuid] = $quantity;
        }

        return app(BoxOffice::class)->order(Quote::for($sale, $wanted), 'Gerda Gast', $email, $session);
    }

    protected function lastOrder(): Order
    {
        return Order::query()->latest('id')->firstOrFail();
    }

    /** The provider reports: this is how it went. */
    protected function providerSays(string $status, ?string $id = null): void
    {
        $id ??= $this->provider->lastId();
        $this->provider->payments[$id]['status'] = $status;

        $this->post(route('statamic-payments.webhook'), ['id' => $id])->assertSuccessful();
    }

    protected function paidOrder(Sale $sale, array $quantities, string $session = 'browser-1'): Order
    {
        $this->order($sale, $quantities, $session);
        $this->providerSays(Payment::STATUS_PAID);

        return $this->lastOrder();
    }

    /** @param list<string>|null $permissions Null for a super user. */
    protected function signIn(?array $permissions = null): void
    {
        $user = User::make()->email('cp@example.test');

        if ($permissions === null) {
            $user->makeSuper();
        } else {
            Role::make('role')->permissions(['access cp', ...$permissions])->save();
            $user->assignRole('role');
        }

        $user->save();
        $this->actingAs($user);
    }
}
