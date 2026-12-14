<?php

use Fleetbase\TestSupport\RouteRegistrar;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;

function rentalsRegisteredRoutes(): array
{
    RouteRegistrar::reset();
    Facade::clearResolvedInstance('router');
    Container::getInstance()->instance('router', new RouteRegistrar());

    require __DIR__ . '/../../src/routes.php';

    return RouteRegistrar::$routes;
}

test('Vehicle Rentals registers its console routes', function () {
    $signatures = array_map(
        fn (array $route): string => implode('|', [$route[0], $route[1], is_string($route[2]) ? $route[2] : '']),
        rentalsRegisteredRoutes()
    );

    expect($signatures)->toBe([
        'GET|renter-documents/{file}|RenterProfileController@downloadDocument',
        'GET|rental-files/{file}|RentalController@downloadFile',
        'GET|capabilities|CapabilityController@index',
        'RESOURCE|rate-plans|',
        'RESOURCE|rental-vehicles|',
        'GET|available|rental-vehiclesController@available',
        'RESOURCE|rentals|',
        'POST|price|rentalsController@price',
        'GET|today|rentalsController@today',
        'POST|{id}/confirm|rentalsController@confirm',
        'POST|{id}/cancel|rentalsController@cancel',
        'POST|{id}/no-show|rentalsController@noShow',
        'POST|{id}/check-out|rentalsController@checkOut',
        'POST|{id}/check-in|rentalsController@checkIn',
        'POST|{id}/check-in/preview|rentalsController@checkInPreview',
        'GET|{id}/handovers|rentalsController@handovers',
        'POST|{id}/photos|rentalsController@uploadPhoto',
        'DELETE|{id}/photos/{file}|rentalsController@deletePhoto',
        'POST|{id}/extend|rentalsController@extend',
        'POST|{id}/invoice|rentalsController@invoice',
        'POST|{id}/close|rentalsController@close',
        'GET|{id}/statement|rentalsController@statement',
        'POST|{id}/deposit/receive|rentalsController@receiveDeposit',
        'POST|{id}/deposit/refund|rentalsController@refundDeposit',
        'POST|{id}/charges|rentalsController@addCharge',
        'PUT|{id}/charges/{charge}|rentalsController@updateCharge',
        'DELETE|{id}/charges/{charge}|rentalsController@deleteCharge',
        'POST|{id}/charges/{charge}/waive|rentalsController@waiveCharge',
        'RESOURCE|renter-profiles|',
        'GET|{id}/documents|renter-profilesController@documents',
        'POST|{id}/documents|renter-profilesController@uploadDocuments',
        'GET|{id}/documents/{file}|renter-profilesController@viewDocuments',
        'DELETE|{id}/documents/{file}|renter-profilesController@deleteDocuments',
        'RESOURCE|rental-bookings|',
        'POST|block|rental-bookingsController@block',
        'GET|analytics/metrics|AnalyticsController@metrics',
        'GET|analytics/reports/{report}|AnalyticsController@report',
        'GET|analytics/vehicles/{vehicle}|AnalyticsController@vehicle',
        'GET|settings|SettingController@show',
        'PUT|settings|SettingController@update',
    ]);
});

test('every Vehicle Rentals route requires a Fleetbase session, except the signed file links', function () {
    $routes = rentalsRegisteredRoutes();

    expect($routes[0][3])->toBe(['signed'])
        ->and($routes[1][3])->toBe(['signed'])
        ->and(RouteRegistrar::$names['rentals.renter-documents.download'][2])->toBe('RenterProfileController@downloadDocument')
        ->and(RouteRegistrar::$names['rentals.rental-files.download'][2])->toBe('RentalController@downloadFile');

    foreach (array_slice($routes, 2) as $route) {
        expect($route[3] ?? [])->toBe(['fleetbase.protected']);
    }
});
