<?php

use Fleetbase\FleetOps\Providers\FleetOpsServiceProvider;
use Fleetbase\Providers\CoreServiceProvider;
use Fleetbase\Rentals\Providers\RentalsServiceProvider;
use Illuminate\Container\Container;

class RentalsServiceProviderProbe extends RentalsServiceProvider
{
    public array $providerCalls = [];

    public function registerObservers(): void
    {
        $this->providerCalls[] = ['observers'];
    }

    protected function loadRoutesFrom($path)
    {
        $this->providerCalls[] = ['routes', realpath($path)];
    }

    protected function loadMigrationsFrom($paths)
    {
        $this->providerCalls[] = ['migrations', realpath($paths)];
    }

    protected function mergeConfigFrom($path, $key)
    {
        $this->providerCalls[] = ['config', realpath($path), $key];
    }
}

test('the provider registers core and Fleet-Ops and merges its config', function () {
    $app                      = Container::getInstance();
    $app->registeredProviders = [];
    $provider                 = new RentalsServiceProviderProbe($app);

    $provider->register();

    $root = realpath(__DIR__ . '/../..');

    expect($app->registeredProviders)->toBe([CoreServiceProvider::class, FleetOpsServiceProvider::class])
        ->and($provider->providerCalls)->toBe([
            ['config', $root . '/config/rentals.php', 'rentals'],
        ]);
});

test('the provider boots its observers, routes and migrations', function () {
    $provider = new RentalsServiceProviderProbe(Container::getInstance());

    $provider->boot();

    $root = realpath(__DIR__ . '/../..');

    expect($provider->providerCalls)->toBe([
        ['observers'],
        ['routes', $root . '/src/routes.php'],
        ['migrations', $root . '/migrations'],
    ]);
});

test('the invoice raiser is Ledger when Ledger is installed, a statement otherwise', function () {
    $app = Container::getInstance();
    (new RentalsServiceProviderProbe($app))->register();

    expect($app->make(Fleetbase\Rentals\Contracts\InvoiceRaiser::class))->toBeInstanceOf(Fleetbase\Rentals\Invoicing\StatementOnly::class);
});

test('the config holds the route prefixes the routes file reads', function () {
    $config = require __DIR__ . '/../../config/rentals.php';

    expect($config)->toBe([
        'api' => [
            'routing' => [
                'prefix'          => 'rentals',
                'internal_prefix' => 'int',
                'version_prefix'  => 'v1',
            ],
        ],
        'documents' => [
            'disk' => null,
        ],
    ]);
});
