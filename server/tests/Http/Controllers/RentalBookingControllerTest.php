<?php

use Fleetbase\Rentals\Http\Controllers\Internal\v1\RentalBookingController;
use Fleetbase\Rentals\Http\Resources\v1\RentalBooking as RentalBookingResource;
use Fleetbase\Rentals\Models\RentalBooking;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Services\BookingService;
use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Illuminate\Http\JsonResponse;

beforeEach(fn () => TestDatabase::boot());

function bookingResponse(mixed $response): array
{
    return [$response instanceof JsonResponse ? $response->getStatusCode() : 200, $response instanceof JsonResponse ? $response->getData(true) : $response->toResponse(request())->getData(true)];
}

function bookingFleetVehicle(array $attributes = []): string
{
    $vehicle = TestDatabase::vehicle();
    RentalVehicle::create(array_merge(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => $vehicle], $attributes));

    return $vehicle;
}

function placeBlock(array $input): array
{
    $request = TestDatabase::request('POST', 'rentals/int/v1/rental-bookings/block', ['rental_booking' => $input], [], RentalBookingController::class . '@block');

    return bookingResponse((new RentalBookingController())->block($request, new BookingService()));
}

function changeBooking(string $id, array $input): array
{
    $request = TestDatabase::request('PUT', 'rentals/int/v1/rental-bookings/' . $id, ['rental_booking' => $input], ['id' => $id], RentalBookingController::class . '@updateRecord');

    return bookingResponse((new RentalBookingController())->updateRecord($request, $id));
}

function removeBooking(string $id): array
{
    $request = TestDatabase::request('DELETE', 'rentals/int/v1/rental-bookings/' . $id, [], ['id' => $id], RentalBookingController::class . '@deleteRecord');

    return bookingResponse((new RentalBookingController())->deleteRecord($id, $request));
}

test('the controller is guarded as the rentals rental-booking resource', function () {
    $controller = new RentalBookingController();

    expect($controller->getService())->toBe('rentals')
        ->and($controller->getPermissionResourceName())->toBe('rental-booking');
});

test('a block is placed on a free vehicle', function () {
    $vehicle = bookingFleetVehicle();

    [$status, $body] = placeBlock(['vehicle_uuid' => $vehicle, 'starts_at' => '2027-06-01T09:00:00Z', 'ends_at' => '2027-06-02T09:00:00Z', 'reason' => 'Service']);

    expect($status)->toBe(200)
        ->and($body['rental_booking'])->toMatchArray([
            'vehicle_uuid' => $vehicle,
            'starts_at'    => '2027-06-01T09:00:00Z',
            'ends_at'      => '2027-06-02T09:00:00Z',
            'kind'         => 'block',
            'status'       => 'held',
            'reason'       => 'Service',
            'rental_uuid'  => null,
            'meta'         => [],
        ])
        ->and($body['rental_booking']['id'])->toBe(RentalBooking::query()->first()->uuid);
});

test('a block that overlaps is refused with 409 and the reason', function () {
    $vehicle = bookingFleetVehicle();
    placeBlock(['vehicle_uuid' => $vehicle, 'starts_at' => '2027-06-01T09:00:00Z', 'ends_at' => '2027-06-02T09:00:00Z', 'reason' => 'Service']);

    [$status, $body] = placeBlock(['vehicle_uuid' => $vehicle, 'starts_at' => '2027-06-01T12:00:00Z', 'ends_at' => '2027-06-03T09:00:00Z']);

    expect($status)->toBe(409)
        ->and($body['errors'])->toBe(['This overlaps a block (Service) on the same vehicle.'])
        ->and(RentalBooking::query()->count())->toBe(1);
});

test('a block on a vehicle outside the fleet is refused with 400', function () {
    [$status, $body] = placeBlock(['vehicle_uuid' => TestDatabase::vehicle(), 'starts_at' => '2027-06-01T09:00:00Z', 'ends_at' => '2027-06-02T09:00:00Z']);

    expect($status)->toBe(400)
        ->and($body['errors'])->toBe(['That vehicle is not in the rental fleet.']);
});

test('a block needs a vehicle and a range that ends after it starts', function () {
    [$missing, $missingBody]     = placeBlock([]);
    [$backwards, $backwardsBody] = placeBlock(['vehicle_uuid' => bookingFleetVehicle(), 'starts_at' => '2027-06-02T09:00:00Z', 'ends_at' => '2027-06-01T09:00:00Z']);

    expect($missing)->toBe(400)
        ->and($missingBody['errors'])->toHaveCount(3)
        ->and($backwards)->toBe(400)
        ->and($backwardsBody['errors'])->toBe(['The end must be after the start.'])
        ->and(RentalBooking::query()->count())->toBe(0);
});

test('bookings are not created through the plain create route', function () {
    $request = TestDatabase::request('POST', 'rentals/int/v1/rental-bookings', ['rental_booking' => ['vehicle_uuid' => 'x']]);

    [$status, $body] = bookingResponse((new RentalBookingController())->createRecord($request));

    expect($status)->toBe(400)
        ->and($body['errors'])->toBe(['A booking is made by confirming a rental, or by placing a block.']);
});

test('a block is moved, resized and given a new reason', function () {
    $vehicle  = bookingFleetVehicle();
    $other    = bookingFleetVehicle();
    [, $body] = placeBlock(['vehicle_uuid' => $vehicle, 'starts_at' => '2027-06-01T09:00:00Z', 'ends_at' => '2027-06-02T09:00:00Z']);

    [$status, $moved] = changeBooking($body['rental_booking']['id'], ['vehicle_uuid' => $other, 'starts_at' => '2027-06-03T09:00:00Z', 'ends_at' => '2027-06-05T09:00:00Z', 'reason' => 'Tyres']);
    [, $byPublicId]   = changeBooking($body['rental_booking']['public_id'], ['starts_at' => '2027-06-03T09:00:00Z', 'ends_at' => '2027-06-06T09:00:00Z']);

    expect($status)->toBe(200)
        ->and($moved['rental_booking'])->toMatchArray(['vehicle_uuid' => $other, 'starts_at' => '2027-06-03T09:00:00Z', 'ends_at' => '2027-06-05T09:00:00Z', 'reason' => 'Tyres'])
        ->and($byPublicId['rental_booking'])->toMatchArray(['vehicle_uuid' => $other, 'ends_at' => '2027-06-06T09:00:00Z', 'reason' => 'Tyres']);
});

test('a move onto another booking is refused with 409 and changes nothing', function () {
    $vehicle = bookingFleetVehicle();
    placeBlock(['vehicle_uuid' => $vehicle, 'starts_at' => '2027-06-01T09:00:00Z', 'ends_at' => '2027-06-02T09:00:00Z', 'reason' => 'Service']);
    [, $second] = placeBlock(['vehicle_uuid' => $vehicle, 'starts_at' => '2027-06-03T09:00:00Z', 'ends_at' => '2027-06-04T09:00:00Z']);

    [$status, $body] = changeBooking($second['rental_booking']['id'], ['starts_at' => '2027-06-01T18:00:00Z', 'ends_at' => '2027-06-04T09:00:00Z']);

    expect($status)->toBe(409)
        ->and($body['errors'])->toBe(['This overlaps a block (Service) on the same vehicle.'])
        ->and(RentalBooking::query()->where('uuid', $second['rental_booking']['id'])->first()->starts_at->toIso8601ZuluString())->toBe('2027-06-03T09:00:00Z');
});

test('a move needs a valid range', function () {
    [, $block] = placeBlock(['vehicle_uuid' => bookingFleetVehicle(), 'starts_at' => '2027-06-01T09:00:00Z', 'ends_at' => '2027-06-02T09:00:00Z']);

    [$status, $body] = changeBooking($block['rental_booking']['id'], ['starts_at' => '2027-06-01T09:00:00Z']);

    expect($status)->toBe(400)
        ->and($body['errors'])->toHaveCount(1);
});

test('a rental\'s booking is not moved or removed from the calendar', function () {
    $booking = (new BookingService())->hold(bookingFleetVehicle(), '2027-06-01 09:00', '2027-06-02 09:00');

    [$moveStatus, $moveBody]     = changeBooking($booking->uuid, ['starts_at' => '2027-06-03T09:00:00Z', 'ends_at' => '2027-06-04T09:00:00Z']);
    [$deleteStatus, $deleteBody] = removeBooking($booking->uuid);

    expect($moveStatus)->toBe(400)
        ->and($moveBody['errors'])->toBe(['A rental\'s booking is changed from the rental.'])
        ->and($deleteStatus)->toBe(400)
        ->and($deleteBody['errors'])->toBe(['A rental\'s booking is released by cancelling or closing the rental.'])
        ->and($booking->fresh()->status)->toBe('held');
});

test('removing a block frees the vehicle and keeps the block as released', function () {
    $vehicle   = bookingFleetVehicle();
    [, $block] = placeBlock(['vehicle_uuid' => $vehicle, 'starts_at' => '2027-06-01T09:00:00Z', 'ends_at' => '2027-06-02T09:00:00Z']);

    [$status, $body] = removeBooking($block['rental_booking']['id']);
    [$again]         = placeBlock(['vehicle_uuid' => $vehicle, 'starts_at' => '2027-06-01T09:00:00Z', 'ends_at' => '2027-06-02T09:00:00Z']);

    expect($status)->toBe(200)
        ->and($body['rental_booking']['status'])->toBe('released')
        ->and(RentalBooking::withTrashed()->where('uuid', $block['rental_booking']['id'])->first())->status->toBe('released')->trashed()->toBeTrue()
        ->and($again)->toBe(200);
});

test('another company\'s booking and an unknown id are not found', function () {
    $foreign = RentalBooking::create(['company_uuid' => 'another-company', 'vehicle_uuid' => 'x', 'kind' => 'block', 'starts_at' => '2027-06-01 09:00', 'ends_at' => '2027-06-02 09:00']);

    foreach ([$foreign->uuid, 'missing'] as $id) {
        expect(changeBooking($id, ['starts_at' => '2027-06-03T09:00:00Z', 'ends_at' => '2027-06-04T09:00:00Z'])[0])->toBe(404)
            ->and(removeBooking($id)[0])->toBe(404);
    }

    expect($foreign->fresh()->starts_at->toIso8601ZuluString())->toBe('2027-06-01T09:00:00Z');
});

test('outside the console a booking is identified by its public id only', function () {
    $booking = RentalBooking::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => 'x', 'starts_at' => '2027-06-01 09:00', 'ends_at' => '2027-06-02 09:00']);
    TestDatabase::request('GET', 'rentals/v1/rental-bookings');

    $data = json_decode(json_encode((new RentalBookingResource($booking))->resolve(request())), true);

    expect($data['id'])->toBe($booking->public_id)
        ->and($data['rental'])->toBeNull()
        ->and($data)->not->toHaveKeys(['uuid', 'public_id', 'company_uuid']);
});

test('a rental\'s booking names the rental and its customer for the calendar', function () {
    $customer = TestDatabase::contact(['name' => 'Katherine Johnson']);
    $rental   = Fleetbase\Rentals\Models\Rental::create(['company_uuid' => TestDatabase::COMPANY, 'number' => 'RN-00009', 'status' => 'reserved', 'customer_uuid' => $customer, 'customer_type' => Fleetbase\FleetOps\Models\Contact::class]);
    $booking  = RentalBooking::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => 'x', 'kind' => 'rental', 'rental_uuid' => $rental->uuid, 'starts_at' => '2027-06-01 09:00', 'ends_at' => '2027-06-02 09:00']);

    $data = json_decode(json_encode((new RentalBookingResource($booking))->resolve(TestDatabase::request('GET', 'rentals/int/v1/rental-bookings'))), true);

    expect($data['rental'])->toBe(['id' => $rental->uuid, 'public_id' => $rental->public_id, 'number' => 'RN-00009', 'status' => 'reserved', 'customer_name' => 'Katherine Johnson']);
});

test('bookings cannot be removed in bulk', function () {
    $booking = RentalBooking::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => 'x', 'kind' => 'block', 'starts_at' => '2027-06-01 09:00', 'ends_at' => '2027-06-02 09:00']);
    $request = TestDatabase::request('DELETE', 'rentals/int/v1/rental-bookings/bulk-delete', ['ids' => [$booking->uuid]]);

    [$status, $body] = bookingResponse((new RentalBookingController())->bulkDelete($request));

    expect($status)->toBe(400)
        ->and($body['errors'])->toBe(['Bookings cannot be removed in bulk. Remove blocks one at a time.'])
        ->and($booking->fresh())->not->toBeNull();
});
