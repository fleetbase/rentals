<?php

use Fleetbase\Rentals\Http\Resources\v1\RentalRatePlan as RatePlanResource;
use Fleetbase\Rentals\Http\Resources\v1\RentalVehicle as RentalVehicleResource;
use Fleetbase\Rentals\Models\RentalRatePlan;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Tests\Support\TestDatabase;

beforeEach(fn () => TestDatabase::boot());

function resourceArray(object $resource): array
{
    return json_decode(json_encode($resource->resolve(request())), true);
}

test('outside the console a rate plan is identified by its public id only', function () {
    $plan = RentalRatePlan::create(['company_uuid' => TestDatabase::COMPANY, 'name' => 'Economy', 'currency' => 'USD', 'daily_rate' => 4500]);
    TestDatabase::request('GET', 'rentals/v1/rate-plans');

    $data = resourceArray(new RatePlanResource($plan));

    expect($data['id'])->toBe($plan->public_id)
        ->and($data)->not->toHaveKeys(['uuid', 'public_id', 'company_uuid'])
        ->and($data['daily_rate'])->toBe(4500);
});

test('a rental vehicle whose Fleet-Ops vehicle and plan are gone has no summaries', function () {
    $rental = RentalVehicle::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => 'deleted-vehicle']);
    TestDatabase::request('GET', 'rentals/int/v1/rental-vehicles');

    $data = resourceArray(new RentalVehicleResource($rental->load(['vehicle', 'ratePlan'])));

    expect($data['id'])->toBe($rental->uuid)
        ->and($data['vehicle'])->toBeNull()
        ->and($data['rate_plan'])->toBeNull();
});
