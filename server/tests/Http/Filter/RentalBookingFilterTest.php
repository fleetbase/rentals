<?php

use Fleetbase\Rentals\Http\Filter\RentalBookingFilter;
use Fleetbase\Rentals\Models\RentalBooking;
use Fleetbase\Rentals\Tests\Support\TestDatabase;

beforeEach(function () {
    TestDatabase::boot();

    $booking = fn (string $reason, string $vehicle, string $from, string $to, array $extra = []) => RentalBooking::create(array_merge([
        'company_uuid' => TestDatabase::COMPANY,
        'vehicle_uuid' => $vehicle,
        'starts_at'    => '2027-06-' . $from,
        'ends_at'      => '2027-06-' . $to,
        'reason'       => $reason,
    ], $extra));

    $booking('early', 'car-a', '01 09:00', '03 09:00');
    $booking('middle', 'car-b', '05 09:00', '08 09:00', ['kind' => 'block']);
    $booking('late', 'car-a', '20 09:00', '22 09:00', ['status' => 'active']);
    $booking('released', 'car-a', '05 09:00', '06 09:00', ['status' => 'released']);
    $booking('elsewhere', 'car-a', '05 09:00', '06 09:00', ['company_uuid' => 'another-company']);
});

function bookingReasons(array $query): array
{
    $request = TestDatabase::request('GET', 'rentals/int/v1/rental-bookings', $query);

    return (new RentalBookingFilter($request))->apply(RentalBooking::query())->get()->pluck('reason')->sort()->values()->all();
}

test('the signed-in company\'s holding bookings are listed by default', function () {
    expect(bookingReasons([]))->toBe(['early', 'late', 'middle']);
});

test('a window keeps the bookings that overlap it, edges excluded', function () {
    expect(bookingReasons(['from' => '2027-06-03T09:00:00Z', 'to' => '2027-06-20T09:00:00Z']))->toBe(['middle'])
        ->and(bookingReasons(['from' => '2027-06-02', 'to' => '2027-06-21']))->toBe(['early', 'late', 'middle'])
        ->and(bookingReasons(['from' => '2027-06-10']))->toBe(['late'])
        ->and(bookingReasons(['to' => '2027-06-04']))->toBe(['early']);
});

test('a window bound that is not a time is ignored', function () {
    expect(bookingReasons(['from' => 'soon', 'to' => 'later']))->toBe(['early', 'late', 'middle']);
});

test('bookings filter by vehicle, kind and status', function () {
    expect(bookingReasons(['vehicle' => 'car-b']))->toBe(['middle'])
        ->and(bookingReasons(['vehicle' => 'car-a,car-b']))->toBe(['early', 'late', 'middle'])
        ->and(bookingReasons(['vehicle' => ['car-b']]))->toBe(['middle'])
        ->and(bookingReasons(['kind' => 'block']))->toBe(['middle'])
        ->and(bookingReasons(['status' => 'released']))->toBe(['released'])
        ->and(bookingReasons(['status' => ['active', 'released']]))->toBe(['late', 'released'])
        ->and(bookingReasons(['status' => 'deleted']))->toBe([]);
});
