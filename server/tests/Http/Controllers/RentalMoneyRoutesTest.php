<?php

use Fleetbase\Rentals\Contracts\InvoiceRaiser;
use Fleetbase\Rentals\Http\Controllers\Internal\v1\RentalController;
use Fleetbase\Rentals\Invoicing\StatementOnly;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalCharge;
use Fleetbase\Rentals\Models\RentalRatePlan;
use Fleetbase\Rentals\Models\RentalRenterProfile;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Services\RentalClosing;
use Fleetbase\Rentals\Services\RentalFiles;
use Fleetbase\Rentals\Services\RentalHandovers;
use Fleetbase\Rentals\Services\RentalLifecycle;
use Fleetbase\Rentals\Support\Permissions;
use Fleetbase\Rentals\Tests\Support\HandoverFixtures;
use Fleetbase\Rentals\Tests\Support\LedgerStandIns;
use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/** Lets a test refuse every permission, and see which were asked for. */
class RefusingMoneyPermissions extends Permissions
{
    public array $asked = [];

    public function allows(string $permission): bool
    {
        $this->asked[] = $permission;

        return false;
    }
}

function moneyCall(string $method, string $action, string $uri, array $input = [], array $parameters = []): array
{
    $request    = TestDatabase::request($method, 'rentals/int/v1/' . $uri, $input, $parameters, RentalController::class . '@' . $action);
    $controller = new RentalController();
    $response   = match ($action) {
        'updateCharge', 'deleteCharge', 'waiveCharge' => $controller->{$action}($request, $parameters['id'], $parameters['charge']),
        'statement'                                   => $controller->statement($request, $parameters['id'], app(RentalFiles::class)),
        default                                       => $controller->{$action}($request, $parameters['id']),
    };

    if ($response instanceof JsonResponse) {
        return [$response->getStatusCode(), $response->getData(true)];
    }

    return [200, $response->toResponse($request)->getData(true)];
}

beforeEach(function () {
    TestDatabase::boot();
    TestDatabase::company();
    TestDatabase::user();
    HandoverFixtures::storage($this);
    Carbon::setTestNow('2027-05-01T08:00:00Z');
    app()->instance(InvoiceRaiser::class, LedgerStandIns::boot());
    Container::getInstance()->forgetInstance(RentalClosing::class);

    $plan          = RentalRatePlan::create(['company_uuid' => TestDatabase::COMPANY, 'name' => 'Compact', 'currency' => 'USD', 'daily_rate' => 5000, 'deposit_amount' => 20000, 'tax_rate' => 10]);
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
    $this->id = $this->rental->uuid;
});

afterEach(function () {
    Carbon::setTestNow();
    Container::getInstance()->forgetInstance(Permissions::class);
    Container::getInstance()->forgetInstance(InvoiceRaiser::class);
    HandoverFixtures::cleanUp($this);
});

test('a deposit is received, the rental goes out and back, a line is added and waived, and it closes', function () {
    $id = $this->id;

    [$status, $body] = moneyCall('POST', 'receiveDeposit', "rentals/{$id}/deposit/receive", ['method' => 'card'], ['id' => $id]);
    expect($status)->toBe(200)
        ->and($body['rental'])->toMatchArray(['deposit_status' => 'held', 'deposit_method' => 'card', 'deposit_held' => 20000]);

    [$status, $body] = moneyCall('POST', 'addCharge', "rentals/{$id}/charges", ['type' => 'extra', 'description' => 'GPS', 'quantity' => 2, 'unit_price' => 500], ['id' => $id]);
    $gps             = collect($body['rental']['charges'])->firstWhere('description', 'GPS');
    expect($status)->toBe(200)
        ->and($gps)->toMatchArray(['amount' => 1000, 'tax' => 100, 'editable' => true])
        ->and($body['rental']['charges_total'])->toBe(11000 + 1100);

    [$status, $body] = moneyCall('PUT', 'updateCharge', "rentals/{$id}/charges/{$gps['uuid']}", ['quantity' => 3, 'description' => null], ['id' => $id, 'charge' => $gps['uuid']]);
    expect($status)->toBe(200)
        ->and(collect($body['rental']['charges'])->firstWhere('uuid', $gps['uuid']))->toMatchArray(['amount' => 1500, 'description' => 'GPS']);

    [$status, $body] = moneyCall('POST', 'waiveCharge', "rentals/{$id}/charges/{$gps['uuid']}/waive", ['reason' => 'Goodwill'], ['id' => $id, 'charge' => $gps['uuid']]);
    expect($status)->toBe(200)
        ->and(collect($body['rental']['charges'])->firstWhere('uuid', $gps['uuid'])['waived'])->toBeTrue()
        ->and($body['rental']['charges_total'])->toBe(11000);

    [$status, $body] = moneyCall('POST', 'addCharge', "rentals/{$id}/charges", ['type' => 'toll', 'unit_price' => 300], ['id' => $id]);
    $toll            = collect($body['rental']['charges'])->firstWhere('type', 'toll');
    [$status, $body] = moneyCall('DELETE', 'deleteCharge', "rentals/{$id}/charges/{$toll['uuid']}", [], ['id' => $id, 'charge' => $toll['uuid']]);
    expect($status)->toBe(200)
        ->and(collect($body['rental']['charges'])->firstWhere('type', 'toll'))->toBeNull();

    Carbon::setTestNow('2027-05-01T09:00:00Z');
    $rental = app(RentalHandovers::class)->checkOut($this->rental->fresh(), HandoverFixtures::checkOutInput());

    [$status, $body] = moneyCall('POST', 'extend', "rentals/{$id}/extend", ['return_due_at' => '2027-05-04T09:00:00Z'], ['id' => $id]);
    expect($status)->toBe(200)
        ->and($body['rental']['return_due_at'])->toBe('2027-05-04T09:00:00Z')
        ->and($body['rental']['extensions'])->toHaveCount(1);

    app(RentalHandovers::class)->checkIn($rental->fresh(), ['odometer' => 12100, 'fuel_eighths' => 8]);

    [$status, $body] = moneyCall('POST', 'close', "rentals/{$id}/close", ['deposit' => 'apply'], ['id' => $id]);
    expect($status)->toBe(200)
        ->and($body['rental'])->toMatchArray(['status' => 'closed', 'billing' => 'ledger', 'total' => 16500, 'deposit_applied' => 16500, 'deposit_held' => 3500])
        ->and($body['rental']['invoices'][0])->toMatchArray(['status' => 'paid', 'total' => 16500])
        ->and($body['rental']['paid_at'])->not->toBeNull()
        ->and(RentalRenterProfile::query()->first()->purge_after?->toIso8601ZuluString())->toBe(Carbon::now()->addDays(365)->toIso8601ZuluString(), 'the renter is kept for the retention period from closing');

    [$status, $body] = moneyCall('POST', 'refundDeposit', "rentals/{$id}/deposit/refund", [], ['id' => $id]);
    expect($status)->toBe(200)
        ->and($body['rental'])->toMatchArray(['deposit_status' => 'refunded', 'deposit_refunded' => 3500, 'deposit_held' => 0]);
});

test('an invoice up front is raised through its route', function () {
    [$status, $body] = moneyCall('POST', 'invoice', "rentals/{$this->id}/invoice", [], ['id' => $this->id]);
    expect($status)->toBe(200)
        ->and($body['rental']['invoices'])->toHaveCount(1)
        ->and($body['rental']['unbilled_total'])->toBe(0);

    [$status, $body] = moneyCall('POST', 'invoice', "rentals/{$this->id}/invoice", [], ['id' => $this->id]);
    expect($status)->toBe(409)
        ->and($body['errors'][0])->toContain('nothing to invoice');
});

test('the money routes check what they are sent', function () {
    $id   = $this->id;
    $base = RentalCharge::query()->where('rental_uuid', $id)->firstOrFail()->uuid;

    expect(moneyCall('POST', 'receiveDeposit', 'x', [], ['id' => $id]))->toBe([400, ['errors' => ['Choose how the deposit was paid.']]])
        ->and(moneyCall('POST', 'receiveDeposit', 'x', ['method' => 'cheque', 'received_at' => '2099-01-01'], ['id' => $id])[1]['errors'])->toBe([
            'Choose how the deposit was paid: cash, card, bank transfer or other.',
            'The deposit cannot have come in later than now.',
        ])
        ->and(moneyCall('POST', 'addCharge', 'x', [], ['id' => $id])[1]['errors'])->toBe(['Choose what the charge is for.', 'Enter the price.'])
        ->and(moneyCall('POST', 'addCharge', 'x', ['type' => 'base', 'unit_price' => -5, 'quantity' => 0, 'tax_rate' => 101], ['id' => $id])[1]['errors'])->toBe([
            'Choose what the charge is for: an extra, damage, cleaning, a fine, a toll or a discount.',
            'The quantity must be more than zero.',
            'Enter the price without a minus sign. Choose Discount to take money off.',
            'The tax rate cannot be more than 100%.',
        ])
        ->and(moneyCall('PUT', 'updateCharge', 'x', ['unit_price' => 'ten'], ['id' => $id, 'charge' => $base])[1]['errors'])->toBe(['Enter the price as an amount.'])
        ->and(moneyCall('POST', 'extend', 'x', [], ['id' => $id])[1]['errors'])->toBe(['Choose the new return time.'])
        ->and(moneyCall('POST', 'close', 'x', ['deposit' => 'keep'], ['id' => $id])[1]['errors'])->toBe(['Choose what happens to the deposit: refund it, put it towards the invoice, or keep holding it.']);
});

test('refused steps answer with a conflict and the reason', function () {
    $id   = $this->id;
    $base = RentalCharge::query()->where('rental_uuid', $id)->firstOrFail()->uuid;

    expect(moneyCall('POST', 'close', 'x', [], ['id' => $id]))->toBe([409, ['errors' => ['A reserved rental cannot be closed.']]])
        ->and(moneyCall('POST', 'extend', 'x', ['return_due_at' => '2027-05-05T09:00:00Z'], ['id' => $id]))->toBe([409, ['errors' => ['A reserved rental cannot be extended.']]])
        ->and(moneyCall('POST', 'refundDeposit', 'x', [], ['id' => $id]))->toBe([409, ['errors' => ['Only a deposit that was received and is still held can be refunded.']]])
        ->and(moneyCall('PUT', 'updateCharge', 'x', ['unit_price' => 1], ['id' => $id, 'charge' => $base]))->toBe([409, ['errors' => ['This line is worked out by the rental itself. Waive it instead of changing it.']]])
        ->and(moneyCall('DELETE', 'deleteCharge', 'x', [], ['id' => $id, 'charge' => $base])[0])->toBe(409)
        ->and(moneyCall('POST', 'waiveCharge', 'x', ['waived' => false], ['id' => $id, 'charge' => $base])[0])->toBe(200);

    app(RentalLifecycle::class)->cancel($this->rental);
    expect(moneyCall('POST', 'waiveCharge', 'x', [], ['id' => $id, 'charge' => $base]))->toBe([409, ['errors' => ['The charges of a cancelled rental cannot change.']]])
        ->and(moneyCall('POST', 'receiveDeposit', 'x', ['method' => 'cash'], ['id' => $id]))->toBe([409, ['errors' => ['A cancelled rental cannot be given a deposit.']]]);
});

test('an unknown rental or charge is a 404', function () {
    foreach (['receiveDeposit', 'refundDeposit', 'addCharge', 'close', 'invoice', 'extend'] as $action) {
        $input = match ($action) {
            'receiveDeposit' => ['method' => 'cash'],
            'addCharge'      => ['type' => 'extra', 'unit_price' => 100],
            'extend'         => ['return_due_at' => '2027-05-05T09:00:00Z'],
            default          => [],
        };
        expect(moneyCall('POST', $action, 'x', $input, ['id' => 'no-such-rental']))->toBe([404, ['errors' => ['Rental not found.']]]);
    }

    expect(moneyCall('POST', 'waiveCharge', 'x', [], ['id' => 'no-such-rental', 'charge' => 'x']))->toBe([404, ['errors' => ['Rental not found.']]])
        ->and(moneyCall('POST', 'waiveCharge', 'x', [], ['id' => $this->id, 'charge' => 'no-such-charge']))->toBe([404, ['errors' => ['Charge not found.']]])
        ->and(moneyCall('GET', 'statement', 'x', [], ['id' => $this->id]))->toBe([404, ['errors' => ['This rental has no statement.']]]);
});

test('each money step asks for its own permission', function () {
    $permissions = new RefusingMoneyPermissions();
    app()->instance(Permissions::class, $permissions);
    $charge = RentalCharge::query()->where('rental_uuid', $this->id)->firstOrFail()->uuid;

    $calls = [
        ['receiveDeposit', [], 'You do not have permission to update rentals.'],
        ['refundDeposit', [], 'You do not have permission to update rentals.'],
        ['addCharge', [], 'You do not have permission to add charges.'],
        ['updateCharge', ['charge' => $charge], 'You do not have permission to change charges.'],
        ['deleteCharge', ['charge' => $charge], 'You do not have permission to remove charges.'],
        ['waiveCharge', ['charge' => $charge], 'You do not have permission to waive charges.'],
        ['statement', [], 'You do not have permission to view rentals.'],
    ];
    foreach ($calls as [$action, $parameters, $message]) {
        expect(moneyCall('POST', $action, 'x', [], array_merge(['id' => $this->id], $parameters)))->toBe([403, ['errors' => [$message]]]);
    }

    expect($permissions->asked)->toBe([
        'rentals update rental',
        'rentals update rental',
        'rentals create rental-charge',
        'rentals update rental-charge',
        'rentals delete rental-charge',
        'rentals waive rental-charge',
        'rentals view rental',
    ]);
});

test('a statement is served through a short-lived link', function () {
    app()->instance(InvoiceRaiser::class, app(StatementOnly::class));
    Container::getInstance()->forgetInstance(RentalClosing::class);
    Carbon::setTestNow('2027-05-01T09:00:00Z');
    $rental = app(RentalHandovers::class)->checkOut($this->rental, HandoverFixtures::checkOutInput());
    app(RentalHandovers::class)->checkIn($rental, ['odometer' => 12100, 'fuel_eighths' => 8]);
    app(RentalClosing::class)->close($rental->fresh());

    [$status, $body] = moneyCall('GET', 'statement', 'x', [], ['id' => $this->id]);
    expect($status)->toBe(200)
        ->and($body['filename'])->toBe('statement-RN-00001.pdf')
        ->and($body['url'])->toContain('/rental-files/')
        ->and(Rental::query()->where('uuid', $this->id)->value('status'))->toBe('closed');
});
