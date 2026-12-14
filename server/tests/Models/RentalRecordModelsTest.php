<?php

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Vendor;
use Fleetbase\Rentals\Http\Resources\v1\Rental as RentalResource;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalBooking;
use Fleetbase\Rentals\Models\RentalCharge;
use Fleetbase\Rentals\Models\RentalRenterProfile;
use Fleetbase\Rentals\Tests\Support\TestDatabase;

beforeEach(fn () => TestDatabase::boot());

test('a rental accepts a contact or a vendor as its customer, by any of their names', function () {
    expect(Rental::customerClass('contact'))->toBe(Contact::class)
        ->and(Rental::customerClass('fleet-ops:vendor'))->toBe(Vendor::class)
        ->and(Rental::customerClass(Vendor::class))->toBe(Vendor::class)
        ->and(Rental::customerClass('fleet-ops:driver'))->toBeNull()
        ->and(Rental::customerClass(null))->toBeNull()
        ->and((new Rental(['customer_type' => 'Something\\Else']))->customerKind())->toBeNull();
});

test('a rental is named by its number, or as a quote before it has one', function () {
    $quote = Rental::create(['company_uuid' => TestDatabase::COMPANY]);

    expect($quote->reference())->toBe('quote ' . $quote->public_id)
        ->and((new Rental(['number' => 'RN-00007']))->reference())->toBe('rental RN-00007')
        ->and($quote->isQuote())->toBeTrue();
});

test('a booking is named after its rental', function () {
    $rental  = Rental::create(['company_uuid' => TestDatabase::COMPANY, 'number' => 'RN-00003', 'status' => 'reserved']);
    $booking = RentalBooking::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => 'car', 'starts_at' => '2027-01-01', 'ends_at' => '2027-01-02', 'rental_uuid' => $rental->uuid]);
    $orphan  = RentalBooking::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => 'car', 'starts_at' => '2027-02-01', 'ends_at' => '2027-02-02']);

    expect($booking->reference())->toBe('rental RN-00003')
        ->and($booking->rental->uuid)->toBe($rental->uuid)
        ->and($orphan->reference())->toBe('booking ' . $orphan->public_id);
});

test('a charge belongs to its rental and works out its own tax', function () {
    $rental = Rental::create(['company_uuid' => TestDatabase::COMPANY]);
    $charge = RentalCharge::create(['company_uuid' => TestDatabase::COMPANY, 'rental_uuid' => $rental->uuid, 'type' => 'extra', 'amount' => 1999, 'tax_rate' => 7.5]);

    expect($charge->rental->uuid)->toBe($rental->uuid)
        ->and($charge->tax())->toBe(150)
        ->and($charge->source)->toBe('manual');
});

test('a renter profile masks its identity number and knows when its licence has run out', function () {
    $profile = new RentalRenterProfile(['id_number' => 'AB12345678', 'licence_expires_at' => now()->subDay()->toDateString()]);

    expect($profile->maskedIdNumber())->toBe('••••••5678')
        ->and((new RentalRenterProfile(['id_number' => '12']))->maskedIdNumber())->toBe('12')
        ->and((new RentalRenterProfile(['id_number' => '']))->maskedIdNumber())->toBeNull()
        ->and((new RentalRenterProfile())->maskedIdNumber())->toBeNull()
        ->and($profile->isLicenceExpired())->toBeTrue()
        ->and((new RentalRenterProfile(['licence_expires_at' => now()->toDateString()]))->isLicenceExpired())->toBeFalse()
        ->and((new RentalRenterProfile())->isLicenceExpired())->toBeFalse()
        ->and($profile->isVerified())->toBeFalse()
        ->and($profile->getHidden())->toBe(['id_number']);
});

test('the rental resource names the renter and leaves out what is missing', function () {
    $contact = TestDatabase::contact(['name' => 'Mary Jackson']);
    $profile = RentalRenterProfile::create(['company_uuid' => TestDatabase::COMPANY, 'contact_uuid' => $contact, 'licence_number' => 'L-1', 'licence_expires_at' => '2029-05-01', 'verified_at' => now()]);
    $rental  = Rental::create(['company_uuid' => TestDatabase::COMPANY, 'renter_profile_uuid' => $profile->uuid, 'customer_uuid' => 'gone', 'customer_type' => Contact::class, 'vehicle_uuid' => 'gone']);

    $data = (new RentalResource($rental))->toArray(request());

    expect($data['renter'])->toBe(['uuid' => $profile->uuid, 'public_id' => $profile->public_id, 'name' => 'Mary Jackson', 'licence_number' => 'L-1', 'licence_expires_at' => '2029-05-01', 'verified' => true])
        ->and($data['customer'])->toBeNull()
        ->and($data['vehicle'])->toBeNull()
        ->and($data['rate_plan_name'])->toBeNull()
        ->and($data['charges'])->toBe([])
        ->and($data['subtotal'])->toBe(0);
});
