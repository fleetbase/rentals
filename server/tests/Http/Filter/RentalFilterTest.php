<?php

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Vendor;
use Fleetbase\Rentals\Http\Filter\RentalFilter;
use Fleetbase\Rentals\Http\Filter\RentalRenterProfileFilter;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalRenterProfile;
use Fleetbase\Rentals\Tests\Support\TestDatabase;

beforeEach(function () {
    TestDatabase::boot();

    $this->ada     = TestDatabase::contact(['name' => 'Ada Lovelace', 'email' => 'ada@example.test']);
    $this->grace   = TestDatabase::contact(['name' => 'Grace Hopper', 'email' => 'grace@example.test', 'phone' => '+15550100']);
    $this->engines = TestDatabase::vendor(['name' => 'Analytical Engines']);
    $this->corolla = TestDatabase::vehicle(['name' => 'Corolla', 'plate_number' => 'SGX 1']);
    $this->yaris   = TestDatabase::vehicle(['name' => 'Yaris', 'plate_number' => 'SGY 2']);

    $this->graceProfile = RentalRenterProfile::create(['company_uuid' => TestDatabase::COMPANY, 'contact_uuid' => $this->grace, 'licence_number' => 'L-GRACE', 'verified_at' => now()]);

    $rental = fn (string $number, string $status, string $customer, string $type, string $vehicle, array $extra = []) => Rental::create(array_merge([
        'company_uuid'  => TestDatabase::COMPANY,
        'number'        => $number,
        'status'        => $status,
        'customer_uuid' => $customer,
        'customer_type' => $type,
        'vehicle_uuid'  => $vehicle,
    ], $extra));

    $rental('RN-1', 'quote', $this->ada, Contact::class, $this->corolla);
    $rental('RN-2', 'reserved', $this->grace, Contact::class, $this->yaris, ['renter_profile_uuid' => $this->graceProfile->uuid]);
    $rental('RN-3', 'cancelled', $this->engines, Vendor::class, $this->corolla);
    $rental('RN-4', 'reserved', $this->ada, Contact::class, $this->corolla, ['company_uuid' => 'another-company']);
});

function rentalNumbers(array $query): array
{
    $request = TestDatabase::request('GET', 'rentals/int/v1/rentals', $query);

    return (new RentalFilter($request))->apply(Rental::query())->orderBy('number')->pluck('number')->all();
}

function renterNames(array $query): array
{
    $request = TestDatabase::request('GET', 'rentals/int/v1/renter-profiles', $query);

    return (new RentalRenterProfileFilter($request))->apply(RentalRenterProfile::query())->orderBy('licence_number')->pluck('licence_number')->all();
}

test('the signed-in company\'s rentals are listed', function () {
    expect(rentalNumbers([]))->toBe(['RN-1', 'RN-2', 'RN-3']);
});

test('rentals are found by number, customer, vehicle or plate', function () {
    expect(rentalNumbers(['query' => 'RN-2']))->toBe(['RN-2'])
        ->and(rentalNumbers(['query' => 'hopper']))->toBe(['RN-2'])
        ->and(rentalNumbers(['query' => 'Analytical']))->toBe(['RN-3'])
        ->and(rentalNumbers(['query' => 'corolla']))->toBe(['RN-1', 'RN-3'])
        ->and(rentalNumbers(['query' => 'SGY']))->toBe(['RN-2']);
});

test('rentals are filtered by status, vehicle, customer and renter', function () {
    expect(rentalNumbers(['status' => 'reserved']))->toBe(['RN-2'])
        ->and(rentalNumbers(['status' => 'quote, cancelled']))->toBe(['RN-1', 'RN-3'])
        ->and(rentalNumbers(['status' => 'nonsense']))->toBe(['RN-1', 'RN-2', 'RN-3'])
        ->and(rentalNumbers(['vehicle' => $this->corolla]))->toBe(['RN-1', 'RN-3'])
        ->and(rentalNumbers(['customer' => $this->ada]))->toBe(['RN-1'])
        ->and(rentalNumbers(['renter_profile' => $this->graceProfile->uuid]))->toBe(['RN-2']);
});

test('renters are found by name, email, phone or licence number, and by verification', function () {
    RentalRenterProfile::create(['company_uuid' => TestDatabase::COMPANY, 'contact_uuid' => $this->ada, 'licence_number' => 'L-ADA', 'id_number' => 'SECRET-1']);
    RentalRenterProfile::create(['company_uuid' => 'another-company', 'contact_uuid' => $this->ada, 'licence_number' => 'L-ELSEWHERE']);

    expect(renterNames([]))->toBe(['L-ADA', 'L-GRACE'])
        ->and(renterNames(['query' => 'lovelace']))->toBe(['L-ADA'])
        ->and(renterNames(['query' => 'grace@']))->toBe(['L-GRACE'])
        ->and(renterNames(['query' => '5550100']))->toBe(['L-GRACE'])
        ->and(renterNames(['query' => 'L-GR']))->toBe(['L-GRACE'])
        ->and(renterNames(['query' => 'SECRET']))->toBe([])
        ->and(renterNames(['contact' => $this->ada]))->toBe(['L-ADA'])
        ->and(renterNames(['verified' => 'true']))->toBe(['L-GRACE'])
        ->and(renterNames(['verified' => 'false']))->toBe(['L-ADA']);
});
