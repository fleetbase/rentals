<?php

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\Rentals\Contracts\InvoiceRaiser;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalBooking;
use Fleetbase\Rentals\Models\RentalCharge;
use Fleetbase\Rentals\Models\RentalDamage;
use Fleetbase\Rentals\Models\RentalHandover;
use Fleetbase\Rentals\Models\RentalRenterProfile;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Services\RentalAnalytics;
use Fleetbase\Rentals\Support\Reporting\RentalsReportSchema;
use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Fleetbase\Support\Reporting\ReportSchemaRegistry;
use Illuminate\Container\Container;
use Illuminate\Support\Carbon;

function analytics(): RentalAnalytics
{
    return app(RentalAnalytics::class);
}

/** A rental that went out and (unless $returned is null) came back. */
function hire(array $attributes = []): Rental
{
    static $count = 0;
    $count++;

    return Rental::create(array_merge([
        'company_uuid'  => TestDatabase::COMPANY,
        'number'        => sprintf('RN-%05d', $count),
        'status'        => Rental::STATUS_CLOSED,
        'customer_uuid' => test()->customer,
        'customer_type' => Contact::class,
        'vehicle_uuid'  => test()->corolla,
        'pickup_at'     => '2027-02-27T12:00:00Z',
        'picked_up_at'  => '2027-02-27T12:00:00Z',
        'return_due_at' => '2027-03-02T12:00:00Z',
        'returned_at'   => '2027-03-02T12:00:00Z',
        'currency'      => 'USD',
    ], $attributes));
}

function charge(Rental $rental, string $type, int $amount, array $attributes = []): RentalCharge
{
    return RentalCharge::create(array_merge([
        'company_uuid' => TestDatabase::COMPANY,
        'rental_uuid'  => $rental->uuid,
        'type'         => $type,
        'description'  => ucfirst($type),
        'quantity'     => 1,
        'unit_price'   => $amount,
        'tax_rate'     => 10,
        'amount'       => $amount,
        'source'       => $type === 'base' ? 'system' : 'manual',
    ], $attributes));
}

function march(): array
{
    return [Carbon::parse('2027-03-01T00:00:00Z'), Carbon::parse('2027-04-01T00:00:00Z')];
}

beforeEach(function () {
    TestDatabase::boot();
    TestDatabase::company();
    Carbon::setTestNow('2027-04-10T00:00:00Z');
    app()->instance(InvoiceRaiser::class, app(Fleetbase\Rentals\Invoicing\StatementOnly::class));
    Container::getInstance()->forgetInstance(RentalAnalytics::class);

    $this->corolla  = TestDatabase::vehicle(['name' => 'Corolla', 'plate_number' => 'SGX 1']);
    $this->civic    = TestDatabase::vehicle(['name' => 'Civic', 'plate_number' => 'SGX 2']);
    $this->idle     = TestDatabase::vehicle(['name' => 'Yaris', 'plate_number' => 'SGX 3']);
    foreach ([[$this->corolla, 'Compact'], [$this->civic, 'Compact'], [$this->idle, 'Economy']] as [$vehicle, $class]) {
        RentalVehicle::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => $vehicle, 'class' => $class, 'active' => true]);
    }
    $this->customer = TestDatabase::contact(['name' => 'Grace Hopper', 'phone' => '+6591234567']);
});

afterEach(function () {
    Carbon::setTestNow();
    Container::getInstance()->forgetInstance(InvoiceRaiser::class);
});

// Utilisation

test('utilisation counts rented days over available days across a month boundary, with blocks excluded', function () {
    // 27 Feb 12:00 to 2 Mar 12:00: 1.5 of its days fall in March.
    hire();
    // 10 to 20 March on the Civic, which is also blocked 1 to 4 March for service.
    hire(['vehicle_uuid' => $this->civic, 'pickup_at' => '2027-03-10T00:00:00Z', 'picked_up_at' => '2027-03-10T00:00:00Z', 'returned_at' => '2027-03-20T00:00:00Z']);
    RentalBooking::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => $this->civic, 'kind' => 'block', 'status' => 'held', 'starts_at' => '2027-02-28T00:00:00Z', 'ends_at' => '2027-03-04T00:00:00Z']);
    // A released block is not counted.
    RentalBooking::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => $this->corolla, 'kind' => 'block', 'status' => 'released', 'starts_at' => '2027-03-10T00:00:00Z', 'ends_at' => '2027-03-12T00:00:00Z']);

    [$from, $to]           = march();
    [$byVehicle, $byClass] = analytics()->report('utilisation', TestDatabase::COMPANY, $from, $to)['tables'];
    $rows                  = collect($byVehicle['rows'])->keyBy('vehicle');

    expect($rows['Corolla'])->toMatchArray(['rented_days' => 1.5, 'blocked_days' => 0.0, 'available_days' => 31.0, 'utilisation' => 4.8])
        ->and($rows['Civic'])->toMatchArray(['rented_days' => 10.0, 'blocked_days' => 3.0, 'available_days' => 28.0, 'utilisation' => 35.7])
        ->and($rows['Yaris'])->toMatchArray(['rentals' => 0, 'rented_days' => 0.0, 'utilisation' => 0.0])
        ->and($byVehicle['rows'][0]['vehicle'])->toBe('Civic', 'busiest first')
        ->and($byVehicle['totals'])->toMatchArray(['rented_days' => 11.5, 'available_days' => 90.0, 'utilisation' => 12.8]);

    expect(collect($byClass['rows'])->keyBy('class')->all())->toMatchArray([
        'Compact' => ['class' => 'Compact', 'vehicles' => 2, 'idle' => 0, 'rented_days' => 11.5, 'available_days' => 59.0, 'utilisation' => 19.5],
        'Economy' => ['class' => 'Economy', 'vehicles' => 1, 'idle' => 1, 'rented_days' => 0.0, 'available_days' => 31.0, 'utilisation' => 0.0],
    ]);
});

test('a vehicle still out counts until now, or its return time when that is later', function () {
    Carbon::setTestNow('2027-03-05T00:00:00Z');
    hire(['status' => Rental::STATUS_ACTIVE, 'picked_up_at' => '2027-03-01T00:00:00Z', 'return_due_at' => '2027-03-08T00:00:00Z', 'returned_at' => null]);
    hire(['vehicle_uuid' => $this->civic, 'status' => Rental::STATUS_ACTIVE, 'picked_up_at' => '2027-03-01T00:00:00Z', 'return_due_at' => '2027-03-03T00:00:00Z', 'returned_at' => null]);
    // Quotes and reservations have not been out.
    hire(['vehicle_uuid' => $this->idle, 'status' => Rental::STATUS_RESERVED, 'picked_up_at' => null, 'returned_at' => null, 'pickup_at' => '2027-03-02T00:00:00Z']);

    $rows = collect(analytics()->report('utilisation', TestDatabase::COMPANY, ...march())['tables'][0]['rows'])->keyBy('vehicle');

    expect($rows['Corolla']['rented_days'])->toBe(7.0)
        ->and($rows['Civic']['rented_days'])->toBe(4.0, 'overdue: counted until now')
        ->and($rows['Yaris']['rented_days'])->toBe(0.0);
});

test('filters narrow the report to a class, a vehicle or a customer', function () {
    hire();
    hire(['vehicle_uuid' => $this->civic, 'customer_uuid' => TestDatabase::contact(['name' => 'Other'])]);
    [$from, $to] = march();

    $byClass    = analytics()->report('utilisation', TestDatabase::COMPANY, $from, $to, ['class' => 'Economy'])['tables'][0]['rows'];
    $byVehicle  = analytics()->report('utilisation', TestDatabase::COMPANY, $from, $to, ['vehicle' => $this->civic])['tables'][0]['rows'];
    $byCustomer = collect(analytics()->report('utilisation', TestDatabase::COMPANY, $from, $to, ['customer' => $this->customer])['tables'][0]['rows'])->keyBy('vehicle');

    expect(array_column($byClass, 'vehicle'))->toBe(['Yaris'])
        ->and(array_column($byVehicle, 'vehicle'))->toBe(['Civic'])
        ->and($byCustomer['Corolla']['rentals'])->toBe(1)
        ->and($byCustomer['Civic']['rentals'])->toBe(0);
});

// Revenue

test('revenue totals equal the sum of the billable charges on rentals closed in the period', function () {
    $one = hire(['closed_at' => '2027-03-03T00:00:00Z']);
    charge($one, 'base', 15000);
    charge($one, 'fuel', 2000);
    charge($one, 'cleaning', 3000, ['waived_at' => '2027-03-03T00:00:00Z']);
    $two = hire(['vehicle_uuid' => $this->civic, 'closed_at' => '2027-03-20T00:00:00Z']);
    charge($two, 'base', 10000);
    charge($two, 'discount', -1000, ['unit_price' => -1000]);
    // Closed outside the period, and not closed at all.
    charge(hire(['closed_at' => '2027-02-20T00:00:00Z']), 'base', 99999);
    charge(hire(['status' => Rental::STATUS_RETURNED, 'closed_at' => null]), 'base', 88888);

    [$from, $to] = march();
    $table       = analytics()->report('revenue', TestDatabase::COMPANY, $from, $to)['tables'][0];
    $rows        = collect($table['rows'])->keyBy('group');

    $billable = RentalCharge::query()->whereIn('rental_uuid', [$one->uuid, $two->uuid])->whereNull('waived_at')->get();
    expect($table['id'])->toBe('by-type')
        ->and($rows['base'])->toMatchArray(['rentals' => 2, 'lines' => 2, 'net' => 25000, 'tax' => 2500, 'gross' => 27500])
        ->and($rows['discount'])->toMatchArray(['net' => -1000, 'gross' => -1100])
        ->and($rows->has('cleaning'))->toBeFalse('a waived line is not revenue')
        ->and($table['totals'])->toMatchArray(['currency' => 'USD', 'net' => (int) $billable->sum('amount'), 'gross' => $billable->sum(fn ($c) => $c->gross())])
        ->and($table['totals']['gross'])->toBe(28600);

    $byVehicle = collect(analytics()->report('revenue', TestDatabase::COMPANY, $from, $to, ['group' => 'vehicle'])['tables'][0]['rows'])->keyBy('group');
    expect($byVehicle['Corolla']['gross'])->toBe(18700)->and($byVehicle['Civic']['gross'])->toBe(9900);

    $byClass = analytics()->report('revenue', TestDatabase::COMPANY, $from, $to, ['group' => 'class'])['tables'][0]['rows'];
    expect($byClass)->toHaveCount(1)->and($byClass[0])->toMatchArray(['group' => 'Compact', 'rentals' => 2, 'gross' => 28600]);
});

// Hire register, damage, overdue and deposits

test('the hire register lists who had each vehicle with both odometer readings', function () {
    $profile = RentalRenterProfile::create(['company_uuid' => TestDatabase::COMPANY, 'contact_uuid' => $this->customer, 'licence_number' => 'S1234567']);
    $rental  = hire(['renter_profile_uuid' => $profile->uuid]);
    RentalHandover::create(['company_uuid' => TestDatabase::COMPANY, 'rental_uuid' => $rental->uuid, 'kind' => 'check_out', 'odometer' => 12000, 'performed_at' => '2027-02-27T12:00:00Z']);
    RentalHandover::create(['company_uuid' => TestDatabase::COMPANY, 'rental_uuid' => $rental->uuid, 'kind' => 'check_in', 'odometer' => 12450, 'performed_at' => '2027-03-02T12:00:00Z']);
    hire(['picked_up_at' => '2027-01-01T00:00:00Z', 'returned_at' => '2027-01-05T00:00:00Z']);

    $rows = analytics()->report('hire-register', TestDatabase::COMPANY, ...march())['tables'][0]['rows'];

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'number'       => $rental->number,
            'vehicle'      => 'Corolla',
            'plate'        => 'SGX 1',
            'customer'     => 'Grace Hopper',
            'renter'       => 'Grace Hopper',
            'licence'      => 'S1234567',
            'picked_up_at' => '2027-02-27T12:00:00Z',
            'returned_at'  => '2027-03-02T12:00:00Z',
            'odometer_out' => 12000,
            'odometer_in'  => 12450,
        ]);
});

test('damage and extra charges list the damage recorded and every charge but the rental itself', function () {
    $rental = hire();
    Carbon::setTestNow('2027-03-02T12:00:00Z');
    RentalDamage::create(['company_uuid' => TestDatabase::COMPANY, 'rental_uuid' => $rental->uuid, 'vehicle_uuid' => $this->corolla, 'area' => 'Rear bumper', 'severity' => 'minor', 'estimated_cost' => 12000, 'chargeable' => true]);
    Carbon::setTestNow('2027-03-05T00:00:00Z');
    RentalDamage::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => $this->civic, 'area' => 'Door', 'severity' => 'major']);
    Carbon::setTestNow('2027-03-02T12:00:00Z');
    charge($rental, 'base', 15000);
    charge($rental, 'damage', 12000);
    charge($rental, 'toll', 500, ['waived_at' => '2027-03-02T12:00:00Z']);
    Carbon::setTestNow('2027-04-10T00:00:00Z');

    [$damage, $charges] = analytics()->report('damage-and-charges', TestDatabase::COMPANY, ...march())['tables'];

    expect(array_column($damage['rows'], 'area'))->toBe(['Rear bumper', 'Door'])
        ->and($damage['rows'][0])->toMatchArray(['number' => $rental->number, 'customer' => 'Grace Hopper', 'estimated_cost' => 12000, 'chargeable' => true])
        ->and(array_column($charges['rows'], 'type'))->toBe(['damage', 'toll'])
        ->and($charges['totals'])->toMatchArray(['amount' => 13200], 'a waived line is not in the total');

    $forCustomer = analytics()->report('damage-and-charges', TestDatabase::COMPANY, ...[...march(), ['customer' => $this->customer]])['tables'][0]['rows'];
    expect(array_column($forCustomer, 'area'))->toBe(['Rear bumper'], 'damage outside a rental has no customer');
});

test('overdue returns and deposits held are the position now', function () {
    $late = hire(['status' => Rental::STATUS_ACTIVE, 'return_due_at' => '2027-04-09T18:00:00Z', 'returned_at' => null]);
    hire(['status' => Rental::STATUS_ACTIVE, 'return_due_at' => '2027-04-12T00:00:00Z', 'returned_at' => null]);
    $held = hire(['deposit_amount' => 20000, 'deposit_applied' => 5000, 'deposit_status' => Rental::DEPOSIT_HELD, 'deposit_refund_due_at' => '2027-04-01T00:00:00Z']);
    hire(['deposit_amount' => 20000, 'deposit_status' => Rental::DEPOSIT_REFUNDED]);

    [$overdue, $deposits] = analytics()->report('overdue-and-deposits', TestDatabase::COMPANY, ...march())['tables'];

    expect($overdue['rows'])->toHaveCount(1)
        ->and($overdue['rows'][0])->toMatchArray(['number' => $late->number, 'hours_late' => 6.0, 'phone' => '+6591234567'])
        ->and($deposits['rows'])->toHaveCount(1)
        ->and($deposits['rows'][0])->toMatchArray(['number' => $held->number, 'held' => 15000, 'refund_late' => true])
        ->and($deposits['totals'])->toMatchArray(['currency' => 'USD', 'held' => 15000]);
});

// Dashboard, vehicle tab, scoping

test('the dashboard figures for a period', function () {
    Carbon::setTestNow('2027-03-20T10:00:00Z');
    $one = hire(['closed_at' => '2027-03-03T00:00:00Z', 'picked_up_at' => '2027-03-01T00:00:00Z', 'returned_at' => '2027-03-03T00:00:00Z']);
    charge($one, 'base', 10000);
    hire(['vehicle_uuid' => $this->civic, 'status' => Rental::STATUS_ACTIVE, 'picked_up_at' => '2027-03-18T00:00:00Z', 'return_due_at' => '2027-03-20T15:00:00Z', 'returned_at' => null]);
    hire(['vehicle_uuid' => $this->idle, 'status' => Rental::STATUS_ACTIVE, 'picked_up_at' => '2027-03-10T00:00:00Z', 'return_due_at' => '2027-03-19T00:00:00Z', 'returned_at' => null]);
    hire(['status' => Rental::STATUS_CLOSED, 'picked_up_at' => '2027-03-04T00:00:00Z', 'returned_at' => '2027-03-08T00:00:00Z', 'deposit_amount' => 5000, 'deposit_status' => Rental::DEPOSIT_HELD, 'deposit_refund_due_at' => '2027-03-15T00:00:00Z']);

    $metrics = analytics()->metrics(TestDatabase::COMPANY, Carbon::parse('2027-03-01T00:00:00Z'), Carbon::parse('2027-03-21T00:00:00Z'), [], Carbon::parse('2027-03-20T23:59:59Z'));

    expect($metrics)->toMatchArray([
        'vehicles'     => 3,
        'idle'         => 0,
        'out'          => 2,
        'returns_due'  => 1,
        'overdue'      => 1,
        'started'      => 4,
        'average_days' => 3.0,
        'revenue'      => [['currency' => 'USD', 'amount' => 11000]],
        'deposits'     => ['held' => 1, 'refund_due' => 1, 'amounts' => [['currency' => 'USD', 'amount' => 5000]]],
    ])->and($metrics['utilisation'])->toBeGreaterThan(0.0);
});

test('a vehicle tab shows the rental now, the next one and the latest', function () {
    Carbon::setTestNow('2027-03-20T10:00:00Z');
    $old  = hire(['picked_up_at' => '2027-03-01T00:00:00Z', 'returned_at' => '2027-03-04T00:00:00Z', 'pickup_at' => '2027-03-01T00:00:00Z']);
    $now  = hire(['status' => Rental::STATUS_ACTIVE, 'pickup_at' => '2027-03-18T00:00:00Z', 'picked_up_at' => '2027-03-18T00:00:00Z', 'return_due_at' => '2027-03-22T00:00:00Z', 'returned_at' => null]);
    $next = hire(['status' => Rental::STATUS_RESERVED, 'pickup_at' => '2027-03-25T00:00:00Z', 'picked_up_at' => null, 'returned_at' => null, 'return_due_at' => '2027-03-27T00:00:00Z']);
    hire(['status' => Rental::STATUS_QUOTE, 'pickup_at' => '2027-04-01T00:00:00Z', 'picked_up_at' => null, 'returned_at' => null]);

    $summary = analytics()->vehicleSummary(TestDatabase::COMPANY, $this->corolla);

    expect($summary['rentable'])->toMatchArray(['class' => 'Compact', 'active' => true])
        ->and($summary['current']['number'])->toBe($now->number)
        ->and($summary['next']['number'])->toBe($next->number)
        ->and(array_column($summary['recent'], 'number'))->toBe([$next->number, $now->number, $old->number])
        ->and($summary['count'])->toBe(2)
        ->and($summary['utilisation'])->toMatchArray(['days' => 30, 'rented_days' => 5.4]);

    expect(analytics()->vehicleSummary(TestDatabase::COMPANY, TestDatabase::vehicle()))->toMatchArray(['rentable' => null, 'current' => null, 'recent' => [], 'utilisation' => null]);
});

test('every report and the dashboard read only the company asked for', function () {
    $other = 'company-other';
    RentalVehicle::create(['company_uuid' => $other, 'vehicle_uuid' => $this->corolla, 'class' => 'Compact', 'active' => true]);
    $theirs = hire(['company_uuid' => $other, 'closed_at' => '2027-03-03T00:00:00Z', 'status' => Rental::STATUS_ACTIVE, 'return_due_at' => '2027-04-01T00:00:00Z', 'returned_at' => null, 'deposit_amount' => 100, 'deposit_status' => Rental::DEPOSIT_HELD]);
    charge($theirs, 'base', 5000, ['company_uuid' => $other]);
    Carbon::setTestNow('2027-03-02T00:00:00Z');
    RentalDamage::create(['company_uuid' => $other, 'rental_uuid' => $theirs->uuid, 'vehicle_uuid' => $this->corolla, 'area' => 'Roof']);
    Carbon::setTestNow('2027-04-10T00:00:00Z');

    [$from, $to] = march();
    foreach (RentalAnalytics::REPORTS as $report) {
        foreach (analytics()->report($report, TestDatabase::COMPANY, $from, $to)['tables'] as $table) {
            $numbers = array_filter(array_column($table['rows'], 'number'));
            expect($numbers)->not->toContain($theirs->number, "{$report} {$table['id']}");
            if ($report === 'utilisation') {
                expect(array_sum(array_column($table['rows'], 'rented_days')))->toBe(0.0);
            }
        }
    }

    expect(analytics()->metrics(TestDatabase::COMPANY, $from, $to))->toMatchArray(['out' => 0, 'overdue' => 0, 'revenue' => [], 'deposits' => ['held' => 0, 'refund_due' => 0, 'amounts' => []]])
        ->and(analytics()->vehicleSummary(TestDatabase::COMPANY, $this->corolla)['current'])->toBeNull();
});

test('an unknown report is refused', function () {
    analytics()->report('salaries', TestDatabase::COMPANY, ...march());
})->throws(InvalidArgumentException::class);

test('the rental tables are offered to the report builder under rentals only', function () {
    $registry = new ReportSchemaRegistry();
    (new RentalsReportSchema())->registerReportSchema($registry);

    $names = fn (string $extension) => array_map(fn ($table) => is_array($table) ? $table['name'] : $table->getName(), $registry->getAvailableTables($extension));

    expect($names('rentals'))->toEqualCanonicalizing(['rentals', 'rental_bookings', 'rental_charges', 'rental_damages', 'rental_handovers'])
        ->and($names('fleet-ops'))->toBe([])
        ->and($registry->getTable('rentals')->getExtension())->toBe('rentals')
        ->and(collect($registry->getTable('rentals')->getRelationships())->map->getName()->all())->toContain('vehicle', 'customer');
});
