<?php

use Fleetbase\Rentals\Http\Controllers\Internal\v1\SettingController;
use Fleetbase\Rentals\Support\RentalSettings;
use Fleetbase\Rentals\Tests\Support\TestDatabase;

beforeEach(fn () => TestDatabase::boot());

test('the controller is guarded as the rentals settings resource', function () {
    $controller = new SettingController();

    expect($controller->getService())->toBe('rentals')
        ->and($controller->getResourceSingularName())->toBe('settings')
        ->and($controller->getPermissionResourceName())->toBe('settings');
});

test('show returns the settings with defaults', function () {
    expect((new SettingController())->show()->getData(true))->toEqual(['settings' => RentalSettings::DEFAULTS]);
});

test('update saves the changes sent under settings or at the top level', function () {
    $controller = new SettingController();

    $wrapped = $controller->update(TestDatabase::request('PUT', 'rentals/int/v1/settings', ['settings' => ['grace_minutes' => 10]]))->getData(true);
    $flat    = $controller->update(TestDatabase::request('PUT', 'rentals/int/v1/settings', ['distance_unit' => 'mi']))->getData(true);

    expect($wrapped['settings']['grace_minutes'])->toBe(10)
        ->and($flat['settings'])->toMatchArray(['grace_minutes' => 10, 'distance_unit' => 'mi']);
});

test('update refuses values out of range and saves nothing', function () {
    $response = (new SettingController())->update(TestDatabase::request('PUT', 'rentals/int/v1/settings', ['settings' => ['grace_minutes' => -5, 'distance_unit' => 'furlong']]));

    expect($response->getStatusCode())->toBe(422)
        ->and($response->getData(true)['errors'])->toHaveCount(2)
        ->and(RentalSettings::get())->toBe(RentalSettings::DEFAULTS);
});
