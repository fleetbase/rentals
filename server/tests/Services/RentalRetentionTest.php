<?php

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\Models\File;
use Fleetbase\Models\Setting;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalRenterProfile;
use Fleetbase\Rentals\Services\RentalRetention;
use Fleetbase\Rentals\Support\RentalSettings;
use Fleetbase\Rentals\Tests\Support\HandoverFixtures;
use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

function retained(array $attributes = []): Rental
{
    static $count = 0;
    $count++;

    return Rental::create(array_merge([
        'company_uuid'        => TestDatabase::COMPANY,
        'number'              => sprintf('RN-%05d', $count),
        'status'              => Rental::STATUS_CLOSED,
        'customer_uuid'       => test()->contact,
        'customer_type'       => Contact::class,
        'renter_profile_uuid' => test()->profile->uuid,
        'vehicle_uuid'        => TestDatabase::vehicle(),
        'pickup_at'           => '2027-01-01T09:00:00Z',
        'return_due_at'       => '2027-01-03T09:00:00Z',
        'closed_at'           => '2027-01-03T10:00:00Z',
        'currency'            => 'USD',
    ], $attributes));
}

function scanFor(RentalRenterProfile $profile): File
{
    Storage::disk('files')->put('rentals/renter-documents/scan.png', 'scan');

    return File::create([
        'company_uuid'      => $profile->company_uuid,
        'subject_uuid'      => $profile->uuid,
        'subject_type'      => RentalRenterProfile::class,
        'disk'              => 'files',
        'path'              => 'rentals/renter-documents/scan.png',
        'original_filename' => 'licence.png',
        'type'              => RentalRenterProfile::DOCUMENT_TYPE,
    ]);
}

beforeEach(function () {
    TestDatabase::boot();
    TestDatabase::company();
    HandoverFixtures::storage($this);
    Carbon::setTestNow('2027-01-03T10:00:00Z');
    Setting::configure('company.' . TestDatabase::COMPANY . '.' . RentalSettings::KEY, ['retention_days' => 30]);

    $this->contact = TestDatabase::contact(['name' => 'Grace Hopper']);
    $this->profile = RentalRenterProfile::create([
        'company_uuid'       => TestDatabase::COMPANY,
        'contact_uuid'       => $this->contact,
        'licence_number'     => 'S1234567',
        'licence_expires_at' => '2030-01-01',
        'date_of_birth'      => '1990-01-01',
        'id_document_type'   => 'passport',
        'id_number'          => 'E1234567X',
        'verified_at'        => '2027-01-01T09:00:00Z',
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
    HandoverFixtures::cleanUp($this);
});

test('a rental ending marks its renter to be purged after the retention period, and a later one moves it on', function () {
    $retention = app(RentalRetention::class);

    $retention->schedule(retained(), Carbon::parse('2027-01-03T10:00:00Z'));
    expect($this->profile->fresh()->purge_after->toIso8601ZuluString())->toBe('2027-02-02T10:00:00Z');

    $retention->schedule(retained(), Carbon::parse('2027-01-20T10:00:00Z'));
    expect($this->profile->fresh()->purge_after->toIso8601ZuluString())->toBe('2027-02-19T10:00:00Z');

    $retention->schedule(retained(), Carbon::parse('2027-01-05T10:00:00Z'));
    expect($this->profile->fresh()->purge_after->toIso8601ZuluString())->toBe('2027-02-19T10:00:00Z', 'an earlier end never brings the date forward');

    $retention->schedule(retained(['renter_profile_uuid' => null]));
    expect(RentalRenterProfile::query()->count())->toBe(1);
});

test('with the retention at zero the purge removes the scan and the identity details at once', function () {
    Setting::configure('company.' . TestDatabase::COMPANY . '.' . RentalSettings::KEY, ['retention_days' => 0]);
    $file = scanFor($this->profile);
    app(RentalRetention::class)->schedule(retained());

    $result = app(RentalRetention::class)->purge();

    $profile = RentalRenterProfile::query()->first();
    expect($result)->toBe(['profiles' => 1, 'documents' => 1, 'failed' => 0])
        ->and(Storage::disk('files')->exists($file->path))->toBeFalse()
        ->and(File::withTrashed()->where('uuid', $file->uuid)->exists())->toBeFalse()
        ->and($profile->only(RentalRetention::PURGED_FIELDS))->each->toBeNull()
        ->and($profile->getRawOriginal('id_number'))->toBeNull()
        ->and($profile->purge_after)->toBeNull()
        ->and($profile->meta['purged_at'])->toBe('2027-01-03T10:00:00Z')
        ->and($profile->contact_uuid)->toBe($this->contact, 'the profile and its contact stay')
        ->and(Rental::query()->count())->toBe(1, 'the rentals stay');

    expect(Capsule::table('activity')->where('event', 'purged')->get()->map(fn ($row) => [$row->subject_id, $row->company_id])->all())
        ->toBe([[$profile->uuid, TestDatabase::COMPANY]]);

    expect(app(RentalRetention::class)->purge())->toBe(['profiles' => 0, 'documents' => 0, 'failed' => 0], 'nothing twice');
});

test('nothing is purged before its date, or while the renter has a rental running', function () {
    scanFor($this->profile);
    $this->profile->update(['purge_after' => '2027-01-10T00:00:00Z']);

    expect(app(RentalRetention::class)->purge())->toMatchArray(['profiles' => 0]);

    Carbon::setTestNow('2027-01-11T00:00:00Z');
    $running = retained(['status' => Rental::STATUS_RESERVED, 'closed_at' => null]);
    expect(app(RentalRetention::class)->purge())->toMatchArray(['profiles' => 0])
        ->and($this->profile->fresh()->licence_number)->toBe('S1234567');

    $running->update(['status' => Rental::STATUS_CANCELLED]);
    expect(app(RentalRetention::class)->purge())->toBe(['profiles' => 1, 'documents' => 1, 'failed' => 0]);
});

test('the purge command reports what it removed', function () {
    $this->profile->update(['purge_after' => '2027-01-01T00:00:00Z']);

    $command = app(Fleetbase\Rentals\Console\Commands\PurgeRenterDocuments::class);
    $output  = new Symfony\Component\Console\Output\BufferedOutput();
    $command->setLaravel(app());
    $status = $command->run(new Symfony\Component\Console\Input\ArrayInput([]), $output);

    expect($status)->toBe(0)
        ->and($output->fetch())->toContain('Purged 1 renter profile(s) and 0 document(s); 0 failed.');
});

test('cancelling a rental starts the retention period for its renter', function () {
    $quote = retained(['status' => Rental::STATUS_QUOTE, 'closed_at' => null]);

    app(Fleetbase\Rentals\Services\RentalLifecycle::class)->cancel($quote, 'Changed plans');

    expect($this->profile->fresh()->purge_after->toIso8601ZuluString())->toBe('2027-02-02T10:00:00Z');
});
