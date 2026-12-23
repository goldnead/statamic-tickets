<?php

namespace Goldnead\Tickets;

use Goldnead\Accounts\Facades\Accounts;
use Goldnead\BrandContext\Settings\SettingsRegistry;
use Goldnead\Events\Models\Event as CalendarEvent;
use Goldnead\Events\Models\Occurrence;
use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicPayments\Support\Gateways;
use Goldnead\Tickets\Integrations\PersonalData;
use Goldnead\Tickets\Support\ConnectedMollie;
use Goldnead\Tickets\Support\Settings;
use Illuminate\Console\Scheduling\Schedule;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Permission;
use Statamic\Providers\AddonServiceProvider;

/**
 * Statamic registers the config, the translations, the routes, the commands,
 * the actions, the tag and the listeners from their folders. Only what it does
 * not find by itself is here.
 */
class ServiceProvider extends AddonServiceProvider
{
    protected $viewNamespace = 'tickets';

    // The three values have to match vite.config.js.
    protected $vite = [
        'hotFile' => __DIR__.'/../resources/dist/hot',
        'publicDirectory' => 'resources/dist',
        'input' => ['resources/js/cp.js'],
    ];

    public function register(): void
    {
        parent::register();

        // Early, because the settings below compare against these defaults.
        $this->mergeConfigFrom(__DIR__.'/../config/tickets.php', 'tickets');

        // One instance: it carries the price of the order that is being paid.
        $this->app->singleton(BoxOffice::class);

        // How payments finds the way back to a connected account, for a refund
        // for example.
        $this->callAfterResolving(Gateways::class, fn (Gateways $gateways) => $gateways->register(
            ConnectedMollie::PROVIDER, fn () => new ConnectedMollie(app(MollieConnect::class)),
        ));
    }

    public function boot(): void
    {
        parent::boot();

        // Here and not in bootAddon(): brand-context applies the saved settings
        // in a booted callback, and bootAddon() runs from one as well.
        $this->app->make(SettingsRegistry::class)->register(Settings::class);

        Catalogue::extend(fn (string $handle): ?array => app(BoxOffice::class)->priceOf($handle));
    }

    public function bootAddon(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/tickets')], 'tickets-views');

        // Statamic deletes a date without asking anybody. The database refuses
        // when tickets hang on it; this says why, before it comes to that.
        Occurrence::deleting(fn (Occurrence $date) => app(Sales::class)->letGo([$date->getKey()]));
        CalendarEvent::deleting(fn (CalendarEvent $event) => app(Sales::class)->letGo($event->occurrences()->pluck('id')->all()));

        Nav::extend(fn ($nav) => $nav->create(__('tickets::cp.nav'))
            ->section('Content')
            ->icon('media-ticket')
            ->route('tickets.index')
            ->can('view tickets')
            // Core marks an item with children only on its own address. One that
            // has been a child is marked on everything below it, and with the
            // mark come the breadcrumbs of a single sale.
            ->isChild(true)->isChild(false)
            ->children([
                $nav->item(__('tickets::cp.sellers'))->route('tickets.sellers.index')->can('manage tickets'),
            ]));

        Permission::extend(function (): void {
            Permission::group('tickets', __('tickets::cp.nav'), function (): void {
                Permission::register('view tickets')->label(__('tickets::cp.permission_view'))->children([
                    Permission::make('manage tickets')->label(__('tickets::cp.permission_manage')),
                    // Apart from the rest, because it sends money.
                    Permission::make('refund tickets')->label(__('tickets::cp.permission_refund')),
                ]);
                Permission::register(Settings::settingsPermission())->label(__('tickets::cp.permission_settings'));
            });
        });

        $this->app->booted(function (): void {
            if (class_exists(Accounts::class)) {
                Accounts::contributeData(PersonalData::class);
                Accounts::eraseData(PersonalData::class);
            }
        });
    }

    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('tickets:release')->everyMinute()->withoutOverlapping(10);
        $schedule->command('tickets:refunds')->hourly()->withoutOverlapping(30);
        $schedule->command('tickets:accounts')->hourly()->withoutOverlapping(30);
        $schedule->command('tickets:forget')->daily();
    }
}
