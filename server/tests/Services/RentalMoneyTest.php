<?php

use Fleetbase\Rentals\Contracts\InvoiceRaiser;
use Fleetbase\Rentals\Exceptions\BookingRefused;
use Fleetbase\Rentals\Exceptions\RentalRefused;
use Fleetbase\Rentals\Http\Resources\v1\Rental as RentalResource;
use Fleetbase\Rentals\Invoicing\RaisedInvoice;
use Fleetbase\Rentals\Invoicing\StatementOnly;
use Fleetbase\Rentals\Listeners\MarkRentalPaid;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalBooking;
use Fleetbase\Rentals\Models\RentalCharge;
use Fleetbase\Rentals\Models\RentalRatePlan;
use Fleetbase\Rentals\Models\RentalRenterProfile;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Services\BookingService;
use Fleetbase\Rentals\Services\RentalCharges;
use Fleetbase\Rentals\Services\RentalClosing;
use Fleetbase\Rentals\Services\RentalDeposits;
use Fleetbase\Rentals\Services\RentalFiles;
use Fleetbase\Rentals\Services\RentalHandovers;
use Fleetbase\Rentals\Services\RentalLifecycle;
use Fleetbase\Rentals\Support\RentalSettings;
use Fleetbase\Rentals\Tests\Support\HandoverFixtures;
use Fleetbase\Rentals\Tests\Support\LedgerStandIns;
use Fleetbase\Rentals\Tests\Support\StandInInvoice;
use Fleetbase\Rentals\Tests\Support\StandInInvoiceItem;
use Fleetbase\Rentals\Tests\Support\StandInInvoicePaid;
use Fleetbase\Rentals\Tests\Support\StandInInvoiceService;
use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Fleetbase\TestSupport\EventRecorder;
use Fleetbase\TestSupport\LoggerManager;
use Illuminate\Container\Container;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** The Rentals events recorded, by class name without the namespace. */
function moneyEvents(): array
{
    return array_values(array_map(
        fn (object $event) => class_basename($event),
        array_filter(EventRecorder::$events, fn (object $event) => str_starts_with(get_class($event), 'Fleetbase\\Rentals\\Events\\'))
    ));
}

function closing(): RentalClosing
{
    return app(RentalClosing::class);
}

function charges(): RentalCharges
{
    return app(RentalCharges::class);
}

/** Check the rental out at the start of its period, and back in at the given time. */
function returnRental(Rental $rental, string $at = '2027-03-04T09:30:00Z', array $input = []): Rental
{
    Carbon::setTestNow('2027-03-01T10:00:00Z');
    $rental = app(RentalHandovers::class)->checkOut($rental, HandoverFixtures::checkOutInput());
    Carbon::setTestNow($at);

    return app(RentalHandovers::class)->checkIn($rental, array_merge(['odometer' => 12100, 'fuel_eighths' => 8], $input));
}

function resourceOf(Rental $rental): array
{
    return (new RentalResource($rental->fresh()))->toArray(Illuminate\Http\Request::create('/rentals/int/v1/rentals'));
}

beforeEach(function () {
    TestDatabase::boot();
    TestDatabase::company();
    TestDatabase::user();
    HandoverFixtures::storage($this);
    Carbon::setTestNow('2027-03-01T09:00:00Z');
    $this->raiser = LedgerStandIns::boot();
    app()->instance(InvoiceRaiser::class, $this->raiser);
    Container::getInstance()->forgetInstance(RentalClosing::class);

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
    RentalRenterProfile::create(['company_uuid' => TestDatabase::COMPANY, 'contact_uuid' => $this->customer, 'licence_number' => 'S1234567', 'licence_expires_at' => '2030-01-01']);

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
    Container::getInstance()->forgetInstance(InvoiceRaiser::class);
    HandoverFixtures::cleanUp($this);
});

// Deposits

test('confirming makes a deposit due; a rental without one tracks nothing', function () {
    $lifecycle = app(RentalLifecycle::class);
    $free      = $lifecycle->quote([
        'customer_uuid'  => $this->customer,
        'customer_type'  => 'fleet-ops:contact',
        'vehicle_uuid'   => $this->vehicle,
        'pickup_at'      => '2027-04-01T10:00:00Z',
        'return_due_at'  => '2027-04-02T10:00:00Z',
        'deposit_amount' => 0,
    ]);

    expect($this->rental->deposit_status)->toBe(Rental::DEPOSIT_DUE)
        ->and($this->rental->deposit_amount)->toBe(30000)
        ->and($lifecycle->confirm($free)->deposit_status)->toBeNull();

    // Setting the deposit to zero on a reservation clears it; an amount makes it due again.
    $updated = $lifecycle->update($this->rental, ['deposit_amount' => 0]);
    expect($updated->deposit_status)->toBeNull()
        ->and($lifecycle->update($updated, ['deposit_amount' => 10000])->deposit_status)->toBe(Rental::DEPOSIT_DUE);

    // A rental confirmed before deposits were tracked reads as due when it has an amount.
    $legacy = new Rental(['deposit_amount' => 5000]);
    expect($legacy->depositState())->toBe(Rental::DEPOSIT_DUE)
        ->and((new Rental(['deposit_amount' => 0]))->depositState())->toBeNull();
});

test('a deposit is received once, with how it was paid', function () {
    $deposits = app(RentalDeposits::class);
    $rental   = $deposits->receive($this->rental, 'card', Carbon::parse('2027-02-28T15:00:00Z'));

    expect($rental->deposit_status)->toBe(Rental::DEPOSIT_HELD)
        ->and($rental->deposit_method)->toBe('card')
        ->and($rental->deposit_received_at->toIso8601ZuluString())->toBe('2027-02-28T15:00:00Z')
        ->and($rental->depositHeld())->toBe(30000)
        ->and(fn () => $deposits->receive($rental, 'cash'))->toThrow(RentalRefused::class, 'it is already held');
});

test('a deposit cannot be received for a quote, a rental without one, or an ended rental', function () {
    $deposits  = app(RentalDeposits::class);
    $lifecycle = app(RentalLifecycle::class);
    $quote     = $lifecycle->quote(['customer_uuid' => $this->customer, 'customer_type' => 'fleet-ops:contact', 'vehicle_uuid' => $this->vehicle, 'pickup_at' => '2027-04-01T10:00:00Z', 'return_due_at' => '2027-04-02T10:00:00Z']);

    expect(fn () => $deposits->receive($quote, 'cash'))->toThrow(RentalRefused::class, 'A quote cannot be given a deposit.')
        ->and(fn () => $deposits->receive($lifecycle->update($this->rental, ['deposit_amount' => 0]), 'cash'))->toThrow(RentalRefused::class, 'This rental has no deposit.')
        ->and(fn () => $deposits->receive($lifecycle->cancel($this->rental), 'cash'))->toThrow(RentalRefused::class, 'A cancelled rental cannot be given a deposit.');
});

test('checking in sets when a held deposit is due back, and refunding settles it', function () {
    RentalSettings::save(['deposit_refund_days' => 5]);
    $deposits = app(RentalDeposits::class);
    $rental   = returnRental($deposits->receive($this->rental, 'cash'));

    expect($rental->deposit_refund_due_at->toIso8601ZuluString())->toBe('2027-03-09T09:30:00Z');

    $refunded = $deposits->refund($rental);
    expect($refunded->deposit_status)->toBe(Rental::DEPOSIT_REFUNDED)
        ->and($refunded->deposit_settled_at->toIso8601ZuluString())->toBe('2027-03-04T09:30:00Z')
        ->and($refunded->deposit_refund_due_at)->toBeNull()
        ->and($refunded->meta['deposit_refunded'])->toBe(30000)
        ->and($refunded->depositHeld())->toBe(0)
        ->and(fn () => $deposits->refund($refunded))->toThrow(RentalRefused::class, 'Only a deposit that was received and is still held can be refunded.');
});

test('a deposit that never came in is not due back and cannot be refunded', function () {
    $rental = returnRental($this->rental);

    expect($rental->deposit_refund_due_at)->toBeNull()
        ->and(fn () => app(RentalDeposits::class)->refund($rental))->toThrow(RentalRefused::class);
});

// Charges

test('staff add, change and remove lines by hand', function () {
    $extra    = charges()->add($this->rental, ['type' => 'extra', 'description' => '  Child seat ', 'quantity' => 3, 'unit_price' => 1500]);
    $discount = charges()->add($this->rental, ['type' => 'discount', 'unit_price' => 2000, 'tax_rate' => 0]);
    $toll     = charges()->add($this->rental, ['type' => 'toll', 'quantity' => '1.5', 'unit_price' => '999', 'tax_rate' => '7.5']);

    expect($extra->only(['type', 'description', 'quantity', 'unit_price', 'tax_rate', 'amount', 'source', 'created_by_uuid']))->toBe([
        'type'            => 'extra',
        'description'     => 'Child seat',
        'quantity'        => 3.0,
        'unit_price'      => 1500,
        'tax_rate'        => 10.0,
        'amount'          => 4500,
        'source'          => 'manual',
        'created_by_uuid' => 'user-rentals-test',
    ])->and($extra->tax())->toBe(450)
        ->and($discount->description)->toBe('Discount')
        ->and($discount->unit_price)->toBe(-2000)
        ->and($discount->amount)->toBe(-2000)
        ->and($toll->amount)->toBe(1499) // 1.5 × 999 = 1498.5, rounded half up
        ->and($toll->tax_rate)->toBe(7.5);

    $changed = charges()->update($this->rental, $extra, ['quantity' => 2, 'description' => '']);
    expect($changed->amount)->toBe(3000)
        ->and($changed->description)->toBe('Extra')
        ->and(charges()->update($this->rental, $discount, ['unit_price' => 500])->amount)->toBe(-500);

    charges()->remove($this->rental, $toll);
    expect(RentalCharge::query()->where('uuid', $toll->uuid)->exists())->toBeFalse()
        ->and(RentalCharge::withTrashed()->where('uuid', $toll->uuid)->exists())->toBeTrue();

    $resource = resourceOf($this->rental);
    expect($resource['subtotal'])->toBe(15000 + 3000 - 500)
        ->and($resource['tax'])->toBe(1500 + 300)
        ->and($resource['charges_total'])->toBe(19300)
        ->and($resource['unbilled_total'])->toBe(19300)
        ->and(collect($resource['charges'])->firstWhere('uuid', $extra->uuid))->toMatchArray(['editable' => true, 'waived' => false, 'invoiced' => false])
        ->and(collect($resource['charges'])->firstWhere('type', 'base'))->toMatchArray(['editable' => false]);
});

test('a line worked out by the rental cannot be edited or removed, only waived', function () {
    $base = $this->rental->charges()->where('type', 'base')->firstOrFail();

    expect(fn () => charges()->update($this->rental, $base, ['unit_price' => 1]))->toThrow(RentalRefused::class, 'Waive it instead')
        ->and(fn () => charges()->remove($this->rental, $base))->toThrow(RentalRefused::class, 'Waive it instead');

    $waived = charges()->waive($this->rental, $base, true, 'Loyal customer');
    expect($waived->waived_at)->not->toBeNull()
        ->and($waived->meta)->toMatchArray(['waived_by' => 'user-rentals-test', 'waive_reason' => 'Loyal customer'])
        ->and(resourceOf($this->rental)['charges_total'])->toBe(0)
        ->and(collect(resourceOf($this->rental)['charges'])->first())->toMatchArray(['waived' => true, 'editable' => false]);

    $restored = charges()->waive($this->rental, $base, false);
    expect($restored->waived_at)->toBeNull()
        ->and($restored->meta)->not->toHaveKey('waive_reason')
        ->and(resourceOf($this->rental)['charges_total'])->toBe(16500);
});

test('charges stop changing once a line is invoiced or the rental has ended', function () {
    $rental = returnRental($this->rental);
    $extra  = charges()->add($rental, ['type' => 'cleaning', 'unit_price' => 4000]);
    closing()->close($rental);

    expect(fn () => charges()->add($rental, ['type' => 'extra', 'unit_price' => 100]))->toThrow(RentalRefused::class, 'The charges of a closed rental cannot change.')
        ->and(fn () => charges()->waive($rental, $extra))->toThrow(RentalRefused::class, 'closed rental');

    // Invoiced lines are fixed even while the rental is open.
    $lifecycle = app(RentalLifecycle::class);
    $next      = $lifecycle->confirm($lifecycle->quote(['customer_uuid' => $this->customer, 'customer_type' => 'fleet-ops:contact', 'vehicle_uuid' => $this->vehicle, 'pickup_at' => '2027-04-01T10:00:00Z', 'return_due_at' => '2027-04-02T10:00:00Z']));
    $line      = charges()->add($next, ['type' => 'extra', 'unit_price' => 100]);
    closing()->invoice($next);

    expect(fn () => charges()->update($next, $line, ['unit_price' => 200]))->toThrow(RentalRefused::class, 'already on an invoice')
        ->and(fn () => charges()->waive($next, $line))->toThrow(RentalRefused::class, 'already on an invoice')
        ->and(fn () => charges()->add($lifecycle->cancel($next), ['type' => 'extra', 'unit_price' => 100]))->toThrow(RentalRefused::class, 'cancelled rental');
});

// Closing with Ledger

test('closing raises a Ledger invoice, line by line, and pays it from the deposit', function () {
    $rental = returnRental(app(RentalDeposits::class)->receive($this->rental, 'cash'));
    charges()->add($rental, ['type' => 'extra', 'description' => 'Child seat', 'quantity' => 2, 'unit_price' => 1500]);
    EventRecorder::reset();

    $closed  = closing()->close($rental, RentalClosing::DEPOSIT_APPLY);
    $invoice = StandInInvoice::query()->where('uuid', $closed->invoice_uuid)->firstOrFail();
    $items   = StandInInvoiceItem::query()->where('invoice_uuid', $invoice->uuid)->orderBy('id')->get();

    expect($closed->status)->toBe(Rental::STATUS_CLOSED)
        ->and($closed->closed_at->toIso8601ZuluString())->toBe('2027-03-04T09:30:00Z')
        ->and($closed->total)->toBe(19800)
        ->and($invoice->only(['company_uuid', 'customer_uuid', 'currency', 'status']))->toBe(['company_uuid' => TestDatabase::COMPANY, 'customer_uuid' => $this->customer, 'currency' => 'USD', 'status' => 'paid'])
        ->and($invoice->customer_type)->toBe($closed->customer_type)
        ->and($invoice->meta)->toBe(['rental_uuid' => $closed->uuid, 'rental_number' => $closed->number])
        ->and($invoice->notes)->toBe('Rental RN-00001 · Toyota Corolla (SGX 1234) · 1 Mar 2027 to 4 Mar 2027')
        ->and((int) $invoice->total_amount)->toBe(19800)
        ->and($items->map->only(['description', 'quantity', 'unit_price', 'amount', 'tax_amount'])->all())->toBe([
            ['description' => '3 days', 'quantity' => 3, 'unit_price' => 5000, 'amount' => 15000, 'tax_amount' => 1500],
            ['description' => 'Child seat', 'quantity' => 2, 'unit_price' => 1500, 'amount' => 3000, 'tax_amount' => 300],
        ])
        ->and((float) $items[0]->tax_rate)->toBe(10.0)
        ->and($items[1]->meta['type'])->toBe('extra')
        ->and(StandInInvoiceService::$revenue)->toBe([[$invoice->uuid, 19800]])
        ->and(StandInInvoiceService::$payments)->toBe([[$invoice->uuid, 19800, ['payment_method' => 'deposit', 'reference' => 'Deposit held on rental RN-00001']]])
        ->and(StandInInvoiceService::$sent)->toBe([$invoice->uuid])
        // 30,000 held, 19,800 went towards the invoice: the rest is still to be refunded.
        ->and($closed->deposit_applied)->toBe(19800)
        ->and($closed->deposit_status)->toBe(Rental::DEPOSIT_HELD)
        ->and($closed->depositHeld())->toBe(10200)
        ->and($closed->deposit_refund_due_at)->not->toBeNull()
        ->and($closed->paid_at)->not->toBeNull()
        ->and($closed->meta['billing'])->toBe('ledger')
        ->and($closed->meta['invoice_uuids'])->toBe([$invoice->uuid])
        ->and(RentalCharge::query()->where('rental_uuid', $closed->uuid)->whereNull('invoiced_at')->count())->toBe(0)
        ->and(moneyEvents())->toBe(['RentalClosed', 'RentalPaid']);

    $resource = resourceOf($closed);
    expect($resource['invoices'][0])->toMatchArray(['uuid' => $invoice->uuid, 'number' => $invoice->number, 'status' => 'paid', 'total' => 19800, 'amount_paid' => 19800, 'balance' => 0])
        ->and($resource['deposit_held'])->toBe(10200)
        ->and($resource['deposit_applied'])->toBe(19800)
        ->and($resource['billing'])->toBe('ledger')
        ->and($resource['closed_at'])->toBe('2027-03-04T09:30:00Z');

    // The rest of the deposit goes back later.
    expect(app(RentalDeposits::class)->refund($closed)->meta['deposit_refunded'])->toBe(10200);
});

test('a deposit that covers the whole invoice settles the deposit as applied', function () {
    $lifecycle = app(RentalLifecycle::class);
    $rental    = app(RentalDeposits::class)->receive($lifecycle->update($this->rental, ['deposit_amount' => 16500]), 'bank_transfer');
    $closed    = closing()->close(returnRental($rental), 'apply');

    expect($closed->deposit_status)->toBe(Rental::DEPOSIT_APPLIED)
        ->and($closed->deposit_settled_at)->not->toBeNull()
        ->and($closed->deposit_refund_due_at)->toBeNull()
        ->and($closed->depositHeld())->toBe(0)
        ->and($closed->paid_at)->not->toBeNull();
});

test('an invoice left with a balance is marked paid when Ledger reports the payment', function () {
    $rental = returnRental(app(RentalDeposits::class)->receive($this->rental, 'cash'));
    charges()->add($rental, ['type' => 'damage', 'description' => 'Door panel', 'unit_price' => 20000]);

    $closed  = closing()->close($rental, 'apply');
    $invoice = StandInInvoice::query()->where('uuid', $closed->invoice_uuid)->firstOrFail();

    expect($invoice->status)->toBe('partial')
        ->and((int) $invoice->balance)->toBe(38500 - 30000)
        ->and($closed->deposit_status)->toBe(Rental::DEPOSIT_APPLIED)
        ->and($closed->paid_at)->toBeNull();

    EventRecorder::reset();
    $listener = app(MarkRentalPaid::class);
    $invoice  = app(StandInInvoiceService::class)->recordPayment($invoice, 8000);

    // A part payment leaves the invoice open: the listener does nothing.
    $listener->invoiceUpdated($invoice);
    $listener->invoiceUpdated(new stdClass());
    expect($closed->fresh()->paid_at)->toBeNull();

    // The harness does not dispatch model events: hand the saved invoice to the listener.
    $invoice = app(StandInInvoiceService::class)->recordPayment($invoice, 500);
    $listener->invoiceUpdated($invoice);

    expect($closed->fresh()->paid_at)->not->toBeNull()
        ->and(moneyEvents())->toBe(['RentalPaid']);
});

test('the paid listener ignores invoices that are not a rental\'s, and waits for open rentals', function () {
    $listener = app(MarkRentalPaid::class);
    $listener->handle(new StandInInvoicePaid(new StandInInvoice(['meta' => []])));
    $listener->handle(new stdClass());
    $listener->handle(new StandInInvoicePaid(new StandInInvoice(['company_uuid' => 'another-company', 'meta' => ['rental_uuid' => $this->rental->uuid]])));

    charges()->add($this->rental, ['type' => 'extra', 'unit_price' => 100]);
    $invoiced = closing()->invoice($this->rental);
    $invoice  = StandInInvoice::query()->where('uuid', $invoiced->invoice_uuid)->firstOrFail();
    $invoice->markAsPaid();
    $listener->handle(new StandInInvoicePaid($invoice));

    expect($this->rental->fresh()->paid_at)->toBeNull()
        ->and(closing()->recordPayment($this->rental))->toBeNull();
});

test('a failure while marking paid is logged, not thrown', function () {
    $listener = new MarkRentalPaid(new class(app(InvoiceRaiser::class), app(RentalFiles::class)) extends RentalClosing {
        public function recordPayment(Rental $rental): ?Rental
        {
            throw new RuntimeException('Database gone away');
        }
    });
    LoggerManager::$records = [];

    $listener->handle(new StandInInvoicePaid(new StandInInvoice(['company_uuid' => TestDatabase::COMPANY, 'meta' => ['rental_uuid' => $this->rental->uuid]])));

    expect(collect(LoggerManager::$records)->pluck('message')->implode(' '))->toContain('could not be marked paid');
});

test('a held deposit needs a decision at close, and only a received deposit can go towards the invoice', function () {
    $due = returnRental($this->rental);
    expect(fn () => closing()->close($due, 'apply'))->toThrow(RentalRefused::class, 'The deposit was never received.');

    // A deposit still due does not stop the close.
    expect(closing()->close($due)->status)->toBe(Rental::STATUS_CLOSED);
});

test('a held deposit is refunded or kept at close as decided', function () {
    $deposits = app(RentalDeposits::class);
    $rental   = returnRental($deposits->receive($this->rental, 'cash'));

    expect(fn () => closing()->close($rental))->toThrow(RentalRefused::class, 'Choose what happens to the deposit')
        ->and(fn () => closing()->close($rental, 'keep'))->toThrow(RentalRefused::class, 'Choose what happens to the deposit');

    $held = closing()->close($rental, 'hold');
    expect($held->deposit_status)->toBe(Rental::DEPOSIT_HELD)
        ->and($held->depositHeld())->toBe(30000)
        ->and($held->deposit_refund_due_at)->not->toBeNull()
        ->and(StandInInvoiceService::$payments)->toBe([])
        ->and($held->paid_at)->toBeNull();

    // On another rental, refunding at close.
    $lifecycle = app(RentalLifecycle::class);
    $next      = $deposits->receive($lifecycle->confirm($lifecycle->quote(['customer_uuid' => $this->customer, 'customer_type' => 'fleet-ops:contact', 'vehicle_uuid' => $this->vehicle, 'pickup_at' => '2027-03-10T10:00:00Z', 'return_due_at' => '2027-03-11T10:00:00Z'])), 'card');
    Carbon::setTestNow('2027-03-10T10:00:00Z');
    $next     = app(RentalHandovers::class)->checkOut($next, HandoverFixtures::checkOutInput(['odometer' => 12200]));
    $next     = app(RentalHandovers::class)->checkIn($next, ['odometer' => 12300, 'fuel_eighths' => 8]);
    $refunded = closing()->close($next, 'refund');

    expect($refunded->deposit_status)->toBe(Rental::DEPOSIT_REFUNDED)
        ->and($refunded->meta['deposit_refunded'])->toBe(30000)
        ->and($refunded->deposit_refund_due_at)->toBeNull();
});

test('a discount goes to Ledger below zero, and a part quantity as one unit', function () {
    $rental = returnRental($this->rental);
    charges()->add($rental, ['type' => 'discount', 'description' => 'Repeat customer', 'unit_price' => 2000, 'tax_rate' => 10]);
    charges()->add($rental, ['type' => 'toll', 'description' => 'Bridge toll', 'quantity' => 1.5, 'unit_price' => 1000, 'tax_rate' => 0]);

    $closed = closing()->close($rental);
    $items  = StandInInvoiceItem::query()->where('invoice_uuid', $closed->invoice_uuid)->orderBy('id')->get();

    expect($items->map->only(['description', 'quantity', 'unit_price', 'amount', 'tax_amount'])->all())->toBe([
        ['description' => '3 days', 'quantity' => 1 * 3, 'unit_price' => 5000, 'amount' => 15000, 'tax_amount' => 1500],
        ['description' => 'Repeat customer', 'quantity' => 1, 'unit_price' => -2000, 'amount' => -2000, 'tax_amount' => -200],
        ['description' => 'Bridge toll (1.5)', 'quantity' => 1, 'unit_price' => 1500, 'amount' => 1500, 'tax_amount' => 0],
    ])->and((int) StandInInvoice::query()->where('uuid', $closed->invoice_uuid)->value('total_amount'))->toBe(15800)
        ->and($closed->total)->toBe(15800);
});

test('discounts larger than the charges are refused', function () {
    $rental = returnRental($this->rental);
    charges()->add($rental, ['type' => 'discount', 'unit_price' => 20000]);

    expect(fn () => closing()->close($rental))->toThrow(RentalRefused::class, 'the discounts come to more than the charges');
});

test('only a returned rental closes', function () {
    expect(fn () => closing()->close($this->rental))->toThrow(RentalRefused::class, 'A reserved rental cannot be closed.');
});

test('an invoice up front bills the charges so far; the close bills only what came after', function () {
    $invoiced = closing()->invoice($this->rental);
    $first    = $invoiced->invoice_uuid;

    expect(moneyEvents())->toBe(['RentalInvoiced'])
        ->and($invoiced->status)->toBe(Rental::STATUS_RESERVED)
        ->and(StandInInvoice::query()->where('uuid', $first)->value('total_amount'))->toEqual(16500)
        ->and(fn () => closing()->invoice($invoiced))->toThrow(RentalRefused::class, 'There is nothing to invoice');

    $rental = returnRental($invoiced, '2027-03-04T11:20:00Z'); // 80 minutes late
    $closed = closing()->close($rental);

    expect($closed->meta['invoice_uuids'])->toHaveCount(2)
        ->and($closed->invoice_uuid)->not->toBe($first)
        ->and(StandInInvoiceItem::query()->where('invoice_uuid', $closed->invoice_uuid)->pluck('description')->all())->toBe(['Late return, 2 hours'])
        ->and($closed->total)->toBe(16500 + 3300)
        ->and($closed->invoiceUuids())->toBe([$closed->invoice_uuid, $first])
        ->and(collect(resourceOf($closed)['invoices'])->pluck('uuid')->all())->toBe([$closed->invoice_uuid, $first])
        ->and($closed->paid_at)->toBeNull();
});

test('a rental can be invoiced only while it is booked, out or back', function () {
    expect(fn () => closing()->invoice(app(RentalLifecycle::class)->cancel($this->rental)))->toThrow(RentalRefused::class, 'A cancelled rental cannot be invoiced.');
});

test('a rental with every line waived closes without an invoice, owing nothing', function () {
    $rental = returnRental($this->rental);
    charges()->waive($rental, $rental->charges()->firstOrFail());

    $closed = closing()->close($rental);

    expect($closed->invoice_uuid)->toBeNull()
        ->and($closed->total)->toBe(0)
        ->and($closed->paid_at)->not->toBeNull()
        ->and(StandInInvoice::query()->count())->toBe(0);
});

test('when Ledger refuses the invoice, nothing changes', function () {
    app()->instance(InvoiceRaiser::class, new class extends Fleetbase\Rentals\Tests\Support\StandInLedgerRaiser {
        public function raise(Rental $rental, Collection $charges, int $depositApplied = 0): RaisedInvoice
        {
            throw new RuntimeException('Ledger is down');
        }
    });
    Container::getInstance()->forgetInstance(RentalClosing::class);
    $rental = returnRental($this->rental);

    LoggerManager::$records = [];
    expect(fn () => closing()->close($rental))->toThrow(RentalRefused::class, 'The invoice could not be raised: Ledger reported an error. Nothing was changed.');
    expect(LoggerManager::$records[0]['context']['error'] ?? null)->toBe('Ledger is down')
        ->and($rental->fresh()->status)->toBe(Rental::STATUS_RETURNED)
        ->and(RentalCharge::query()->where('rental_uuid', $rental->uuid)->whereNotNull('invoiced_at')->count())->toBe(0);
});

test('an invoice that cannot be sent is logged; the close stands', function () {
    StandInInvoiceService::$failSend = true;
    LoggerManager::$records          = [];

    $closed = closing()->close(returnRental($this->rental));

    expect($closed->status)->toBe(Rental::STATUS_CLOSED)
        ->and(collect(LoggerManager::$records)->pluck('message')->implode(' '))->toContain('could not be sent')
        ->and($this->raiser->allPaid([]))->toBeFalse()
        ->and($this->raiser->summaries([]))->toBe([])
        ->and($this->raiser->allPaid([$closed->invoice_uuid, 'missing-invoice']))->toBeFalse();

    $this->raiser->deliver(new RaisedInvoice('ledger', 'missing-invoice'));
});

test('a refusal from the invoicing side reaches the desk as it was given', function () {
    app()->instance(InvoiceRaiser::class, new class extends Fleetbase\Rentals\Tests\Support\StandInLedgerRaiser {
        public function raise(Rental $rental, Collection $charges, int $depositApplied = 0): RaisedInvoice
        {
            throw RentalRefused::invoiceFailed('the customer has no billing address.');
        }
    });
    Container::getInstance()->forgetInstance(RentalClosing::class);

    LoggerManager::$records = [];
    expect(fn () => closing()->close(returnRental($this->rental)))->toThrow(RentalRefused::class, 'the customer has no billing address.')
        ->and(LoggerManager::$records)->toBe([]);
});

/** A statement raiser that breaks the rental after the statement is stored, so the close fails late. */
function lateFailingStatement(bool $unremovable = false): StatementOnly
{
    return new class(app(Fleetbase\Rentals\Services\AgreementRenderer::class), app(RentalFiles::class), $unremovable) extends StatementOnly {
        public ?Fleetbase\Models\File $stored = null;

        public function __construct($renderer, $files, private bool $unremovable)
        {
            parent::__construct($renderer, $files);
        }

        public function raise(Rental $rental, Collection $charges, int $depositApplied = 0): RaisedInvoice
        {
            $raised       = parent::raise($rental, $charges, $depositApplied);
            $this->stored = $raised->record;
            if ($this->unremovable) {
                $raised->record->disk = 'no-such-disk';
            }
            $rental->setAttribute('no_such_column', 1);

            return $raised;
        }
    };
}

test('a close that fails after the statement is stored removes the statement file', function () {
    $statement = lateFailingStatement();
    app()->instance(InvoiceRaiser::class, $statement);
    Container::getInstance()->forgetInstance(RentalClosing::class);
    $rental = returnRental($this->rental);

    expect(fn () => closing()->close($rental, 'refund'))->toThrow(Illuminate\Database\QueryException::class);
    expect($statement->stored)->not->toBeNull()
        ->and(is_file($this->disk . '/' . $statement->stored->path))->toBeFalse()
        ->and($rental->fresh()->status)->toBe(Rental::STATUS_RETURNED);
});

test('a statement file that cannot be removed does not hide why the close failed', function () {
    $statement = lateFailingStatement(unremovable: true);
    app()->instance(InvoiceRaiser::class, $statement);
    Container::getInstance()->forgetInstance(RentalClosing::class);

    expect(fn () => closing()->close(returnRental($this->rental), 'refund'))->toThrow(Illuminate\Database\QueryException::class);
});

test('changing a reservation keeps a deposit that has come in', function () {
    $lifecycle = app(RentalLifecycle::class);
    $received  = app(RentalDeposits::class)->receive($this->rental, 'card');

    expect($lifecycle->update($received, ['notes' => 'Child seat at pick-up'])->deposit_status)->toBe(Rental::DEPOSIT_HELD);
});

// Closing without Ledger

test('without Ledger a rental closes with a statement of its charges', function () {
    $statement = app(StatementOnly::class);
    app()->instance(InvoiceRaiser::class, $statement);
    Container::getInstance()->forgetInstance(RentalClosing::class);

    $rental = returnRental(app(RentalDeposits::class)->receive($this->rental, 'cash'));
    charges()->add($rental, ['type' => 'discount', 'description' => 'Repeat customer', 'unit_price' => 1000, 'tax_rate' => 0]);
    $closed = closing()->close($rental, 'apply');
    $file   = Fleetbase\Models\File::query()->where('uuid', $closed->statement_file_uuid)->firstOrFail();

    expect($closed->status)->toBe(Rental::STATUS_CLOSED)
        ->and($closed->invoice_uuid)->toBeNull()
        ->and($closed->meta['billing'])->toBe('statement')
        ->and($closed->paid_at)->toBeNull()
        ->and($closed->deposit_applied)->toBe(15500)
        ->and($file->type)->toBe(StatementOnly::FILE_TYPE)
        ->and($file->original_filename)->toBe('statement-RN-00001.pdf')
        ->and(str_starts_with(app(RentalFiles::class)->read($file), '%PDF'))->toBeTrue()
        ->and($statement->summaries(['x']))->toBe([])
        ->and($statement->allPaid(['x']))->toBeFalse()
        ->and($statement->name())->toBe('statement')
        ->and(resourceOf($closed)['invoices'])->toBe([]);

    $statement->deliver(new RaisedInvoice('statement'));

    $html = $statement->html($statement->data($closed, $closed->billableCharges()->orderBy('id')->get(), 15500));
    expect($html)->toContain('Statement of charges')
        ->toContain('Lovelace Car Hire')
        ->toContain('Katherine Johnson')
        ->toContain('Toyota Corolla · SGX 1234')
        ->toContain('Repeat customer')
        ->toContain('-$10.00')
        ->toContain('$155.00')
        ->toContain('Paid from the deposit')
        ->toContain('Balance due')
        ->toContain('$0.00');
});

// Extending

test('extending an active rental moves its booking and prices the new period', function () {
    $rental = app(RentalHandovers::class)->checkOut($this->rental, HandoverFixtures::checkOutInput());
    EventRecorder::reset();

    $extended = app(RentalLifecycle::class)->extend($rental, '2027-03-06T10:00:00Z');
    $booking  = RentalBooking::query()->where('rental_uuid', $rental->uuid)->firstOrFail();

    expect($extended->return_due_at->toIso8601ZuluString())->toBe('2027-03-06T10:00:00Z')
        ->and($booking->ends_at->toIso8601ZuluString())->toBe('2027-03-06T10:00:00Z')
        ->and($extended->charges()->where('type', 'base')->get()->map->only(['description', 'amount'])->all())->toBe([['description' => '5 days', 'amount' => 25000]])
        ->and($extended->included_distance)->toBe(1000)
        ->and($extended->meta['extensions'][0])->toMatchArray(['from' => '2027-03-04T10:00:00Z', 'to' => '2027-03-06T10:00:00Z', 'by' => 'user-rentals-test'])
        ->and(moneyEvents())->toBe(['RentalExtended']);

    // Earlier works too, while it is still ahead.
    expect(app(RentalLifecycle::class)->extend($extended, '2027-03-03T10:00:00Z')->charges()->where('type', 'base')->value('amount'))->toBe(10000);
});

test('an extension into another booking, into the past or before pick-up is refused', function () {
    $rental = app(RentalHandovers::class)->checkOut($this->rental, HandoverFixtures::checkOutInput());
    app(BookingService::class)->hold($this->vehicle, '2027-03-05T10:00:00Z', '2027-03-07T10:00:00Z', RentalBooking::KIND_BLOCK);
    $lifecycle = app(RentalLifecycle::class);

    expect(fn () => $lifecycle->extend($rental, '2027-03-06T10:00:00Z'))->toThrow(BookingRefused::class)
        ->and(fn () => $lifecycle->extend($rental, 'not a date'))->toThrow(BookingRefused::class)
        ->and(fn () => $lifecycle->extend($rental, '2027-02-28T10:00:00Z'))->toThrow(RentalRefused::class, 'after the vehicle was picked up')
        ->and(fn () => $lifecycle->extend($lifecycle->quote(['customer_uuid' => $this->customer, 'customer_type' => 'fleet-ops:contact', 'vehicle_uuid' => $this->vehicle, 'pickup_at' => '2027-04-01T10:00:00Z', 'return_due_at' => '2027-04-02T10:00:00Z']), '2027-04-03T10:00:00Z'))->toThrow(RentalRefused::class, 'A quote cannot be extended.');

    Carbon::setTestNow('2027-03-02T10:00:00Z');
    expect(fn () => $lifecycle->extend($rental, '2027-03-02T09:00:00Z'))->toThrow(RentalRefused::class, 'already past')
        ->and($rental->fresh()->return_due_at->toIso8601ZuluString())->toBe('2027-03-04T10:00:00Z');
});

test('extending a rental invoiced up front adds only the price difference', function () {
    $rental = app(RentalHandovers::class)->checkOut(closing()->invoice($this->rental), HandoverFixtures::checkOutInput());

    $extended = app(RentalLifecycle::class)->extend($rental, '2027-03-05T10:00:00Z');
    $base     = $extended->charges()->where('type', 'base')->orderBy('id')->get();

    expect($base->map->only(['description', 'amount'])->all())->toBe([
        ['description' => '3 days', 'amount' => 15000],
        ['description' => 'Price change for the new return time', 'amount' => 5000],
    ])->and($base[0]->invoiced_at)->not->toBeNull()
        ->and($base[1]->invoiced_at)->toBeNull();
});
