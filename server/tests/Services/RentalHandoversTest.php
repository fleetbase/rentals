<?php

use Fleetbase\Models\File;
use Fleetbase\Rentals\Events\RentalCheckedIn;
use Fleetbase\Rentals\Events\RentalCheckedOut;
use Fleetbase\Rentals\Exceptions\RentalRefused;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalBooking;
use Fleetbase\Rentals\Models\RentalCharge;
use Fleetbase\Rentals\Models\RentalDamage;
use Fleetbase\Rentals\Models\RentalHandover;
use Fleetbase\Rentals\Models\RentalRatePlan;
use Fleetbase\Rentals\Models\RentalRenterProfile;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Services\RentalFiles;
use Fleetbase\Rentals\Services\RentalHandovers;
use Fleetbase\Rentals\Services\RentalLifecycle;
use Fleetbase\Rentals\Support\RentalSettings;
use Fleetbase\Rentals\Tests\Support\HandoverFixtures;
use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Fleetbase\TestSupport\EventRecorder;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;

/** The Rentals events recorded, without the core lifecycle events of the rows written. */
function rentalEvents(): array
{
    return array_values(array_filter(EventRecorder::$events, fn (object $event) => str_starts_with(get_class($event), 'Fleetbase\\Rentals\\Events\\')));
}

function handovers(): RentalHandovers
{
    return app(RentalHandovers::class);
}

beforeEach(function () {
    TestDatabase::boot();
    TestDatabase::company();
    TestDatabase::user();
    EventRecorder::reset();
    HandoverFixtures::storage($this);
    Carbon::setTestNow('2027-03-01T09:00:00Z');

    $this->plan = RentalRatePlan::create([
        'company_uuid'              => TestDatabase::COMPANY,
        'name'                      => 'Compact',
        'currency'                  => 'USD',
        'daily_rate'                => 5000,
        'hourly_rate'               => 1000,
        'included_distance_per_day' => 200,
        'excess_distance_rate'      => 50,
        'late_fee_per_hour'         => 1500,
        'deposit_amount'            => 30000,
        'tax_rate'                  => 10,
        'grace_minutes'             => 30,
    ]);
    $this->vehicle = TestDatabase::vehicle(['odometer' => 11800, 'name' => 'Toyota Corolla', 'plate_number' => 'SGX 1234']);
    RentalVehicle::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => $this->vehicle, 'rate_plan_uuid' => $this->plan->uuid]);
    $this->customer = TestDatabase::contact(['name' => 'Katherine Johnson', 'email' => 'katherine@example.test']);
    $this->profile  = RentalRenterProfile::create(['company_uuid' => TestDatabase::COMPANY, 'contact_uuid' => $this->customer, 'licence_number' => 'S1234567', 'licence_expires_at' => '2030-01-01']);

    $lifecycle    = app(RentalLifecycle::class);
    $this->rental = $lifecycle->confirm($lifecycle->quote([
        'customer_uuid' => $this->customer,
        'customer_type' => 'fleet-ops:contact',
        'vehicle_uuid'  => $this->vehicle,
        'pickup_at'     => '2027-03-01T10:00:00Z',
        'return_due_at' => '2027-03-04T10:00:00Z',
    ]));
    EventRecorder::reset();
});

afterEach(function () {
    Carbon::setTestNow();
    HandoverFixtures::cleanUp($this);
});

test('checking out records the handover, signs and stores the agreement, and puts the vehicle in use', function () {
    $photo  = HandoverFixtures::photo($this->rental);
    $damage = HandoverFixtures::photo($this->rental);
    $input  = HandoverFixtures::checkOutInput(['photo_uuids' => [$photo->uuid], 'damages' => [['area' => 'Rear bumper', 'description' => 'Light scuff', 'severity' => 'minor', 'photo_uuids' => [$damage->uuid]]]]);

    $rental   = handovers()->checkOut($this->rental, $input, ['ip' => '203.0.113.9', 'user_agent' => 'Desk tablet']);
    $handover = RentalHandover::query()->where('rental_uuid', $rental->uuid)->firstOrFail();
    $files    = app(RentalFiles::class);
    $pdf      = $files->read($rental->agreement);

    expect($rental->status)->toBe(Rental::STATUS_ACTIVE)
        ->and($rental->picked_up_at->toIso8601ZuluString())->toBe('2027-03-01T09:00:00Z')
        ->and(RentalBooking::query()->where('rental_uuid', $rental->uuid)->value('status'))->toBe(RentalBooking::STATUS_ACTIVE)
        ->and($handover->kind)->toBe(RentalHandover::KIND_CHECK_OUT)
        ->and($handover->odometer)->toBe(12000)
        ->and($handover->fuel_level)->toBe(100)
        ->and($handover->checklist)->toBe(['Spare tyre' => true, 'Warning triangle' => false])
        ->and($handover->notes)->toBe('Child seat fitted.')
        ->and($handover->performed_by_uuid)->toBe('user-rentals-test')
        ->and($handover->signer_name)->toBe('Katherine Johnson')
        ->and($handover->signed_at)->not->toBeNull()
        ->and($handover->signature_evidence['ip'])->toBe('203.0.113.9')
        ->and($handover->signature_evidence['user_agent'])->toBe('Desk tablet')
        ->and($handover->signature_evidence['document_hash'])->toBe(hash('sha256', $pdf))
        ->and($handover->signature_evidence['document_file_uuid'])->toBe($rental->agreement_file_uuid)
        ->and(str_starts_with($pdf, '%PDF'))->toBeTrue()
        ->and($rental->agreement->type)->toBe(RentalFiles::AGREEMENT_TYPE)
        ->and($rental->agreement->original_filename)->toBe('Rental agreement ' . $rental->number . '.pdf')
        ->and($handover->photos()->pluck('uuid')->all())->toBe([$photo->uuid])
        ->and($handover->customer_signature_file_uuid)->not->toBeNull()
        ->and($handover->staff_signature_file_uuid)->not->toBeNull()
        ->and(File::query()->where('subject_uuid', $handover->uuid)->where('type', RentalHandover::SIGNATURE_TYPE)->count())->toBe(2)
        ->and($rental->terms['agreement_terms'])->toBe('')
        ->and($rental->meta['vehicle_status_before'])->toBe('available')
        ->and(Capsule::table('vehicles')->where('uuid', $this->vehicle)->first())->status->toBe('in_use')
        ->and((int) Capsule::table('vehicles')->where('uuid', $this->vehicle)->value('odometer'))->toBe(12000)
        ->and(rentalEvents())->toHaveCount(1)
        ->and(rentalEvents()[0])->toBeInstanceOf(RentalCheckedOut::class);

    $recorded = RentalDamage::query()->where('rental_uuid', $rental->uuid)->firstOrFail();
    expect($recorded->only(['area', 'description', 'severity', 'pre_existing', 'chargeable', 'estimated_cost', 'vehicle_uuid', 'handover_uuid']))->toBe([
        'area'           => 'Rear bumper',
        'description'    => 'Light scuff',
        'severity'       => 'minor',
        'pre_existing'   => true,
        'chargeable'     => false,
        'estimated_cost' => null,
        'vehicle_uuid'   => $this->vehicle,
        'handover_uuid'  => $handover->uuid,
    ])->and($recorded->photos()->pluck('uuid')->all())->toBe([$damage->uuid]);
});

test('the agreement shows the parties, the vehicle, the condition, the price and the terms', function () {
    RentalSettings::save(['agreement_terms' => "1. Return the vehicle on time.\n2. No smoking <inside>."]);

    $rental   = handovers()->checkOut($this->rental, HandoverFixtures::checkOutInput());
    $handover = $rental->handovers()->firstOrFail();
    $html     = app(Fleetbase\Rentals\Services\AgreementRenderer::class)->html(app(Fleetbase\Rentals\Services\AgreementRenderer::class)->data($rental, $handover, null, null, 'Grace Hopper'));

    expect($html)->toContain('Lovelace Car Hire')
        ->toContain($rental->number)
        ->toContain('Katherine Johnson')
        ->toContain('katherine@example.test')
        ->toContain('Licence S1234567')
        ->toContain('Valid until 1 Jan 2030')
        ->toContain('Toyota Corolla')
        ->toContain('Plate SGX 1234')
        ->toContain('Odometer 12,000 km')
        ->toContain('Fuel 8/8')
        ->toContain('Mon 1 Mar 2027, 18:00 (Asia/Singapore)')
        ->toContain('Spare tyre: present')
        ->toContain('Warning triangle: missing')
        ->toContain('Rear bumper — Light scuff (minor)')
        ->toContain('3 days')
        ->toContain('$165.00')
        ->toContain('Deposit $300.00')
        ->toContain('600 km included, then $0.50 per km.')
        ->toContain('more than 30 minutes late is charged $15.00 per hour')
        ->toContain('No smoking &lt;inside&gt;.')
        ->toContain('Grace Hopper')
        ->and($rental->terms['agreement_terms'])->toBe("1. Return the vehicle on time.\n2. No smoking <inside>.");
});

test('with contracts issued elsewhere no agreement is produced, and the vehicle status is left alone when sync is off', function () {
    RentalSettings::save(['external_contract_mode' => true, 'sync_vehicle_status' => false]);

    $rental = handovers()->checkOut($this->rental, HandoverFixtures::checkOutInput());

    expect($rental->status)->toBe(Rental::STATUS_ACTIVE)
        ->and($rental->agreement_file_uuid)->toBeNull()
        ->and($rental->handovers()->first()->signature_evidence)->not->toHaveKey('document_hash')
        ->and(Capsule::table('vehicles')->where('uuid', $this->vehicle)->value('status'))->toBe('available')
        ->and($rental->meta)->not->toHaveKey('vehicle_status_set');
});

test('check-out is refused without a renter, a valid and checked licence, or both signatures', function (Closure $arrange, array $input, string $message) {
    $arrange($this);

    expect(fn () => handovers()->checkOut($this->rental->fresh(), HandoverFixtures::checkOutInput($input)))->toThrow(RentalRefused::class, $message);
    expect($this->rental->fresh()->status)->toBe(Rental::STATUS_RESERVED)
        ->and(RentalHandover::query()->count())->toBe(0)
        ->and(File::query()->whereIn('type', [RentalHandover::SIGNATURE_TYPE, RentalFiles::AGREEMENT_TYPE])->count())->toBe(0);
})->with([
    'no renter'         => [fn ($test) => Rental::query()->where('uuid', $test->rental->uuid)->update(['renter_profile_uuid' => null]), [], 'Choose the renter'],
    'licence runs out'  => [fn ($test) => $test->profile->update(['licence_expires_at' => '2027-03-02']), [], 'runs out before the vehicle is due back'],
    'licence expired'   => [fn ($test) => $test->profile->update(['licence_expires_at' => '2026-01-01']), [], 'runs out before the vehicle is due back'],
    'licence unchecked' => [fn () => null, ['licence_checked' => false], 'Check the renter'],
    'no customer sign'  => [fn () => null, ['customer_signature' => null], 'both sign'],
    'not a PNG'         => [fn () => null, ['staff_signature' => 'data:image/png;base64,' . base64_encode('not a png')], 'both sign'],
    'no signer name'    => [fn () => null, ['signer_name' => '  '], 'both sign'],
]);

test('only a reserved rental can be checked out, and only once', function () {
    handovers()->checkOut($this->rental, HandoverFixtures::checkOutInput());

    expect(fn () => handovers()->checkOut($this->rental, HandoverFixtures::checkOutInput()))->toThrow(RentalRefused::class, 'An active rental cannot be checked out.');
});

test('a photo that is not one of the rental\'s waiting photos is refused, and nothing is kept', function () {
    $other = HandoverFixtures::photo($this->rental);
    app(RentalFiles::class)->attach($other, $this->profile);

    expect(fn () => handovers()->checkOut($this->rental, HandoverFixtures::checkOutInput(['photo_uuids' => ['missing-photo']])))->toThrow(RentalRefused::class, 'A photo was not found')
        ->and(fn () => handovers()->checkOut($this->rental, HandoverFixtures::checkOutInput(['photo_uuids' => [$other->uuid]])))->toThrow(RentalRefused::class, 'A photo was not found');
    expect(RentalHandover::query()->count())->toBe(0);
});

test('files stored before a failure are removed again', function () {
    // The agreement fails to render after the signatures are stored.
    Container::getInstance()->instance(Fleetbase\Rentals\Services\AgreementRenderer::class, new class extends Fleetbase\Rentals\Services\AgreementRenderer {
        public function render(...$arguments): string
        {
            throw new RuntimeException('Renderer down');
        }
    });

    expect(fn () => handovers()->checkOut($this->rental, HandoverFixtures::checkOutInput()))->toThrow(RuntimeException::class, 'Renderer down');
    expect(File::query()->where('type', RentalHandover::SIGNATURE_TYPE)->count())->toBe(0)
        ->and(glob($this->disk . '/rentals/rental-files/*/*/*.png') ?: [])->toBe([])
        ->and($this->rental->fresh()->status)->toBe(Rental::STATUS_RESERVED);

    Container::getInstance()->forgetInstance(Fleetbase\Rentals\Services\AgreementRenderer::class);
});

test('checking in adds the return charges, frees the vehicle and makes it available again', function () {
    RentalSettings::save(['refuel_charge_per_eighth' => 2500]);
    $rental = handovers()->checkOut($this->rental, HandoverFixtures::checkOutInput());
    $photo  = HandoverFixtures::photo($rental);
    Carbon::setTestNow('2027-03-04T11:20:00Z'); // 80 minutes late

    $rental = handovers()->checkIn($rental, [
        'odometer'     => 12700,
        'fuel_eighths' => 6,
        'checklist'    => ['Spare tyre' => true],
        'damages'      => [['area' => 'Windscreen', 'description' => 'Chip', 'severity' => 'moderate', 'estimated_cost' => 12000, 'chargeable' => true, 'photo_uuids' => [$photo->uuid]]],
    ]);

    $checkIn = $rental->handovers()->where('kind', RentalHandover::KIND_CHECK_IN)->firstOrFail();
    $lines   = RentalCharge::query()->where('rental_uuid', $rental->uuid)->where('type', '!=', 'base')->orderBy('id')->get()->map->only(['type', 'description', 'quantity', 'unit_price', 'amount', 'source'])->all();

    expect($rental->status)->toBe(Rental::STATUS_RETURNED)
        ->and($rental->returned_at->toIso8601ZuluString())->toBe('2027-03-04T11:20:00Z')
        ->and(RentalBooking::query()->where('rental_uuid', $rental->uuid)->value('status'))->toBe(RentalBooking::STATUS_RELEASED)
        ->and($checkIn->odometer)->toBe(12700)
        ->and($checkIn->fuel_level)->toBe(75)
        ->and($checkIn->signed_at)->toBeNull()
        ->and($checkIn->signature_evidence)->toBeNull()
        ->and($lines)->toBe([
            ['type' => 'excess_distance', 'description' => '100 km over the allowance', 'quantity' => 100.0, 'unit_price' => 50, 'amount' => 5000, 'source' => 'system'],
            ['type' => 'late', 'description' => 'Late return, 2 hours', 'quantity' => 2.0, 'unit_price' => 1500, 'amount' => 3000, 'source' => 'system'],
            ['type' => 'fuel', 'description' => 'Refuelling, 2/8 of a tank', 'quantity' => 2.0, 'unit_price' => 2500, 'amount' => 5000, 'source' => 'system'],
            ['type' => 'damage', 'description' => 'Damage: Windscreen', 'quantity' => 1.0, 'unit_price' => 12000, 'amount' => 12000, 'source' => 'system'],
        ])
        ->and(Capsule::table('vehicles')->where('uuid', $this->vehicle)->value('status'))->toBe('available')
        ->and((int) Capsule::table('vehicles')->where('uuid', $this->vehicle)->value('odometer'))->toBe(12700)
        ->and($rental->meta)->not->toHaveKey('vehicle_status_set')
        ->and(rentalEvents()[1])->toBeInstanceOf(RentalCheckedIn::class);

    $damage = RentalDamage::query()->where('handover_uuid', $checkIn->uuid)->firstOrFail();
    expect($damage->pre_existing)->toBeFalse()
        ->and($damage->chargeable)->toBeTrue()
        ->and($damage->estimated_cost)->toBe(12000)
        ->and($damage->photos()->pluck('uuid')->all())->toBe([$photo->uuid]);
});

test('a check-in with signatures keeps them and their evidence', function () {
    $rental = handovers()->checkOut($this->rental, HandoverFixtures::checkOutInput());
    $rental = handovers()->checkIn($rental, ['odometer' => 12100, 'fuel_eighths' => 8, 'signer_name' => 'Katherine Johnson', 'customer_signature' => HandoverFixtures::signature()], ['ip' => '203.0.113.9', 'user_agent' => 'Desk tablet']);

    $checkIn = $rental->handovers()->where('kind', RentalHandover::KIND_CHECK_IN)->firstOrFail();
    expect($checkIn->signer_name)->toBe('Katherine Johnson')
        ->and($checkIn->customer_signature_file_uuid)->not->toBeNull()
        ->and($checkIn->staff_signature_file_uuid)->toBeNull()
        ->and($checkIn->signature_evidence)->toBe(['ip' => '203.0.113.9', 'user_agent' => 'Desk tablet'])
        ->and(RentalCharge::query()->where('rental_uuid', $rental->uuid)->where('type', '!=', 'base')->count())->toBe(0);
});

test('a vehicle whose status someone changed meanwhile keeps it at check-in', function () {
    $rental = handovers()->checkOut($this->rental, HandoverFixtures::checkOutInput());
    Capsule::table('vehicles')->where('uuid', $this->vehicle)->update(['status' => 'in_service', 'odometer' => 20000]);

    handovers()->checkIn($rental, ['odometer' => 12100, 'fuel_eighths' => 8]);

    expect(Capsule::table('vehicles')->where('uuid', $this->vehicle)->first())->status->toBe('in_service')
        ->and((int) Capsule::table('vehicles')->where('uuid', $this->vehicle)->value('odometer'))->toBe(20000);
});

test('the check-in preview shows the charges without saving anything', function () {
    $rental = handovers()->checkOut($this->rental, HandoverFixtures::checkOutInput());
    Carbon::setTestNow('2027-03-04T10:10:00Z');

    $lines = handovers()->previewCheckIn($rental, ['odometer' => 12650, 'fuel_eighths' => 8, 'damages' => [['area' => 'Door', 'estimated_cost' => 4000, 'chargeable' => true]]]);

    expect(array_map(fn ($line) => $line->description(), $lines))->toBe(['50 km over the allowance', 'Damage: Door'])
        ->and($rental->fresh()->status)->toBe(Rental::STATUS_ACTIVE)
        ->and(RentalHandover::query()->count())->toBe(1)
        ->and(RentalCharge::query()->where('type', '!=', 'base')->count())->toBe(0);
});

test('check-in is refused below the check-out odometer, and for a rental that is not out', function () {
    expect(fn () => handovers()->checkIn($this->rental, ['odometer' => 12000, 'fuel_eighths' => 8]))->toThrow(RentalRefused::class, 'A reserved rental cannot be checked in.')
        ->and(fn () => handovers()->previewCheckIn($this->rental, ['odometer' => 12000, 'fuel_eighths' => 8]))->toThrow(RentalRefused::class, 'A reserved rental cannot be checked in.');

    $rental = handovers()->checkOut($this->rental, HandoverFixtures::checkOutInput());

    expect(fn () => handovers()->checkIn($rental, ['odometer' => 11999, 'fuel_eighths' => 8]))->toThrow(RentalRefused::class, 'less than at check-out (12,000)');
    expect($rental->fresh()->status)->toBe(Rental::STATUS_ACTIVE);
});

test('a vehicle that is no longer in Fleet-Ops does not stop a handover', function () {
    Capsule::table('vehicles')->where('uuid', $this->vehicle)->delete();

    $rental = handovers()->checkOut($this->rental, HandoverFixtures::checkOutInput());
    $rental = handovers()->checkIn($rental, ['odometer' => 12100, 'fuel_eighths' => 8]);

    expect($rental->status)->toBe(Rental::STATUS_RETURNED)
        ->and($rental->meta)->not->toHaveKey('vehicle_status_before');
});

test('signature data URLs are accepted only as PNGs of a sensible size', function () {
    expect(RentalFiles::signatureBytes(HandoverFixtures::signature()))->toStartWith("\x89PNG")
        ->and(RentalFiles::signatureBytes(null))->toBeNull()
        ->and(RentalFiles::signatureBytes('data:image/jpeg;base64,AAAA'))->toBeNull()
        ->and(RentalFiles::signatureBytes('data:image/png;base64,***'))->toBeNull()
        ->and(RentalFiles::signatureBytes('data:image/png;base64,' . base64_encode("\x89PNG\r\n\x1a\n" . str_repeat('a', RentalFiles::MAX_SIGNATURE_BYTES))))->toBeNull();
});
