<?php

namespace Fleetbase\Rentals\Providers;

use Fleetbase\FleetOps\Providers\FleetOpsServiceProvider;
use Fleetbase\Providers\CoreServiceProvider;
use Fleetbase\Rentals\Console\Commands\PurgeRenterDocuments;
use Fleetbase\Rentals\Console\Commands\SendRentalReminders;
use Fleetbase\Rentals\Contracts\InvoiceRaiser;
use Fleetbase\Rentals\Events\RentalCheckedOut;
use Fleetbase\Rentals\Events\RentalConfirmed;
use Fleetbase\Rentals\Invoicing\LedgerInvoiceRaiser;
use Fleetbase\Rentals\Invoicing\StatementOnly;
use Fleetbase\Rentals\Listeners\MarkRentalPaid;
use Fleetbase\Rentals\Listeners\SendRentalAgreement;
use Fleetbase\Rentals\Listeners\SendRentalConfirmation;
use Fleetbase\Rentals\Notifications\RentalDepositRefundDue;
use Fleetbase\Rentals\Notifications\RentalLicenceExpiring;
use Fleetbase\Rentals\Notifications\RentalPickupDue;
use Fleetbase\Rentals\Notifications\RentalReturnDue;
use Fleetbase\Rentals\Notifications\RentalReturnOverdue;
use Fleetbase\Rentals\Support\Integrations;
use Fleetbase\Rentals\Support\Reporting\RentalsReportSchema;
use Fleetbase\Support\NotificationRegistry;
use Fleetbase\Support\Reporting\ReportSchemaRegistry;
use Illuminate\Support\Facades\Event;

if (!class_exists(CoreServiceProvider::class)) {
    throw new \Exception('Vehicle Rentals cannot be loaded without `fleetbase/core-api` installed!');
}

if (!class_exists(FleetOpsServiceProvider::class)) {
    throw new \Exception('Vehicle Rentals cannot be loaded without `fleetbase/fleetops-api` installed!');
}

/**
 * Vehicle Rentals service provider.
 *
 * Rentals attach to Fleet-Ops vehicles and customers, so Fleet-Ops is required.
 * Ledger is optional: see Fleetbase\Rentals\Support\Integrations.
 */
class RentalsServiceProvider extends CoreServiceProvider
{
    /**
     * The observers registered with the service provider.
     *
     * @var array
     */
    public $observers = [];

    /**
     * The console commands registered with the service provider.
     *
     * @var array
     */
    public $commands = [
        SendRentalReminders::class,
        PurgeRenterDocuments::class,
    ];

    /**
     * The staff notices, offered under Settings › Notifications so each company chooses who gets them.
     */
    public const NOTIFICATIONS = [
        RentalPickupDue::class,
        RentalReturnDue::class,
        RentalReturnOverdue::class,
        RentalDepositRefundDue::class,
        RentalLicenceExpiring::class,
    ];

    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->app->register(CoreServiceProvider::class);
        $this->app->register(FleetOpsServiceProvider::class);
        $this->mergeConfigFrom(__DIR__ . '/../../config/rentals.php', 'rentals');

        // Ledger raises the invoice when it is installed; without it a rental closes with a statement.
        $this->app->bind(InvoiceRaiser::class, fn ($app) => Integrations::ledger() ? $app->make(LedgerInvoiceRaiser::class) : $app->make(StatementOnly::class));

        // The rental tables, for the Rentals custom reports page.
        $this->callAfterResolving(ReportSchemaRegistry::class, fn (ReportSchemaRegistry $registry) => (new RentalsReportSchema())->registerReportSchema($registry));
    }

    /**
     * Bootstrap any package services.
     *
     * @return void
     */
    public function boot()
    {
        $this->registerObservers();
        $this->registerCommands();
        $this->scheduleCommands(function ($schedule) {
            $schedule->command('rentals:remind')->everyFifteenMinutes()->withoutOverlapping()->storeOutputInDb();
            $schedule->command('rentals:purge-documents')->dailyAt('03:30')->withoutOverlapping()->storeOutputInDb();
        });
        NotificationRegistry::register(static::NOTIFICATIONS);
        Event::listen(RentalCheckedOut::class, SendRentalAgreement::class);
        Event::listen(RentalConfirmed::class, SendRentalConfirmation::class);
        if (Integrations::ledger()) {
            Event::listen('eloquent.updated: ' . Integrations::LEDGER_INVOICE, MarkRentalPaid::class . '@invoiceUpdated');
        }
        $this->loadRoutesFrom(__DIR__ . '/../routes.php');
        $this->loadMigrationsFrom(__DIR__ . '/../../migrations');
    }
}
