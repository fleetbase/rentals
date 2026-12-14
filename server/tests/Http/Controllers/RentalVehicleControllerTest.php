<?php

use Fleetbase\Rentals\Http\Controllers\Internal\v1\RentalVehicleController;
use Fleetbase\Rentals\Models\RentalRatePlan;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Illuminate\Http\JsonResponse;

beforeEach(fn () => TestDatabase::boot());

function rentalVehicleResponse(mixed $response): array
{
    return [$response instanceof JsonResponse ? $response->getStatusCode() : 200, $response instanceof JsonResponse ? $response->getData(true) : $response->toResponse(request())->getData(true)];
}

function addRentalVehicle(array $input): array
{
    $request = TestDatabase::request('POST', 'rentals/int/v1/rental-vehicles', ['rental_vehicle' => $input]);

    return rentalVehicleResponse((new RentalVehicleController())->createRecord($request));
}

function rentalVehiclePlan(string $company = TestDatabase::COMPANY): RentalRatePlan
{
    return RentalRatePlan::create(['company_uuid' => $company, 'name' => 'Economy', 'currency' => 'USD', 'daily_rate' => 4500]);
}

test('the controller is guarded as the rentals rental-vehicle resource', function () {
    $controller = new RentalVehicleController();

    expect($controller->getService())->toBe('rentals')
        ->and($controller->getPermissionResourceName())->toBe('rental-vehicle');
});

test('a Fleet-Ops vehicle is added to the rental fleet with its summary', function () {
    $plan    = rentalVehiclePlan();
    $vehicle = TestDatabase::vehicle(['name' => 'Corolla 1', 'plate_number' => 'UBA 1234']);

    [$status, $body] = addRentalVehicle(['vehicle_uuid' => $vehicle, 'class' => 'Economy', 'rate_plan_uuid' => $plan->uuid]);

    expect($status)->toBe(200)
        ->and($body['rental_vehicle'])->toMatchArray(['vehicle_uuid' => $vehicle, 'class' => 'Economy', 'rate_plan_uuid' => $plan->uuid, 'active' => true])
        ->and($body['rental_vehicle']['vehicle'])->toMatchArray(['uuid' => $vehicle, 'display_name' => 'Corolla 1', 'plate_number' => 'UBA 1234'])
        ->and($body['rental_vehicle']['rate_plan'])->toMatchArray(['uuid' => $plan->uuid, 'name' => 'Economy', 'daily_rate' => 4500]);
});

test('a vehicle already in the fleet is not added twice', function () {
    $vehicle = TestDatabase::vehicle();
    addRentalVehicle(['vehicle_uuid' => $vehicle]);

    [$status, $body] = addRentalVehicle(['vehicle_uuid' => $vehicle]);

    expect($status)->toBe(400)
        ->and($body['errors'])->toBe(['This vehicle is already in the rental fleet.'])
        ->and(RentalVehicle::query()->count())->toBe(1);
});

test('a removed vehicle comes back on its old row with the new details', function () {
    $vehicle         = TestDatabase::vehicle();
    [, $first]       = addRentalVehicle(['vehicle_uuid' => $vehicle, 'class' => 'Economy', 'notes' => 'old']);
    $row             = RentalVehicle::first();
    $row->update(['active' => false]);
    $row->delete();
    $plan = rentalVehiclePlan();

    [$status, $body] = addRentalVehicle(['vehicle_uuid' => $vehicle, 'rate_plan_uuid' => $plan->uuid]);

    expect($status)->toBe(200)
        ->and($body['rental_vehicle']['id'])->toBe($first['rental_vehicle']['id'])
        ->and($body['rental_vehicle'])->toMatchArray(['active' => true, 'class' => null, 'notes' => null, 'rate_plan_uuid' => $plan->uuid])
        ->and(RentalVehicle::withTrashed()->count())->toBe(1);
});

test('a removed vehicle is not restored when the new details are invalid', function () {
    $vehicle = TestDatabase::vehicle();
    addRentalVehicle(['vehicle_uuid' => $vehicle]);
    RentalVehicle::first()->delete();

    [$status, $body] = addRentalVehicle(['vehicle_uuid' => $vehicle, 'rate_plan_uuid' => 'missing-plan']);

    expect($status)->toBe(400)
        ->and($body['errors'])->toBe(['That rate plan was not found.'])
        ->and(RentalVehicle::query()->count())->toBe(0);
});

test('vehicles and rate plans of another company are refused', function () {
    $foreignVehicle = TestDatabase::vehicle(['company_uuid' => 'another-company']);
    $foreignPlan    = rentalVehiclePlan('another-company');

    [, $vehicleBody] = addRentalVehicle(['vehicle_uuid' => $foreignVehicle]);
    [, $planBody]    = addRentalVehicle(['vehicle_uuid' => TestDatabase::vehicle(), 'rate_plan_uuid' => $foreignPlan->uuid]);
    [, $missing]     = addRentalVehicle([]);

    expect($vehicleBody['errors'])->toBe(['That vehicle was not found in Fleet-Ops.'])
        ->and($planBody['errors'])->toBe(['That rate plan was not found.'])
        ->and($missing['errors'])->toHaveCount(1)
        ->and(RentalVehicle::query()->count())->toBe(0);
});

test('an update changes the details but never which vehicle it is', function () {
    $vehicle   = TestDatabase::vehicle();
    [, $added] = addRentalVehicle(['vehicle_uuid' => $vehicle]);
    $id        = $added['rental_vehicle']['id'];
    $request   = TestDatabase::request('PUT', 'rentals/int/v1/rental-vehicles/' . $id, [
        'vehicle_uuid'   => TestDatabase::vehicle(),
        'rental_vehicle' => ['vehicle_uuid' => TestDatabase::vehicle(), 'class' => 'SUV', 'active' => false],
    ], ['id' => $id], RentalVehicleController::class . '@updateRecord');

    [$status, $body] = rentalVehicleResponse((new RentalVehicleController())->updateRecord($request, $id));

    expect($status)->toBe(200)
        ->and($body['rental_vehicle'])->toMatchArray(['vehicle_uuid' => $vehicle, 'class' => 'SUV', 'active' => false]);
});
