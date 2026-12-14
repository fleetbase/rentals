<?php

use Fleetbase\Rentals\Exceptions\BookingRefused;
use Fleetbase\Rentals\Models\RentalBooking;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Services\BookingService;
use Fleetbase\Rentals\Support\RentalSettings;
use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Illuminate\Support\Carbon;

beforeEach(fn () => TestDatabase::boot());

/** A Fleet-Ops vehicle that is in the rental fleet. */
function fleetVehicle(array $attributes = []): string
{
    $vehicle = TestDatabase::vehicle();
    RentalVehicle::create(array_merge(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => $vehicle], $attributes));

    return $vehicle;
}

/** Hold a vehicle on 1 June 2027 between two hours, e.g. at('09:00', '12:00'). */
function holdAt(string $vehicle, string $from, string $to, string $kind = RentalBooking::KIND_RENTAL, array $attributes = []): RentalBooking
{
    return (new BookingService())->hold($vehicle, '2027-06-01 ' . $from, '2027-06-01 ' . $to, $kind, $attributes);
}

function refusalOf(callable $attempt): ?BookingRefused
{
    try {
        $attempt();
    } catch (BookingRefused $e) {
        return $e;
    }

    return null;
}

test('a free vehicle is held for the range asked', function () {
    $vehicle = fleetVehicle();

    $booking = holdAt($vehicle, '09:00', '12:00', RentalBooking::KIND_RENTAL, ['meta' => ['source' => 'test']]);

    expect($booking->fresh())
        ->vehicle_uuid->toBe($vehicle)
        ->company_uuid->toBe(TestDatabase::COMPANY)
        ->created_by_uuid->toBe('user-rentals-test')
        ->kind->toBe('rental')
        ->status->toBe('held')
        ->meta->toBe(['source' => 'test'])
        ->and($booking->starts_at->toIso8601ZuluString())->toBe('2027-06-01T09:00:00Z')
        ->and($booking->ends_at->toIso8601ZuluString())->toBe('2027-06-01T12:00:00Z');
});

test('times are stored in UTC whatever offset they arrive with', function () {
    $booking = (new BookingService())->hold(fleetVehicle(), '2027-06-01T17:00:00+08:00', Carbon::parse('2027-06-01T20:00:00+08:00'));

    expect($booking->starts_at->toIso8601ZuluString())->toBe('2027-06-01T09:00:00Z')
        ->and($booking->ends_at->toIso8601ZuluString())->toBe('2027-06-01T12:00:00Z');
});

test('an overlapping booking is refused and names the one in the way', function () {
    $vehicle = fleetVehicle();
    $first   = holdAt($vehicle, '09:00', '12:00');

    $refusal = refusalOf(fn () => holdAt($vehicle, '11:00', '13:00'));

    expect($refusal)->toBeInstanceOf(BookingRefused::class)
        ->and($refusal->getMessage())->toBe(sprintf('This overlaps booking %s on the same vehicle.', $first->public_id))
        ->and($refusal->conflict->uuid)->toBe($first->uuid)
        ->and(RentalBooking::query()->count())->toBe(1);
});

test('every kind of overlap is refused: inside, around and either edge', function (string $from, string $to) {
    $vehicle = fleetVehicle();
    holdAt($vehicle, '09:00', '12:00');

    expect(refusalOf(fn () => holdAt($vehicle, $from, $to)))->toBeInstanceOf(BookingRefused::class);
})->with([
    'inside'      => ['10:00', '11:00'],
    'around'      => ['08:00', '13:00'],
    'start edge'  => ['08:00', '09:01'],
    'end edge'    => ['11:59', '14:00'],
    'same range'  => ['09:00', '12:00'],
]);

test('back-to-back bookings are allowed', function () {
    $vehicle = fleetVehicle();
    holdAt($vehicle, '09:00', '12:00');

    holdAt($vehicle, '12:00', '15:00');
    holdAt($vehicle, '06:00', '09:00');

    expect(RentalBooking::query()->count())->toBe(3);
});

test('the turnaround buffer is kept free on both sides', function () {
    RentalSettings::save(['turnaround_buffer_minutes' => 60]);
    $vehicle = fleetVehicle();
    holdAt($vehicle, '09:00', '12:00');

    $after  = refusalOf(fn () => holdAt($vehicle, '12:30', '15:00'));
    $before = refusalOf(fn () => holdAt($vehicle, '06:00', '08:30'));
    holdAt($vehicle, '13:00', '15:00');
    holdAt($vehicle, '06:00', '08:00');

    expect($after?->getMessage())->toEndWith(' 60 minutes are kept free before and after every booking.')
        ->and($before)->toBeInstanceOf(BookingRefused::class)
        ->and(RentalBooking::query()->count())->toBe(3);
});

test('blocks hold a vehicle like rentals do', function () {
    $vehicle = fleetVehicle();
    $block   = holdAt($vehicle, '09:00', '12:00', RentalBooking::KIND_BLOCK, ['reason' => 'Service']);

    $rental = refusalOf(fn () => holdAt($vehicle, '10:00', '11:00'));
    $other  = refusalOf(fn () => holdAt($vehicle, '10:00', '11:00', RentalBooking::KIND_BLOCK));

    expect($block->kind)->toBe('block')
        ->and($rental?->getMessage())->toBe('This overlaps a block (Service) on the same vehicle.')
        ->and($other?->conflict?->uuid)->toBe($block->uuid);
});

test('a block without a reason is named by its id', function () {
    $vehicle = fleetVehicle();
    $block   = holdAt($vehicle, '09:00', '12:00', RentalBooking::KIND_BLOCK);

    expect(refusalOf(fn () => holdAt($vehicle, '10:00', '11:00'))?->getMessage())
        ->toBe(sprintf('This overlaps block %s on the same vehicle.', $block->public_id));
});

test('released and deleted bookings free the vehicle', function () {
    $vehicle  = fleetVehicle();
    $released = holdAt($vehicle, '09:00', '12:00');
    $service  = new BookingService();
    $service->release($released, 'Cancelled by the renter');
    $deleted = holdAt($vehicle, '13:00', '15:00', RentalBooking::KIND_BLOCK);
    $deleted->delete();

    holdAt($vehicle, '09:00', '12:00');
    holdAt($vehicle, '13:00', '15:00');

    expect($released->fresh())->status->toBe('released')->reason->toBe('Cancelled by the renter')
        ->and(RentalBooking::query()->holding()->count())->toBe(2);
});

test('releasing twice changes nothing, and a release without a reason keeps the old one', function () {
    $service = new BookingService();
    $booking = holdAt(fleetVehicle(), '09:00', '12:00', RentalBooking::KIND_BLOCK, ['reason' => 'Service']);

    $service->release($booking);
    $updatedAt = $booking->fresh()->updated_at;
    $again     = $service->release($booking, 'Changed');

    expect($again->fresh())->status->toBe('released')->reason->toBe('Service')
        ->and($again->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
});

test('active bookings hold the vehicle too', function () {
    $vehicle = fleetVehicle();
    $booking = holdAt($vehicle, '09:00', '12:00');
    $booking->update(['status' => RentalBooking::STATUS_ACTIVE]);

    expect(refusalOf(fn () => holdAt($vehicle, '10:00', '11:00')))->toBeInstanceOf(BookingRefused::class);
});

test('other vehicles and other companies do not get in the way', function () {
    $vehicle = fleetVehicle();
    $other   = fleetVehicle();
    holdAt($other, '09:00', '12:00');
    RentalBooking::create(['company_uuid' => 'another-company', 'vehicle_uuid' => $vehicle, 'starts_at' => '2027-06-01 09:00', 'ends_at' => '2027-06-01 12:00']);

    holdAt($vehicle, '09:00', '12:00');

    expect(RentalBooking::query()->where('vehicle_uuid', $vehicle)->count())->toBe(2);
});

test('a vehicle outside the rental fleet cannot be booked', function () {
    $outside = TestDatabase::vehicle();
    $removed = fleetVehicle();
    RentalVehicle::query()->where('vehicle_uuid', $removed)->first()->delete();
    $elsewhere = TestDatabase::vehicle();
    RentalVehicle::create(['company_uuid' => 'another-company', 'vehicle_uuid' => $elsewhere]);

    foreach ([$outside, $removed, $elsewhere] as $vehicle) {
        expect(refusalOf(fn () => holdAt($vehicle, '09:00', '12:00'))?->getMessage())->toBe('That vehicle is not in the rental fleet.');
    }
});

test('a paused vehicle takes blocks but not rentals', function () {
    $vehicle = fleetVehicle(['active' => false]);

    $refusal = refusalOf(fn () => holdAt($vehicle, '09:00', '12:00'));
    $block   = holdAt($vehicle, '09:00', '12:00', RentalBooking::KIND_BLOCK);

    expect($refusal?->getMessage())->toBe('That vehicle is paused, so it cannot be rented. A block can still be placed on it.')
        ->and($block->exists)->toBeTrue();
});

test('a range must have both ends, the end after the start', function (?string $from, ?string $to) {
    $vehicle = fleetVehicle();

    expect(refusalOf(fn () => (new BookingService())->hold($vehicle, $from, $to))?->getMessage())
        ->toBe('A booking needs a start and an end, and the end must be after the start.');
})->with([
    'no start'      => [null, '2027-06-01 12:00'],
    'no end'        => ['2027-06-01 09:00', null],
    'end at start'  => ['2027-06-01 09:00', '2027-06-01 09:00'],
    'end before'    => ['2027-06-01 12:00', '2027-06-01 09:00'],
    'not a time'    => ['someday', '2027-06-01 09:00'],
]);

test('an unknown kind is a programming error', function () {
    (new BookingService())->hold(fleetVehicle(), '2027-06-01 09:00', '2027-06-01 12:00', 'repair');
})->throws(InvalidArgumentException::class, 'Unknown booking kind "repair".');

test('a booking can be moved and resized over its own old range', function () {
    $vehicle = fleetVehicle();
    $booking = holdAt($vehicle, '09:00', '12:00');

    $moved = (new BookingService())->move($booking, null, '2027-06-01 10:00', '2027-06-01 14:00');

    expect($moved->uuid)->toBe($booking->uuid)
        ->and($moved->vehicle_uuid)->toBe($vehicle)
        ->and($moved->fresh()->starts_at->toIso8601ZuluString())->toBe('2027-06-01T10:00:00Z')
        ->and($moved->fresh()->ends_at->toIso8601ZuluString())->toBe('2027-06-01T14:00:00Z');
});

test('a booking can be moved to another fleet vehicle', function () {
    $booking = holdAt(fleetVehicle(), '09:00', '12:00');
    $other   = fleetVehicle();

    $moved = (new BookingService())->move($booking, $other, '2027-06-01 09:00', '2027-06-01 12:00');

    expect($moved->fresh()->vehicle_uuid)->toBe($other);
});

test('a move onto another booking is refused and changes nothing', function () {
    $vehicle = fleetVehicle();
    $other   = fleetVehicle();
    $first   = holdAt($vehicle, '09:00', '12:00');
    $second  = holdAt($vehicle, '13:00', '15:00');
    $third   = holdAt($other, '09:00', '12:00');
    $service = new BookingService();

    $sameVehicle = refusalOf(fn () => $service->move($second, null, '2027-06-01 11:00', '2027-06-01 15:00'));
    $toOther     = refusalOf(fn () => $service->move($second, $other, '2027-06-01 10:00', '2027-06-01 11:00'));

    expect($sameVehicle?->conflict?->uuid)->toBe($first->uuid)
        ->and($toOther?->conflict?->uuid)->toBe($third->uuid)
        ->and($second->fresh()->vehicle_uuid)->toBe($vehicle)
        ->and($second->fresh()->starts_at->toIso8601ZuluString())->toBe('2027-06-01T13:00:00Z');
});

test('a move onto a paused vehicle is refused for a rental but allowed for a block', function () {
    $paused  = fleetVehicle(['active' => false]);
    $rental  = holdAt(fleetVehicle(), '09:00', '12:00');
    $block   = holdAt(fleetVehicle(), '09:00', '12:00', RentalBooking::KIND_BLOCK);
    $service = new BookingService();

    expect(refusalOf(fn () => $service->move($rental, $paused, '2027-06-01 09:00', '2027-06-01 12:00')))->toBeInstanceOf(BookingRefused::class)
        ->and($service->move($block, $paused, '2027-06-01 09:00', '2027-06-01 12:00')->vehicle_uuid)->toBe($paused);
});

test('a released booking cannot be moved', function () {
    $booking = holdAt(fleetVehicle(), '09:00', '12:00');
    $stale   = RentalBooking::query()->where('uuid', $booking->uuid)->first();
    (new BookingService())->release($booking);

    expect(refusalOf(fn () => (new BookingService())->move($stale, null, '2027-06-01 10:00', '2027-06-01 13:00'))?->getMessage())
        ->toBe('This booking has been released and can no longer be changed.');
});

test('a move needs a valid range too', function () {
    $booking = holdAt(fleetVehicle(), '09:00', '12:00');

    expect(refusalOf(fn () => (new BookingService())->move($booking, null, '2027-06-01 12:00', '2027-06-01 09:00')))->toBeInstanceOf(BookingRefused::class);
});

test('conflictFor reports the earliest booking in the way, and nothing for a free range', function () {
    $vehicle = fleetVehicle();
    $early   = holdAt($vehicle, '09:00', '10:00');
    holdAt($vehicle, '11:00', '12:00');
    $service = new BookingService();

    expect($service->conflictFor($vehicle, Carbon::parse('2027-06-01 08:00'), Carbon::parse('2027-06-01 13:00'))?->uuid)->toBe($early->uuid)
        ->and($service->conflictFor($vehicle, Carbon::parse('2027-06-01 08:00'), Carbon::parse('2027-06-01 13:00'), $early->uuid)?->uuid)->not->toBe($early->uuid)
        ->and($service->conflictFor($vehicle, Carbon::parse('2027-06-01 13:00'), Carbon::parse('2027-06-01 14:00')))->toBeNull();
});
