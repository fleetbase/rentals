<?php

use Fleetbase\Models\File;
use Fleetbase\Rentals\Http\Controllers\Internal\v1\RentalController;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalRatePlan;
use Fleetbase\Rentals\Models\RentalRenterProfile;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Services\RentalFiles;
use Fleetbase\Rentals\Services\RentalHandovers;
use Fleetbase\Rentals\Services\RentalLifecycle;
use Fleetbase\Rentals\Support\Permissions;
use Fleetbase\Rentals\Tests\Support\HandoverFixtures;
use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/** Lets a test refuse every rentals step. */
class RefusingPermissions extends Permissions
{
    public array $asked = [];

    public function allows(string $permission): bool
    {
        $this->asked[] = $permission;

        return false;
    }
}

function handoverCall(string $method, string $action, string $uri, array $input = [], array $parameters = [], ?Illuminate\Http\UploadedFile $file = null): array
{
    $request = TestDatabase::request($method, 'rentals/int/v1/' . $uri, $input, $parameters, RentalController::class . '@' . $action);
    if ($file) {
        $request->files->set('file', $file);
    }

    $controller = new RentalController();
    $files      = app(RentalFiles::class);
    $response   = match ($action) {
        'handovers'    => $controller->handovers($request, $parameters['id'], $files),
        'uploadPhoto'  => $controller->uploadPhoto($request, $parameters['id'], $files),
        'deletePhoto'  => $controller->deletePhoto($request, $parameters['id'], $parameters['file'], $files),
        'downloadFile' => $controller->downloadFile($request, $parameters['file']),
        'today'        => $controller->today($request),
        default        => $controller->{$action}($request, $parameters['id']),
    };

    if ($response instanceof JsonResponse) {
        return [$response->getStatusCode(), $response->getData(true)];
    }

    if ($response instanceof Symfony\Component\HttpFoundation\Response) {
        return [$response->getStatusCode(), $response];
    }

    return [200, $response->toResponse($request)->getData(true)];
}

beforeEach(function () {
    TestDatabase::boot();
    TestDatabase::company();
    TestDatabase::user();
    HandoverFixtures::storage($this);
    Carbon::setTestNow('2027-05-01T08:00:00Z');

    $plan          = RentalRatePlan::create(['company_uuid' => TestDatabase::COMPANY, 'name' => 'Compact', 'currency' => 'USD', 'daily_rate' => 5000, 'included_distance_per_day' => 100, 'excess_distance_rate' => 40, 'tax_rate' => 10]);
    $this->vehicle = TestDatabase::vehicle(['name' => 'Corolla', 'plate_number' => 'SGX 1', 'odometer' => 5000]);
    RentalVehicle::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => $this->vehicle, 'rate_plan_uuid' => $plan->uuid]);
    $customer = TestDatabase::contact(['name' => 'Grace Hopper', 'email' => 'grace@example.test']);
    RentalRenterProfile::create(['company_uuid' => TestDatabase::COMPANY, 'contact_uuid' => $customer, 'licence_number' => 'S7654321', 'licence_expires_at' => '2031-01-01']);

    $lifecycle    = app(RentalLifecycle::class);
    $this->rental = $lifecycle->confirm($lifecycle->quote([
        'customer_uuid' => $customer,
        'customer_type' => 'fleet-ops:contact',
        'vehicle_uuid'  => $this->vehicle,
        'pickup_at'     => '2027-05-01T09:00:00Z',
        'return_due_at' => '2027-05-03T09:00:00Z',
    ]));
});

afterEach(function () {
    Carbon::setTestNow();
    Container::getInstance()->forgetInstance(Permissions::class);
    HandoverFixtures::cleanUp($this);
});

test('a photo is uploaded, listed after the check-out, and served through a signed link', function () {
    $id = $this->rental->uuid;

    [$status, $body] = handoverCall('POST', 'uploadPhoto', "rentals/{$id}/photos", [], ['id' => $id], HandoverFixtures::upload('dent.jpg'));
    expect($status)->toBe(200)
        ->and($body['photo']['name'])->toBe('dent.jpg')
        ->and($body['photo']['url'])->toStartWith('https://api.example.test/rentals/int/v1/rental-files/' . $body['photo']['uuid'] . '?expires=');
    $photo = $body['photo']['uuid'];

    [$status, $body] = handoverCall('POST', 'checkOut', "rentals/{$id}/check-out", HandoverFixtures::checkOutInput(['photo_uuids' => [$photo]]), ['id' => $id]);
    expect($status)->toBe(200)
        ->and($body['rental']['status'])->toBe('active')
        ->and($body['rental']['agreement_file_uuid'])->not->toBeNull();

    [$status, $body] = handoverCall('GET', 'handovers', "rentals/{$id}/handovers", [], ['id' => $id]);
    $out             = $body['handovers'][0];
    expect($status)->toBe(200)
        ->and($out)->toMatchArray(['kind' => 'check_out', 'performed_by' => 'Grace Hopper', 'odometer' => 12000, 'fuel_eighths' => 8, 'signer_name' => 'Katherine Johnson', 'notes' => 'Child seat fitted.'])
        ->and($out['photos'][0]['uuid'])->toBe($photo)
        ->and($out['signatures']['customer'])->toContain('/rental-files/')
        ->and($out['signatures']['staff'])->toContain('/rental-files/')
        ->and($out['document_hash'])->toHaveLength(64)
        ->and($out['damages'][0])->toMatchArray(['area' => 'Rear bumper', 'pre_existing' => true])
        ->and($body['agreement']['name'])->toBe('Rental agreement RN-00001.pdf')
        ->and($body['agreement']['url'])->toContain('/rental-files/')
        ->and($body['known_damage'])->toBe([])
        ->and($body['vehicle']['odometer'])->toBe(12000);

    [$status, $response] = handoverCall('GET', 'downloadFile', 'rental-files/' . $photo, [], ['file' => $photo]);
    expect($status)->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');

    [$status, $body] = handoverCall('GET', 'downloadFile', 'rental-files/missing', [], ['file' => 'missing']);
    expect($status)->toBe(404)->and($body['errors'])->toBe(['File not found.']);
});

test('photos are refused when they are not photos, too large, or the rental is not being handed over', function () {
    $id = $this->rental->uuid;

    [$status, $body] = handoverCall('POST', 'uploadPhoto', "rentals/{$id}/photos", [], ['id' => $id], HandoverFixtures::upload('notes.txt', 'text', 'text/plain'));
    expect($status)->toBe(400)->and($body['errors'])->toBe(['Upload a photo: JPG, PNG, WebP or HEIC.']);

    [$status, $body] = handoverCall('POST', 'uploadPhoto', "rentals/{$id}/photos", [], ['id' => $id]);
    expect($status)->toBe(400)->and($body['errors'])->toBe(['Choose a photo to upload.']);

    app(RentalLifecycle::class)->cancel($this->rental);
    [$status, $body] = handoverCall('POST', 'uploadPhoto', "rentals/{$id}/photos", [], ['id' => $id], HandoverFixtures::upload());
    expect($status)->toBe(409)->and($body['errors'])->toBe(['Photos are taken at check-out and check-in.']);
});

test('a waiting photo can be removed; one saved with a handover cannot', function () {
    $id    = $this->rental->uuid;
    $first = HandoverFixtures::photo($this->rental);
    $kept  = HandoverFixtures::photo($this->rental);

    [$status, $body] = handoverCall('DELETE', 'deletePhoto', "rentals/{$id}/photos/{$first->uuid}", [], ['id' => $id, 'file' => $first->uuid]);
    expect($status)->toBe(200)->and($body)->toBe(['deleted' => true])
        ->and(File::query()->where('uuid', $first->uuid)->exists())->toBeFalse();

    app(RentalHandovers::class)->checkOut($this->rental, HandoverFixtures::checkOutInput(['photo_uuids' => [$kept->uuid]]));
    [$status, $body] = handoverCall('DELETE', 'deletePhoto', "rentals/{$id}/photos/{$kept->uuid}", [], ['id' => $id, 'file' => $kept->uuid]);
    expect($status)->toBe(404)->and($body['errors'])->toBe(['Photo not found. Photos saved with a handover are kept.']);
});

test('a handover is validated, refused with a reason, and its check-in priced for review first', function () {
    $id = $this->rental->uuid;

    [$status, $body] = handoverCall('POST', 'checkOut', "rentals/{$id}/check-out", ['fuel_eighths' => 9, 'damages' => [['description' => 'Scratch']]], ['id' => $id]);
    expect($status)->toBe(400)->and($body['errors'])->toBe(['Enter the odometer reading.', 'Choose the fuel level, from empty to full.', 'Say where each damage is, e.g. front bumper.']);

    [$status, $body] = handoverCall('POST', 'checkOut', "rentals/{$id}/check-out", HandoverFixtures::checkOutInput(['licence_checked' => false]), ['id' => $id]);
    expect($status)->toBe(409)->and($body['errors'][0])->toStartWith('Check the renter');

    [$status, $body] = handoverCall('POST', 'checkInPreview', "rentals/{$id}/check-in/preview", ['odometer' => 1, 'fuel_eighths' => 8], ['id' => $id]);
    expect($status)->toBe(409)->and($body['errors'])->toBe(['A reserved rental cannot be checked in.']);

    handoverCall('POST', 'checkOut', "rentals/{$id}/check-out", HandoverFixtures::checkOutInput(), ['id' => $id]);

    [$status, $body] = handoverCall('POST', 'checkInPreview', "rentals/{$id}/check-in/preview", ['odometer' => 12250, 'fuel_eighths' => 8], ['id' => $id]);
    expect($status)->toBe(200)
        ->and($body)->toMatchArray(['subtotal' => 2000, 'tax' => 200, 'currency' => 'USD'])
        ->and($body['lines'][0])->toMatchArray(['type' => 'excess_distance', 'description' => '50 km over the allowance', 'amount' => 2000]);

    [$status, $body] = handoverCall('POST', 'checkInPreview', "rentals/{$id}/check-in/preview", ['fuel_eighths' => 8], ['id' => $id]);
    expect($status)->toBe(400)->and($body['errors'])->toBe(['Enter the odometer reading.']);

    [$status, $body] = handoverCall('POST', 'checkIn', "rentals/{$id}/check-in", ['odometer' => 11000, 'fuel_eighths' => 8], ['id' => $id]);
    expect($status)->toBe(409)->and($body['errors'][0])->toStartWith('The odometer cannot read less');

    [$status, $body] = handoverCall('POST', 'checkIn', "rentals/{$id}/check-in", ['odometer' => 12250, 'fuel_eighths' => 8], ['id' => $id]);
    expect($status)->toBe(200)
        ->and($body['rental']['status'])->toBe('returned')
        ->and(collect($body['rental']['charges'])->pluck('type')->all())->toBe(['base', 'excess_distance']);
});

test('the handover steps check their own permission, which the route guard would name wrongly', function () {
    $permissions = new RefusingPermissions();
    Container::getInstance()->instance(Permissions::class, $permissions);
    $id = $this->rental->uuid;

    foreach (['checkOut' => 'check-out', 'checkIn' => 'check-in', 'checkInPreview' => 'check-in', 'noShow' => 'no-show', 'uploadPhoto' => 'check-out', 'deletePhoto' => 'check-out'] as $action => $words) {
        [$status, $body] = handoverCall('POST', $action, "rentals/{$id}/x", [], ['id' => $id, 'file' => 'x']);
        expect($status)->toBe(403)->and($body['errors'])->toBe(['You do not have permission to ' . str_replace('-', ' ', $words) . ' rentals.']);
    }

    expect($permissions->asked)->toContain('rentals check-out rental', 'rentals check-in rental', 'rentals no-show rental')
        ->and((new ReflectionMethod(RentalController::class, 'checkOut'))->getAttributes(Fleetbase\Attributes\SkipAuthorizationCheck::class))->toHaveCount(1)
        ->and((new ReflectionMethod(RentalController::class, 'handovers'))->getAttributes(Fleetbase\Attributes\SkipAuthorizationCheck::class))->toHaveCount(0);
});

test('an unseeded rentals schema guards nothing, as at the route guard', function () {
    expect((new Permissions())->allows('rentals check-out rental'))->toBeTrue();

    Capsule::table('permissions')->insert(['id' => 'p1', 'name' => 'rentals check-out rental', 'guard_name' => 'sanctum']);
    // Seeded now, and no user in the session: refused.
    session(['user' => null]);
    expect((new Permissions())->allows('rentals check-out rental'))->toBeFalse();
    session(['user' => 'user-rentals-test']);
});

test('every handover route answers 404 for a rental it cannot find', function () {
    foreach (['checkOut' => 'POST', 'checkIn' => 'POST', 'checkInPreview' => 'POST', 'handovers' => 'GET', 'uploadPhoto' => 'POST', 'deletePhoto' => 'DELETE'] as $action => $method) {
        [$status, $body] = handoverCall($method, $action, 'rentals/missing', ['odometer' => 1, 'fuel_eighths' => 1], ['id' => 'missing', 'file' => 'x']);
        expect($status)->toBe(404)->and($body['errors'])->toBe(['Rental not found.']);
    }
});

test('the desk\'s day lists pick-ups, returns due, overdue returns and what is out', function () {
    $lifecycle = app(RentalLifecycle::class);
    $quote     = fn (string $vehicle, string $from, string $to) => $lifecycle->confirm($lifecycle->quote(['customer_uuid' => $this->rental->customer_uuid, 'customer_type' => 'fleet-ops:contact', 'vehicle_uuid' => $vehicle, 'pickup_at' => $from, 'return_due_at' => $to]));
    $fleet     = function (string $name) {
        $vehicle = TestDatabase::vehicle(['name' => $name]);
        RentalVehicle::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => $vehicle, 'rate_plan_uuid' => $this->rental->rate_plan_uuid]);

        return $vehicle;
    };

    $dueToday = $quote($fleet('Yaris'), '2027-04-28T09:00:00Z', '2027-05-01T15:00:00Z');
    $overdue  = $quote($fleet('Prius'), '2027-04-25T09:00:00Z', '2027-04-30T09:00:00Z');
    $later    = $quote($fleet('Camry'), '2027-05-04T09:00:00Z', '2027-05-05T09:00:00Z');
    Carbon::setTestNow('2027-04-26T00:00:00Z');
    foreach ([$dueToday, $overdue] as $rental) {
        Rental::query()->where('uuid', $rental->uuid)->update(['status' => 'active', 'picked_up_at' => now()]);
    }
    Carbon::setTestNow('2027-05-01T08:00:00Z');

    [$status, $body] = handoverCall('GET', 'today', 'rentals/today', ['start' => '2027-04-30T16:00:00Z', 'end' => '2027-05-01T16:00:00Z']);

    expect($status)->toBe(200)
        ->and(collect($body['pickups'])->pluck('number')->all())->toBe([$this->rental->number])
        ->and($body['pickups'][0])->toMatchArray(['vehicle' => 'Corolla', 'plate_number' => 'SGX 1', 'customer' => 'Grace Hopper', 'has_renter' => true, 'licence_warning' => false])
        ->and(collect($body['returns'])->pluck('number')->all())->toBe([$dueToday->number])
        ->and(collect($body['overdue'])->pluck('number')->all())->toBe([$overdue->number])
        ->and($body['out'])->toBe(2)
        ->and($body['returned'])->toBe(0)
        ->and($body['end'])->toBe('2027-05-01T16:00:00Z')
        ->and(collect($body['pickups'])->pluck('number'))->not->toContain($later->number);

    [, $body] = handoverCall('GET', 'today', 'rentals/today', ['start' => 'nonsense']);
    expect($body['end'])->toBe('2027-05-01T23:59:59Z');
});
