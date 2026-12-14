<?php

use Fleetbase\Rentals\Http\Controllers\Internal\v1\CapabilityController;
use Fleetbase\Rentals\Support\Integrations;

test('the capabilities endpoint returns the optional extensions this instance has', function () {
    $response = (new CapabilityController())->index();

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true))->toBe(Integrations::all())
        ->and($response->getData(true))->toHaveKey('ledger');
});
