<?php

use Fleetbase\Rentals\Http\Filter\RentalRatePlanFilter;
use Fleetbase\Rentals\Http\Filter\RentalVehicleFilter;
use Fleetbase\Rentals\Models\RentalRatePlan;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Tests\Support\TestDatabase;

beforeEach(function () {
    TestDatabase::boot();

    $economy = RentalRatePlan::create(['company_uuid' => TestDatabase::COMPANY, 'name' => 'Economy', 'currency' => 'USD', 'daily_rate' => 4500]);
    RentalRatePlan::create(['company_uuid' => TestDatabase::COMPANY, 'name' => 'Luxury', 'currency' => 'MNT', 'daily_rate' => 450000, 'status' => 'inactive']);
    RentalRatePlan::create(['company_uuid' => 'another-company', 'name' => 'Economy elsewhere', 'currency' => 'USD', 'daily_rate' => 1]);

    RentalVehicle::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => TestDatabase::vehicle(['name' => 'Corolla', 'plate_number' => 'UBA 1111']), 'class' => 'Economy', 'rate_plan_uuid' => $economy->uuid]);
    RentalVehicle::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => TestDatabase::vehicle(['name' => 'Land Cruiser', 'plate_number' => 'UBB 2222']), 'class' => 'SUV', 'active' => false]);
    RentalVehicle::create(['company_uuid' => 'another-company', 'vehicle_uuid' => TestDatabase::vehicle(['company_uuid' => 'another-company']), 'class' => 'Economy']);
});

function filtered(string $model, string $filter, array $query): array
{
    $request = TestDatabase::request('GET', 'rentals/int/v1/list', $query);
    $builder = (new $filter($request))->apply($model::query());

    return $builder->get()->map(fn ($row) => $row->name ?? $row->vehicle?->name)->sort()->values()->all();
}

test('rate plans are listed for the signed-in company only', function () {
    expect(filtered(RentalRatePlan::class, RentalRatePlanFilter::class, []))->toBe(['Economy', 'Luxury']);
});

test('rate plans filter by search, status and currency', function () {
    expect(filtered(RentalRatePlan::class, RentalRatePlanFilter::class, ['query' => 'lux']))->toBe(['Luxury'])
        ->and(filtered(RentalRatePlan::class, RentalRatePlanFilter::class, ['status' => 'active']))->toBe(['Economy'])
        ->and(filtered(RentalRatePlan::class, RentalRatePlanFilter::class, ['currency' => 'mnt']))->toBe(['Luxury']);
});

test('rental vehicles are listed for the signed-in company with their vehicle and plan', function () {
    $request  = TestDatabase::request('GET', 'rentals/int/v1/rental-vehicles');
    $vehicles = (new RentalVehicleFilter($request))->apply(RentalVehicle::query())->get();

    expect($vehicles)->toHaveCount(2)
        ->and($vehicles->every(fn ($vehicle) => $vehicle->relationLoaded('vehicle') && $vehicle->relationLoaded('ratePlan')))->toBeTrue();
});

test('rental vehicles filter by search, class, plan and active', function () {
    $plan = RentalRatePlan::where('name', 'Economy')->first();

    expect(filtered(RentalVehicle::class, RentalVehicleFilter::class, ['query' => 'UBB']))->toBe(['Land Cruiser'])
        ->and(filtered(RentalVehicle::class, RentalVehicleFilter::class, ['query' => 'suv']))->toBe(['Land Cruiser'])
        ->and(filtered(RentalVehicle::class, RentalVehicleFilter::class, ['class' => 'Economy']))->toBe(['Corolla'])
        ->and(filtered(RentalVehicle::class, RentalVehicleFilter::class, ['rate_plan' => $plan->uuid]))->toBe(['Corolla'])
        ->and(filtered(RentalVehicle::class, RentalVehicleFilter::class, ['active' => 'false']))->toBe(['Land Cruiser'])
        ->and(filtered(RentalVehicle::class, RentalVehicleFilter::class, ['active' => 'true']))->toBe(['Corolla']);
});
