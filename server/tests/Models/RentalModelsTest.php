<?php

use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\Rentals\Models\RentalBooking;
use Fleetbase\Rentals\Models\RentalRatePlan;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Tests\Support\TestDatabase;

beforeEach(fn () => TestDatabase::boot());

function ratePlan(array $attributes = []): RentalRatePlan
{
    return RentalRatePlan::create(array_merge(['company_uuid' => TestDatabase::COMPANY, 'name' => 'Economy', 'currency' => 'USD', 'daily_rate' => 4500], $attributes));
}

test('a rate plan gets a uuid, a public id and its defaults', function () {
    $plan = ratePlan()->fresh();

    expect($plan->uuid)->toBeString()->not->toBeEmpty()
        ->and($plan->public_id)->toStartWith('rate_plan_')
        ->and($plan->distance_unit)->toBe('km')
        ->and($plan->deposit_amount)->toBe(0)
        ->and($plan->tax_rate)->toBe(0.0)
        ->and($plan->status)->toBe(RentalRatePlan::STATUS_ACTIVE)
        ->and($plan->isActive())->toBeTrue();
});

test('a rate plan lists the units it has a price for, smallest first', function () {
    expect(ratePlan(['monthly_rate' => 90000, 'hourly_rate' => 900])->pricedUnits())->toBe(['hourly_rate', 'daily_rate', 'monthly_rate'])
        ->and(ratePlan(['status' => RentalRatePlan::STATUS_INACTIVE])->isActive())->toBeFalse();
});

test('a rate plan keeps money as integers and tax as a decimal', function () {
    $plan = ratePlan(['weekly_rate' => '27000', 'tax_rate' => '12.5', 'deposit_amount' => '20000'])->fresh();

    expect($plan->weekly_rate)->toBe(27000)
        ->and($plan->deposit_amount)->toBe(20000)
        ->and($plan->tax_rate)->toBe(12.5);
});

test('a rental vehicle belongs to a Fleet-Ops vehicle and a rate plan', function () {
    $plan    = ratePlan();
    $vehicle = TestDatabase::vehicle(['name' => 'Hilux']);
    $rental  = RentalVehicle::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => $vehicle, 'rate_plan_uuid' => $plan->uuid, 'class' => 'Pickup'])->fresh();

    expect($rental->public_id)->toStartWith('rental_vehicle_')
        ->and($rental->active)->toBeTrue()
        ->and($rental->vehicle)->toBeInstanceOf(Vehicle::class)
        ->and($rental->vehicle->name)->toBe('Hilux')
        ->and($rental->ratePlan->is($plan))->toBeTrue()
        ->and($plan->vehicles()->pluck('uuid')->all())->toBe([$rental->uuid]);
});

test('deleting a rate plan leaves its vehicles without one', function () {
    $plan   = ratePlan();
    $rental = RentalVehicle::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => TestDatabase::vehicle(), 'rate_plan_uuid' => $plan->uuid]);

    $plan->forceDelete();

    expect($rental->fresh()->rate_plan_uuid)->toBeNull();
});

test('a booking belongs to a Fleet-Ops vehicle and starts as a held rental', function () {
    $booking = RentalBooking::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => TestDatabase::vehicle(['name' => 'Hilux']), 'starts_at' => '2027-06-01 09:00', 'ends_at' => '2027-06-01 12:00']);

    expect($booking->fresh())
        ->kind->toBe('rental')
        ->status->toBe('held')
        ->public_id->toStartWith('booking_')
        ->and($booking->vehicle)->toBeInstanceOf(Vehicle::class)
        ->and($booking->vehicle->name)->toBe('Hilux')
        ->and($booking->isBlock())->toBeFalse()
        ->and($booking->isReleased())->toBeFalse();
});
