<?php

use Fleetbase\Rentals\Events\RentalCancelled;
use Fleetbase\Rentals\Events\RentalConfirmed;
use Fleetbase\Rentals\Exceptions\BookingRefused;
use Fleetbase\Rentals\Exceptions\RentalRefused;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalBooking;
use Fleetbase\Rentals\Models\RentalCharge;
use Fleetbase\Rentals\Models\RentalRatePlan;
use Fleetbase\Rentals\Models\RentalRenterProfile;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Pricing\PricingRefused;
use Fleetbase\Rentals\Services\BookingService;
use Fleetbase\Rentals\Services\RentalLifecycle;
use Fleetbase\Rentals\Support\RentalSettings;
use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Fleetbase\TestSupport\EventRecorder;

beforeEach(function () {
    TestDatabase::boot();
    EventRecorder::reset();

    $this->plan = RentalRatePlan::create([
        'company_uuid'              => TestDatabase::COMPANY,
        'name'                      => 'Compact',
        'currency'                  => 'USD',
        'hourly_rate'               => 1000,
        'daily_rate'                => 5000,
        'weekly_rate'               => 25000,
        'included_distance_per_day' => 200,
        'deposit_amount'            => 30000,
        'tax_rate'                  => 10,
        'grace_minutes'             => 30,
    ]);
    $this->vehicle  = lifecycleFleetVehicle($this->plan->uuid);
    $this->customer = TestDatabase::contact();
    $this->profile  = RentalRenterProfile::create(['company_uuid' => TestDatabase::COMPANY, 'contact_uuid' => $this->customer, 'licence_number' => 'S1234567', 'licence_expires_at' => '2030-01-01']);
});

function lifecycleFleetVehicle(?string $planUuid = null, array $attributes = []): string
{
    $vehicle = TestDatabase::vehicle();
    RentalVehicle::create(array_merge(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => $vehicle, 'rate_plan_uuid' => $planUuid], $attributes));

    return $vehicle;
}

function lifecycle(): RentalLifecycle
{
    return app(RentalLifecycle::class);
}

function threeDayQuote(object $test, array $overrides = []): Rental
{
    return lifecycle()->quote(array_merge([
        'customer_uuid' => $test->customer,
        'customer_type' => 'fleet-ops:contact',
        'vehicle_uuid'  => $test->vehicle,
        'pickup_at'     => '2027-03-01T10:00:00Z',
        'return_due_at' => '2027-03-04T10:00:00Z',
    ], $overrides));
}

test('a quote is priced from the vehicle\'s plan and holds nothing', function () {
    $rental = threeDayQuote($this);

    expect($rental->status)->toBe('quote')
        ->and($rental->number)->toBeNull()
        ->and($rental->rate_plan_uuid)->toBe($this->plan->uuid)
        ->and($rental->rates)->toBeNull()
        ->and($rental->currency)->toBe('USD')
        ->and($rental->estimated_total)->toBe(16500)
        ->and($rental->deposit_amount)->toBe(30000)
        ->and($rental->included_distance)->toBe(600)
        ->and($rental->customer_type)->toBe(Fleetbase\FleetOps\Models\Contact::class)
        ->and($rental->renter_profile_uuid)->toBe($this->profile->uuid)
        ->and(RentalBooking::query()->count())->toBe(0)
        ->and($rental->charges()->get()->map->only(['type', 'description', 'amount', 'source'])->all())->toBe([
            ['type' => 'base', 'description' => '3 days', 'amount' => 15000, 'source' => 'system'],
        ]);
});

test('the price is worked out the same way without saving', function () {
    $price = lifecycle()->price(['vehicle_uuid' => $this->vehicle, 'pickup_at' => '2027-03-01T10:00:00Z', 'return_due_at' => '2027-03-02T12:00:00Z']);

    expect($price->toArray())->toMatchArray(['subtotal' => 7000, 'tax' => 700, 'total' => 7700, 'deposit' => 30000])
        ->and(Rental::query()->count())->toBe(0);
});

test('a quote may name its own plan, deposit, places and notes', function () {
    $weekend = RentalRatePlan::create(['company_uuid' => TestDatabase::COMPANY, 'name' => 'Weekend', 'currency' => 'EUR', 'daily_rate' => 4000]);

    $rental = threeDayQuote($this, ['rate_plan_uuid' => $weekend->public_id, 'deposit_amount' => 0, 'pickup_place_uuid' => 'place-a', 'return_place_uuid' => 'place-b', 'notes' => 'Child seat', 'external_contract_ref' => 'GOV-1']);

    expect($rental->rate_plan_uuid)->toBe($weekend->uuid)
        ->and($rental->currency)->toBe('EUR')
        ->and($rental->estimated_total)->toBe(12000)
        ->and($rental->deposit_amount)->toBe(0)
        ->and($rental->meta)->toBe(['deposit_set' => true, 'notes' => 'Child seat'])
        ->and($rental->only(['pickup_place_uuid', 'return_place_uuid', 'external_contract_ref']))->toBe(['pickup_place_uuid' => 'place-a', 'return_place_uuid' => 'place-b', 'external_contract_ref' => 'GOV-1']);
});

test('a person renting for themselves drives on their own profile, also when the console sends an empty renter', function () {
    $driver = RentalRenterProfile::create(['company_uuid' => TestDatabase::COMPANY, 'contact_uuid' => TestDatabase::contact(['name' => 'Second Driver']), 'licence_number' => 'D-2']);

    expect(threeDayQuote($this, ['renter_profile_uuid' => null])->renter_profile_uuid)->toBe($this->profile->uuid)
        ->and(threeDayQuote($this, ['renter_profile_uuid' => $driver->uuid])->renter_profile_uuid)->toBe($driver->uuid);
});

test('a vendor can rent, with a driver\'s profile named separately', function () {
    $vendor = TestDatabase::vendor();
    $rental = threeDayQuote($this, ['customer_uuid' => $vendor, 'customer_type' => 'vendor']);

    expect($rental->customerKind())->toBe('vendor')
        ->and($rental->renter_profile_uuid)->toBeNull();

    $rental = lifecycle()->update($rental, ['renter_profile_uuid' => $this->profile->public_id]);
    expect($rental->renter_profile_uuid)->toBe($this->profile->uuid);

    $rental = lifecycle()->update($rental, ['renter_profile_uuid' => null]);
    expect($rental->renter_profile_uuid)->toBeNull();
});

test('a quote may start without a customer, and a customer can be taken off again', function () {
    $rental = threeDayQuote($this, ['customer_uuid' => null, 'customer_type' => null]);
    expect($rental->customer_uuid)->toBeNull();

    $rental = lifecycle()->update($rental, ['customer_uuid' => $this->customer, 'customer_type' => 'contact']);
    expect($rental->customer_uuid)->toBe($this->customer);

    $rental = lifecycle()->update($rental, ['customer_uuid' => null]);
    expect($rental->customer_uuid)->toBeNull()
        ->and($rental->customer_type)->toBeNull();
});

test('a quote is refused what is not the company\'s', function () {
    $elsewhere = TestDatabase::contact(['company_uuid' => 'another-company']);

    expect(fn () => threeDayQuote($this, ['vehicle_uuid' => TestDatabase::vehicle()]))->toThrow(RentalRefused::class, 'That vehicle is not in the rental fleet.')
        ->and(fn () => threeDayQuote($this, ['customer_uuid' => $elsewhere]))->toThrow(RentalRefused::class, 'That customer was not found.')
        ->and(fn () => threeDayQuote($this, ['customer_type' => 'fleet-ops:driver']))->toThrow(RentalRefused::class, 'That customer was not found.')
        ->and(fn () => threeDayQuote($this, ['renter_profile_uuid' => 'nobody']))->toThrow(RentalRefused::class, 'That renter was not found.')
        ->and(fn () => threeDayQuote($this, ['rate_plan_uuid' => 'no-such-plan']))->toThrow(RentalRefused::class, 'That rate plan was not found.')
        ->and(fn () => threeDayQuote($this, ['vehicle_uuid' => lifecycleFleetVehicle()]))->toThrow(RentalRefused::class, 'Choose a rate plan.')
        ->and(Rental::query()->count())->toBe(0);
});

test('a quote that cannot be priced is not saved', function () {
    expect(fn () => threeDayQuote($this, ['return_due_at' => '2028-06-01T10:00:00Z']))->toThrow(PricingRefused::class)
        ->and(Rental::query()->count())->toBe(0);
});

test('changing a quote prices it again from the plan as it stands', function () {
    $rental = threeDayQuote($this);
    $this->plan->update(['daily_rate' => 6000]);

    $rental = lifecycle()->update($rental, ['return_due_at' => '2027-03-03T10:00:00Z']);

    expect($rental->estimated_total)->toBe(13200)
        ->and($rental->charges()->count())->toBe(1)
        ->and($rental->charges()->value('description'))->toBe('2 days');
});

test('confirming books the vehicle, numbers the rental and fixes its rates and terms', function () {
    RentalSettings::save(['number_prefix' => 'CAR-', 'turnaround_buffer_minutes' => 60]);
    $rental = lifecycle()->confirm(threeDayQuote($this));

    $booking = RentalBooking::query()->first();
    expect($rental->status)->toBe('reserved')
        ->and($rental->number)->toBe('CAR-00001')
        ->and($rental->rates)->toMatchArray(['uuid' => $this->plan->uuid, 'name' => 'Compact', 'daily_rate' => 5000, 'tax_rate' => 10.0, 'grace_minutes' => 30])
        ->and($rental->terms)->toBe(['grace_minutes' => 30, 'turnaround_buffer_minutes' => 60, 'distance_unit' => 'km', 'external_contract_mode' => false])
        ->and($booking->only(['vehicle_uuid', 'kind', 'status', 'rental_uuid']))->toBe(['vehicle_uuid' => $this->vehicle, 'kind' => 'rental', 'status' => 'held', 'rental_uuid' => $rental->uuid])
        ->and($booking->starts_at->toIso8601ZuluString())->toBe('2027-03-01T10:00:00Z')
        ->and($booking->ends_at->toIso8601ZuluString())->toBe('2027-03-04T10:00:00Z')
        ->and($rental->booking->uuid)->toBe($booking->uuid)
        ->and(EventRecorder::$events)->toHaveCount(1)
        ->and(EventRecorder::$events[0])->toBeInstanceOf(RentalConfirmed::class);

    $second = lifecycle()->confirm(threeDayQuote($this, ['pickup_at' => '2027-04-01T10:00:00Z', 'return_due_at' => '2027-04-02T10:00:00Z']));
    expect($second->number)->toBe('CAR-00002');
});

test('only a quote with a customer can be confirmed', function () {
    $rental = threeDayQuote($this, ['customer_uuid' => null, 'customer_type' => null]);
    expect(fn () => lifecycle()->confirm($rental))->toThrow(RentalRefused::class, 'Choose the customer before confirming.');

    $rental = lifecycle()->confirm(threeDayQuote($this));
    expect(fn () => lifecycle()->confirm($rental))->toThrow(RentalRefused::class, 'A reserved rental cannot be confirmed.');
});

test('a confirmation that overlaps changes nothing and gives its number back', function () {
    (new BookingService())->hold($this->vehicle, '2027-03-03T10:00:00Z', '2027-03-05T10:00:00Z', RentalBooking::KIND_BLOCK, ['reason' => 'Service']);
    $rental = threeDayQuote($this);

    expect(fn () => lifecycle()->confirm($rental))->toThrow(BookingRefused::class, 'This overlaps a block (Service) on the same vehicle.')
        ->and($rental->fresh()->status)->toBe('quote')
        ->and($rental->fresh()->number)->toBeNull()
        ->and($rental->fresh()->rates)->toBeNull();

    $other = lifecycle()->confirm(threeDayQuote($this, ['vehicle_uuid' => lifecycleFleetVehicle($this->plan->uuid)]));
    expect($other->number)->toBe('RN-00001');
});

test('a second rental over the first is refused by the first one\'s number', function () {
    lifecycle()->confirm(threeDayQuote($this));

    expect(fn () => lifecycle()->confirm(threeDayQuote($this, ['pickup_at' => '2027-03-04T09:00:00Z', 'return_due_at' => '2027-03-05T09:00:00Z'])))
        ->toThrow(BookingRefused::class, 'This overlaps rental RN-00001 on the same vehicle.');
});

test('a paused vehicle cannot be confirmed', function () {
    RentalVehicle::query()->where('vehicle_uuid', $this->vehicle)->update(['active' => false]);

    expect(fn () => lifecycle()->confirm(threeDayQuote($this)))->toThrow(BookingRefused::class, 'That vehicle is paused');
});

test('a reserved rental keeps its rates when the plan changes', function () {
    $rental = lifecycle()->confirm(threeDayQuote($this));
    $this->plan->update(['daily_rate' => 9000, 'tax_rate' => 20]);

    $rental = lifecycle()->update($rental, ['return_due_at' => '2027-03-05T10:00:00Z']);

    expect($rental->estimated_total)->toBe(22000)
        ->and($rental->rates['daily_rate'])->toBe(5000)
        ->and($rental->booking->ends_at->toIso8601ZuluString())->toBe('2027-03-05T10:00:00Z');
});

test('a reserved rental moves its booking to another vehicle, under the overlap check', function () {
    $rental = lifecycle()->confirm(threeDayQuote($this));
    $other  = lifecycleFleetVehicle($this->plan->uuid);
    (new BookingService())->hold($other, '2027-03-02T10:00:00Z', '2027-03-03T10:00:00Z', RentalBooking::KIND_BLOCK, ['reason' => 'Tyres']);

    expect(fn () => lifecycle()->update($rental, ['vehicle_uuid' => $other]))->toThrow(BookingRefused::class, 'a block (Tyres)')
        ->and($rental->fresh()->vehicle_uuid)->toBe($this->vehicle)
        ->and($rental->fresh()->booking->vehicle_uuid)->toBe($this->vehicle);

    $third  = lifecycleFleetVehicle($this->plan->uuid);
    $rental = lifecycle()->update($rental, ['vehicle_uuid' => $third, 'deposit_amount' => 10000, 'notes' => 'Moved']);
    expect($rental->booking->vehicle_uuid)->toBe($third)
        ->and($rental->deposit_amount)->toBe(10000)
        ->and($rental->meta['notes'])->toBe('Moved');
});

test('a reserved rental cannot change its rate plan', function () {
    $rental = lifecycle()->confirm(threeDayQuote($this));

    expect(fn () => lifecycle()->update($rental, ['rate_plan_uuid' => 'another-plan']))->toThrow(RentalRefused::class, 'The rates were fixed when the rental was confirmed')
        ->and(lifecycle()->update($rental, ['rate_plan_uuid' => $this->plan->uuid, 'notes' => 'Same plan'])->meta['notes'])->toBe('Same plan');
});

test('cancelling a quote leaves nothing held', function () {
    $rental = lifecycle()->cancel(threeDayQuote($this), 'Changed plans');

    expect($rental->status)->toBe('cancelled')
        ->and($rental->cancel_reason)->toBe('Changed plans')
        ->and($rental->cancelled_at)->not->toBeNull()
        ->and(EventRecorder::$events[0])->toBeInstanceOf(RentalCancelled::class);
});

test('cancelling a reservation frees the vehicle', function () {
    $rental = lifecycle()->cancel(lifecycle()->confirm(threeDayQuote($this)));

    expect($rental->status)->toBe('cancelled')
        ->and($rental->cancel_reason)->toBeNull()
        ->and(RentalBooking::query()->value('status'))->toBe('released')
        ->and(lifecycle()->confirm(threeDayQuote($this))->status)->toBe('reserved');
});

test('a reservation can be marked a no-show, which frees the vehicle; a quote cannot', function () {
    $rental = lifecycle()->noShow(lifecycle()->confirm(threeDayQuote($this)), 'Did not answer');

    expect($rental->status)->toBe('no_show')
        ->and($rental->cancel_reason)->toBe('Did not answer')
        ->and(RentalBooking::query()->value('status'))->toBe('released')
        ->and(fn () => lifecycle()->noShow(threeDayQuote($this)))->toThrow(RentalRefused::class, 'A quote cannot be marked as a no-show.');
});

test('a finished rental cannot be cancelled again or changed', function () {
    $rental = lifecycle()->cancel(threeDayQuote($this));

    expect(fn () => lifecycle()->cancel($rental))->toThrow(RentalRefused::class, 'A cancelled rental cannot be cancelled.')
        ->and(fn () => lifecycle()->update($rental, ['notes' => 'x']))->toThrow(RentalRefused::class, 'A cancelled rental cannot be changed here.');

    $active = threeDayQuote($this);
    $active->forceFill(['status' => 'active'])->save();
    expect(fn () => lifecycle()->cancel($active))->toThrow(RentalRefused::class, 'An active rental cannot be cancelled.')
        ->and(RentalRefused::step('closed', 'unknown')->getMessage())->toBe('Unknown cannot be closed.');
});

test('the licence warning shows when the licence runs out before the return', function () {
    $rental = threeDayQuote($this);
    expect($rental->licenceExpiresBeforeReturn())->toBeFalse();

    $this->profile->update(['licence_expires_at' => '2027-03-03']);
    expect($rental->fresh()->licenceExpiresBeforeReturn())->toBeTrue();

    $this->profile->update(['licence_expires_at' => '2027-03-04']);
    expect($rental->fresh()->licenceExpiresBeforeReturn())->toBeFalse()
        ->and(threeDayQuote($this, ['customer_uuid' => null, 'customer_type' => null])->licenceExpiresBeforeReturn())->toBeFalse();
});

test('system lines are replaced on each pricing, manual lines are kept', function () {
    $rental = threeDayQuote($this);
    RentalCharge::create(['company_uuid' => TestDatabase::COMPANY, 'rental_uuid' => $rental->uuid, 'type' => 'extra', 'description' => 'Child seat', 'amount' => 1500]);

    lifecycle()->update($rental, ['return_due_at' => '2027-03-02T12:00:00Z']);

    expect($rental->charges()->orderBy('amount')->pluck('description')->all())->toBe(['Child seat', '2 hours', '1 day']);
});
