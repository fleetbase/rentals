<?php

use Fleetbase\Rentals\Http\Controllers\Internal\v1\RentalController;
use Fleetbase\Rentals\Http\Controllers\Internal\v1\RentalVehicleController;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalBooking;
use Fleetbase\Rentals\Models\RentalRatePlan;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Services\BookingService;
use Fleetbase\Rentals\Services\RentalLifecycle;
use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Illuminate\Http\JsonResponse;

beforeEach(function () {
    TestDatabase::boot();

    $this->plan     = RentalRatePlan::create(['company_uuid' => TestDatabase::COMPANY, 'name' => 'Compact', 'currency' => 'USD', 'daily_rate' => 5000, 'deposit_amount' => 20000, 'tax_rate' => 10]);
    $this->vehicle  = TestDatabase::vehicle(['name' => 'Corolla', 'plate_number' => 'SGX 1']);
    $this->customer = TestDatabase::contact(['name' => 'Grace Hopper']);
    RentalVehicle::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => $this->vehicle, 'rate_plan_uuid' => $this->plan->uuid]);
});

function rentalResponse(mixed $response): array
{
    if ($response instanceof JsonResponse) {
        return [$response->getStatusCode(), $response->getData(true)];
    }

    if (is_array($response)) {
        return [200, json_decode(json_encode($response), true)];
    }

    return [200, $response->toResponse(request())->getData(true)];
}

function rentalInput(object $test, array $overrides = []): array
{
    return array_merge([
        'customer_uuid' => $test->customer,
        'customer_type' => 'fleet-ops:contact',
        'vehicle_uuid'  => $test->vehicle,
        'pickup_at'     => '2027-05-01T09:00:00Z',
        'return_due_at' => '2027-05-03T09:00:00Z',
    ], $overrides);
}

function rentalCall(string $method, string $action, string $uri, array $input = [], array $parameters = []): array
{
    $request    = TestDatabase::request($method, 'rentals/int/v1/' . $uri, $input, $parameters, RentalController::class . '@' . $action);
    $controller = new RentalController();

    return rentalResponse(match ($action) {
        'createRecord' => $controller->createRecord($request),
        'updateRecord' => $controller->updateRecord($request, $parameters['id']),
        'deleteRecord' => $controller->deleteRecord($parameters['id'], $request),
        'bulkDelete'   => $controller->bulkDelete($request),
        'price'        => $controller->price($request, app(RentalLifecycle::class)),
        default        => $controller->{$action}($request, $parameters['id']),
    });
}

test('the controller is guarded as the rentals rental resource', function () {
    $controller = new RentalController();

    expect($controller->getService())->toBe('rentals')
        ->and($controller->getPermissionResourceName())->toBe('rental');
});

test('creating a rental makes a priced quote', function () {
    [$status, $body] = rentalCall('POST', 'createRecord', 'rentals', ['rental' => rentalInput($this)]);

    expect($status)->toBe(200)
        ->and($body['rental'])->toMatchArray([
            'number'          => null,
            'status'          => 'quote',
            'customer_uuid'   => $this->customer,
            'customer_type'   => 'contact',
            'customer'        => ['uuid' => $this->customer, 'public_id' => 'contact_' . substr($this->customer, -6), 'name' => 'Grace Hopper', 'email' => 'ada@example.test', 'phone' => '+6590000000'],
            'vehicle_uuid'    => $this->vehicle,
            'rate_plan_name'  => 'Compact',
            'pickup_at'       => '2027-05-01T09:00:00Z',
            'return_due_at'   => '2027-05-03T09:00:00Z',
            'currency'        => 'USD',
            'subtotal'        => 10000,
            'tax'             => 1000,
            'estimated_total' => 11000,
            'deposit_amount'  => 20000,
            'distance_unit'   => 'km',
            'licence_warning' => false,
            'renter'          => null,
            'notes'           => null,
        ])
        ->and($body['rental']['vehicle'])->toMatchArray(['display_name' => 'Corolla', 'plate_number' => 'SGX 1', 'status' => 'available'])
        ->and($body['rental']['charges'])->toHaveCount(1)
        ->and($body['rental']['charges'][0])->toMatchArray(['type' => 'base', 'description' => '2 days', 'quantity' => 2, 'unit_price' => 5000, 'amount' => 10000, 'tax' => 1000, 'unit' => 'day', 'source' => 'system']);
});

test('a quote is validated before anything is saved', function () {
    [$status, $body] = rentalCall('POST', 'createRecord', 'rentals', ['rental' => rentalInput($this, ['return_due_at' => '2027-04-01T09:00:00Z'])]);
    expect($status)->toBe(400)->and($body['errors'])->toBe(['The return must be after the pick-up.']);

    [$status, $body] = rentalCall('POST', 'createRecord', 'rentals', ['rental' => rentalInput($this, ['vehicle_uuid' => null, 'customer_type' => null])]);
    expect($status)->toBe(400)->and($body['errors'])->toBe(['Choose a contact or a vendor as the customer.', 'Choose a vehicle.']);

    [$status, $body] = rentalCall('POST', 'createRecord', 'rentals', ['rental' => rentalInput($this, ['vehicle_uuid' => 'not-in-fleet'])]);
    expect($status)->toBe(400)->and($body['errors'])->toBe(['That vehicle is not in the rental fleet.'])
        ->and(Rental::query()->count())->toBe(0);
});

test('the price of an unsaved rental is shown without saving it', function () {
    [$status, $body] = rentalCall('POST', 'price', 'rentals/price', ['rental' => rentalInput($this)]);

    expect($status)->toBe(200)
        ->and($body['price'])->toMatchArray(['subtotal' => 10000, 'tax' => 1000, 'total' => 11000, 'days' => 2, 'deposit' => 20000])
        ->and(Rental::query()->count())->toBe(0);

    [$status, $body] = rentalCall('POST', 'price', 'rentals/price', ['rental' => rentalInput($this, ['pickup_at' => null])]);
    expect($status)->toBe(400)->and($body['errors'])->toContain('Choose when the vehicle is picked up.');

    [$status, $body] = rentalCall('POST', 'price', 'rentals/price', rentalInput($this, ['vehicle_uuid' => TestDatabase::vehicle()]));
    expect($status)->toBe(400)->and($body['errors'])->toBe(['Choose a rate plan. The vehicle has no default plan.']);
});

test('a quote is changed, confirmed and cancelled through its routes', function () {
    [, $body] = rentalCall('POST', 'createRecord', 'rentals', ['rental' => rentalInput($this)]);
    $id       = $body['rental']['id'];

    [$status, $body] = rentalCall('PUT', 'updateRecord', 'rentals/' . $id, ['rental' => ['return_due_at' => '2027-05-04T09:00:00Z', 'notes' => 'Airport']], ['id' => $id]);
    expect($status)->toBe(200)
        ->and($body['rental']['estimated_total'])->toBe(16500)
        ->and($body['rental']['notes'])->toBe('Airport');

    [$status, $body] = rentalCall('POST', 'confirm', 'rentals/' . $id . '/confirm', [], ['id' => $id]);
    expect($status)->toBe(200)
        ->and($body['rental']['status'])->toBe('reserved')
        ->and($body['rental']['number'])->toBe('RN-00001')
        ->and($body['rental']['rates']['daily_rate'])->toBe(5000);

    [$status, $body] = rentalCall('POST', 'confirm', 'rentals/' . $id . '/confirm', [], ['id' => $id]);
    expect($status)->toBe(409)->and($body['errors'])->toBe(['A reserved rental cannot be confirmed.']);

    [$status, $body] = rentalCall('POST', 'cancel', 'rentals/' . $id . '/cancel', ['reason' => '  Flight cancelled  '], ['id' => $id]);
    expect($status)->toBe(200)
        ->and($body['rental']['status'])->toBe('cancelled')
        ->and($body['rental']['cancel_reason'])->toBe('Flight cancelled')
        ->and(RentalBooking::query()->value('status'))->toBe('released');
});

test('a reservation can be marked a no-show by its public id', function () {
    $rental = app(RentalLifecycle::class)->confirm(app(RentalLifecycle::class)->quote(rentalInput($this)));

    [$status, $body] = rentalCall('POST', 'noShow', 'rentals/' . $rental->public_id . '/no-show', ['reason' => ''], ['id' => $rental->public_id]);

    expect($status)->toBe(200)
        ->and($body['rental']['status'])->toBe('no_show')
        ->and($body['rental']['cancel_reason'])->toBeNull();
});

test('confirming over another booking is refused with 409 and the booking named', function () {
    (new BookingService())->hold($this->vehicle, '2027-05-02T09:00:00Z', '2027-05-02T18:00:00Z', RentalBooking::KIND_BLOCK, ['reason' => 'Valet']);
    $rental = app(RentalLifecycle::class)->quote(rentalInput($this));

    [$status, $body] = rentalCall('POST', 'confirm', 'rentals/' . $rental->uuid . '/confirm', [], ['id' => $rental->uuid]);
    expect($status)->toBe(409)->and($body['errors'])->toBe(['This overlaps a block (Valet) on the same vehicle.']);

    $vacant = TestDatabase::vehicle();
    RentalVehicle::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => $vacant, 'rate_plan_uuid' => $this->plan->uuid, 'active' => false]);
    $paused          = app(RentalLifecycle::class)->quote(rentalInput($this, ['vehicle_uuid' => $vacant]));
    [$status, $body] = rentalCall('POST', 'confirm', 'rentals/' . $paused->uuid . '/confirm', [], ['id' => $paused->uuid]);
    expect($status)->toBe(400)->and($body['errors'][0])->toStartWith('That vehicle is paused');
});

test('a reservation\'s change that overlaps is refused with 409', function () {
    $lifecycle = app(RentalLifecycle::class);
    $first     = $lifecycle->confirm($lifecycle->quote(rentalInput($this)));
    $second    = $lifecycle->confirm($lifecycle->quote(rentalInput($this, ['pickup_at' => '2027-05-10T09:00:00Z', 'return_due_at' => '2027-05-11T09:00:00Z'])));

    [$status, $body] = rentalCall('PUT', 'updateRecord', 'rentals/' . $second->uuid, ['rental' => ['pickup_at' => '2027-05-02T09:00:00Z']], ['id' => $second->uuid]);
    expect($status)->toBe(409)->and($body['errors'])->toBe(['This overlaps rental RN-00001 on the same vehicle.']);

    [$status, $body] = rentalCall('PUT', 'updateRecord', 'rentals/' . $first->uuid, ['rental' => ['rate_plan_uuid' => 'other']], ['id' => $first->uuid]);
    expect($status)->toBe(400)->and($body['errors'][0])->toStartWith('The rates were fixed');

    [$status, $body] = rentalCall('PUT', 'updateRecord', 'rentals/' . $first->uuid, ['rental' => ['deposit_amount' => -5]], ['id' => $first->uuid]);
    expect($status)->toBe(400)->and($body['errors'])->toBe(['The deposit cannot be negative.']);

    // Too long to price: the booking's move is undone with the rest.
    [$status, $body] = rentalCall('PUT', 'updateRecord', 'rentals/' . $second->uuid, ['rental' => ['return_due_at' => '2028-12-01T09:00:00Z']], ['id' => $second->uuid]);
    expect($status)->toBe(400)->and($body['errors'])->toBe(['A rental can last at most 366 days.'])
        ->and($second->booking()->first()->ends_at->toIso8601ZuluString())->toBe('2027-05-11T09:00:00Z');
});

test('only a quote can be deleted, and nothing in bulk', function () {
    $lifecycle = app(RentalLifecycle::class);
    $quote     = $lifecycle->quote(rentalInput($this));
    $reserved  = $lifecycle->confirm($lifecycle->quote(rentalInput($this, ['pickup_at' => '2027-06-01T09:00:00Z', 'return_due_at' => '2027-06-02T09:00:00Z'])));

    [$status, $body] = rentalCall('DELETE', 'deleteRecord', 'rentals/' . $reserved->uuid, [], ['id' => $reserved->uuid]);
    expect($status)->toBe(400)->and($body['errors'])->toBe(['Only a quote can be deleted. Cancel a confirmed rental instead.']);

    [$status] = rentalCall('DELETE', 'deleteRecord', 'rentals/' . $quote->uuid, [], ['id' => $quote->uuid]);
    expect($status)->toBe(200)
        ->and(Rental::query()->pluck('uuid')->all())->toBe([$reserved->uuid]);

    [$status, $body] = rentalCall('DELETE', 'bulkDelete', 'rentals/bulk-delete', ['ids' => [$reserved->uuid]]);
    expect($status)->toBe(400)->and($body['errors'])->toBe(['Rentals cannot be removed in bulk.']);
});

test('a rental of another company is not found by any route', function () {
    $rental = app(RentalLifecycle::class)->quote(rentalInput($this));
    $rental->forceFill(['company_uuid' => 'another-company'])->save();

    foreach (['updateRecord' => 'PUT', 'deleteRecord' => 'DELETE', 'confirm' => 'POST', 'cancel' => 'POST', 'noShow' => 'POST'] as $action => $method) {
        [$status, $body] = rentalCall($method, $action, 'rentals/' . $rental->uuid, ['rental' => []], ['id' => $rental->uuid]);
        expect($status)->toBe(404)->and($body['errors'])->toBe(['Rental not found.']);
    }
});

test('the rental fleet for a period marks which vehicles are free', function () {
    $busy   = $this->vehicle;
    $free   = TestDatabase::vehicle(['name' => 'Yaris']);
    $paused = TestDatabase::vehicle(['name' => 'Prius']);
    RentalVehicle::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => $free]);
    RentalVehicle::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => $paused, 'active' => false]);
    $lifecycle = app(RentalLifecycle::class);
    $rental    = $lifecycle->confirm($lifecycle->quote(rentalInput($this)));

    $available = function (array $query) {
        $request = TestDatabase::request('GET', 'rentals/int/v1/rental-vehicles/available', $query, [], RentalVehicleController::class . '@available');

        return rentalResponse((new RentalVehicleController())->available($request, new BookingService()));
    };

    [$status, $body] = $available(['starts_at' => '2027-05-02T09:00:00Z', 'ends_at' => '2027-05-02T12:00:00Z']);
    $rows            = collect($body['rental_vehicles'])->keyBy('vehicle_uuid');
    expect($status)->toBe(200)
        ->and($rows[$free])->toMatchArray(['available' => true, 'conflict' => null])
        ->and($rows[$busy])->toMatchArray(['available' => false, 'conflict' => 'rental RN-00001'])
        ->and($rows[$paused])->toMatchArray(['available' => false, 'conflict' => null])
        ->and($body['rental_vehicles'][0]['available'])->toBeTrue();

    // A rental being changed does not stand in its own way.
    [, $body] = $available(['starts_at' => '2027-05-02T09:00:00Z', 'ends_at' => '2027-05-02T12:00:00Z', 'except_rental' => $rental->uuid]);
    expect(collect($body['rental_vehicles'])->keyBy('vehicle_uuid')[$busy]['available'])->toBeTrue();

    [$status, $body] = $available(['starts_at' => '2027-05-02T09:00:00Z', 'ends_at' => '2027-05-01T12:00:00Z']);
    expect($status)->toBe(400)->and($body['errors'])->toBe(['The return must be after the pick-up.']);
});
