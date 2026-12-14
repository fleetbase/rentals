<?php

use Fleetbase\Rentals\Pricing\PriceLine;
use Fleetbase\Rentals\Pricing\ReturnCharges;
use Illuminate\Support\Carbon;

function returnRates(array $overrides = []): array
{
    return array_merge([
        'currency'             => 'USD',
        'hourly_rate'          => 1000,
        'daily_rate'           => 5000,
        'weekly_rate'          => 25000,
        'monthly_rate'         => null,
        'excess_distance_rate' => 50,
        'distance_unit'        => 'km',
        'late_fee_per_hour'    => null,
        'tax_rate'             => 10,
    ], $overrides);
}

/** @return array<int, array<string, mixed>> */
function returnLines(array $lines): array
{
    return array_map(fn (PriceLine $line) => [$line->type, $line->description(), $line->quantity, $line->unitPrice, $line->amount, $line->tax], $lines);
}

beforeEach(function () {
    $this->pickup = Carbon::parse('2027-03-01T10:00:00Z');
    $this->due    = Carbon::parse('2027-03-04T10:00:00Z');
});

test('a return on time, within the allowance and with the tank as it was adds nothing', function () {
    $lines = (new ReturnCharges())->lines(returnRates(), $this->pickup, $this->due, $this->due->copy()->addMinutes(30), 600, ['odometer' => 1000, 'fuel' => 100], ['odometer' => 1600, 'fuel' => 100], 30, 2500);

    expect($lines)->toBe([]);
});

test('distance over the allowance is charged at the excess rate', function () {
    $lines = (new ReturnCharges())->lines(returnRates(), $this->pickup, $this->due, $this->due, 600, ['odometer' => 1000, 'fuel' => 100], ['odometer' => 1725, 'fuel' => 100], 30);

    expect(returnLines($lines))->toBe([['excess_distance', '125 km over the allowance', 125, 50, 6250, 625]]);
});

test('unlimited distance, a plan without an excess rate or a missing reading adds no distance line', function () {
    $charges = new ReturnCharges();

    expect($charges->excessDistance(returnRates(), null, 1000, 9000, 0))->toBeNull()
        ->and($charges->excessDistance(returnRates(['excess_distance_rate' => 0]), 600, 1000, 9000, 0))->toBeNull()
        ->and($charges->excessDistance(returnRates(), 600, null, 9000, 0))->toBeNull()
        ->and($charges->excessDistance(returnRates(['distance_unit' => 'mi']), 100, 0, 150, 0)->description())->toBe('50 mi over the allowance');
});

test('a late return past the grace period is charged at the late fee per started hour', function () {
    $line = (new ReturnCharges())->late(returnRates(['late_fee_per_hour' => 1500]), $this->pickup, $this->due, $this->due->copy()->addMinutes(95), 30, 10);

    expect([$line->type, $line->description(), $line->quantity, $line->amount])->toBe(['late', 'Late return, 2 hours', 2, 3000]);
});

test('without a late fee, a late return is priced again to the return and the difference charged', function () {
    // Three days booked (15,000); returned 4 hours late: 3 days and 4 hours (19,000).
    $line = (new ReturnCharges())->late(returnRates(), $this->pickup, $this->due, $this->due->copy()->addHours(4), 30, 10);

    expect([$line->description(), $line->quantity, $line->unitPrice, $line->tax])->toBe(['Late return, priced to the return time', 1, 4000, 400]);
});

test('a return within the grace period, or one that costs no more, is not late', function () {
    $charges = new ReturnCharges();

    expect($charges->late(returnRates(['late_fee_per_hour' => 1500]), $this->pickup, $this->due, $this->due->copy()->addMinutes(30), 30, 0))->toBeNull()
        ->and($charges->late(returnRates(), $this->pickup, $this->due, $this->due->copy()->subHour(), 0, 0))->toBeNull()
        // Without an hourly rate, 45 minutes late costs a whole extra day.
        ->and($charges->late(returnRates(['hourly_rate' => null]), $this->pickup, $this->due, $this->due->copy()->addMinutes(45), 30, 0)->amount)->toBe(5000)
        // A weekly rate cheaper than six days means a later return can cost nothing more.
        ->and($charges->late(returnRates(['weekly_rate' => 15000]), $this->pickup, $this->pickup->copy()->addDays(6), $this->pickup->copy()->addDays(6)->addHours(5), 30, 0))->toBeNull();
});

test('fuel missing is charged per eighth of a tank, only when the company sets a refuelling charge', function () {
    $charges = new ReturnCharges();

    expect(returnLines([$charges->fuel(100, 63, 2500, 10)]))->toBe([['fuel', 'Refuelling, 3/8 of a tank', 3, 2500, 7500, 750]])
        ->and($charges->fuel(100, 63, 0, 10))->toBeNull()
        ->and($charges->fuel(50, 75, 2500, 10))->toBeNull()
        ->and($charges->fuel(null, 75, 2500, 10))->toBeNull();
});

test('only chargeable damage with a cost becomes a line', function () {
    $lines = (new ReturnCharges())->damage([
        ['area' => 'Front bumper', 'estimated_cost' => 32000, 'chargeable' => true],
        ['area' => 'Rear door', 'estimated_cost' => 10000, 'chargeable' => false],
        ['area' => 'Mirror', 'estimated_cost' => 0, 'chargeable' => true],
        ['estimated_cost' => 5000, 'chargeable' => true],
    ], 10);

    expect(returnLines($lines))->toBe([
        ['damage', 'Damage: Front bumper', 1, 32000, 32000, 3200],
        ['damage', 'Damage', 1, 5000, 5000, 500],
    ]);
});

test('all the lines come together in one list, in a fixed order', function () {
    $lines = (new ReturnCharges())->lines(
        returnRates(['late_fee_per_hour' => 1500]),
        $this->pickup,
        $this->due,
        $this->due->copy()->addMinutes(61),
        600,
        ['odometer' => 1000, 'fuel' => 100],
        ['odometer' => 1610, 'fuel' => 88],
        30,
        2500,
        [['area' => 'Wheel', 'estimated_cost' => 9000, 'chargeable' => true]],
    );

    expect(array_map(fn (PriceLine $line) => $line->type, $lines))->toBe(['excess_distance', 'late', 'fuel', 'damage']);
});

test('fuel readings in eighths become percentages of the tank, kept in range', function () {
    expect(ReturnCharges::eighthsToPercent(0))->toBe(0)
        ->and(ReturnCharges::eighthsToPercent(3))->toBe(38)
        ->and(ReturnCharges::eighthsToPercent(8))->toBe(100)
        ->and(ReturnCharges::eighthsToPercent(12))->toBe(100)
        ->and(ReturnCharges::eighthsToPercent(-2))->toBe(0);
});

test('a line with a label is described by it; others by their quantity and unit', function () {
    expect(PriceLine::make('extra', 'day', 2, 100, 0, 'Child seat')->description())->toBe('Child seat')
        ->and(PriceLine::make('base', 'day', 2, 100, 0)->description())->toBe('2 days');
});
