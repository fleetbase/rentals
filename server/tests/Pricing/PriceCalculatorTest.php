<?php

use Fleetbase\Rentals\Pricing\PriceCalculator;
use Fleetbase\Rentals\Pricing\PriceLine;
use Fleetbase\Rentals\Pricing\PricingRefused;
use Illuminate\Support\Carbon;

/** Rates in minor units: 10.00 an hour, 50.00 a day, 250.00 a week, 900.00 a month. */
function rates(array $overrides = []): array
{
    return array_merge([
        'hourly_rate'               => 1000,
        'daily_rate'                => 5000,
        'weekly_rate'               => 25000,
        'monthly_rate'              => 90000,
        'included_distance_per_day' => 200,
        'deposit_amount'            => 30000,
        'currency'                  => 'SGD',
    ], $overrides);
}

/** Price a rental of this many minutes from a fixed pick-up. */
function priceFor(int $minutes, array $rates = [], int $grace = 0, float $tax = 0.0): Fleetbase\Rentals\Pricing\PriceQuote
{
    $start = Carbon::parse('2027-03-01T10:00:00Z');

    return (new PriceCalculator())->quote(rates($rates), $start, $start->copy()->addMinutes($minutes), $grace, $tax);
}

function units(Fleetbase\Rentals\Pricing\PriceQuote $quote): array
{
    return array_merge(...array_map(fn (PriceLine $line) => [$line->unit => $line->quantity], $quote->lines));
}

test('three days are three daily rates', function () {
    $quote = priceFor(3 * 1440);

    expect(units($quote))->toBe(['day' => 3])
        ->and($quote->subtotal())->toBe(15000)
        ->and($quote->days)->toBe(3)
        ->and($quote->hours)->toBe(72);
});

test('a day and two hours is a day plus two hourly rates', function () {
    expect(units(priceFor(26 * 60)))->toBe(['day' => 1, 'hour' => 2])
        ->and(priceFor(26 * 60)->subtotal())->toBe(7000);
});

test('hours are capped at the daily rate', function () {
    expect(units(priceFor(20 * 60)))->toBe(['day' => 1])
        ->and(priceFor(20 * 60)->subtotal())->toBe(5000)
        ->and(units(priceFor(4 * 60)))->toBe(['hour' => 4]);
});

test('days are capped at the weekly rate, and a tie goes to the larger unit', function () {
    // Six days at 50.00 is 300.00; a week is 250.00.
    expect(units(priceFor(6 * 1440)))->toBe(['week' => 1])
        // Five days and a week both cost 250.00: the week wins.
        ->and(units(priceFor(5 * 1440)))->toBe(['week' => 1])
        ->and(units(priceFor(4 * 1440)))->toBe(['day' => 4]);
});

test('a long rental is split into months, weeks and days, cheapest first', function () {
    // 30 days is one month; 9 more days are a week and two days (350.00) rather than nine days (450.00).
    $quote = priceFor(39 * 1440);

    expect(units($quote))->toBe(['month' => 1, 'week' => 1, 'day' => 2])
        ->and($quote->subtotal())->toBe(90000 + 25000 + 10000);
});

test('only the units the plan offers are used', function () {
    expect(units(priceFor(26 * 60, ['hourly_rate' => null])))->toBe(['day' => 2])
        ->and(units(priceFor(8 * 1440, ['weekly_rate' => null, 'monthly_rate' => null])))->toBe(['day' => 8])
        ->and(units(priceFor(3 * 60, ['hourly_rate' => null, 'daily_rate' => null, 'monthly_rate' => null])))->toBe(['week' => 1]);
});

test('minutes past the last hour are free within the grace period', function () {
    expect(units(priceFor(3 * 1440 + 20, [], 30)))->toBe(['day' => 3])
        ->and(units(priceFor(3 * 1440 + 30, [], 30)))->toBe(['day' => 3])
        ->and(units(priceFor(3 * 1440 + 31, [], 30)))->toBe(['day' => 3, 'hour' => 1])
        ->and(units(priceFor(3 * 1440 + 20, [], 0)))->toBe(['day' => 3, 'hour' => 1]);
});

test('anything shorter than an hour costs an hour', function () {
    $calculator = new PriceCalculator();

    expect($calculator->chargeableHours(10, 30))->toBe(1)
        ->and($calculator->chargeableHours(1))->toBe(1)
        ->and($calculator->chargeableHours(61))->toBe(2)
        ->and($calculator->chargeableHours(60))->toBe(1);
});

test('the distance allowance is the daily allowance times the chargeable days', function () {
    expect(priceFor(3 * 1440)->includedDistance)->toBe(600)
        ->and(priceFor(26 * 60)->includedDistance)->toBe(400)
        ->and(priceFor(3 * 60)->includedDistance)->toBe(200)
        ->and(priceFor(3 * 1440, ['included_distance_per_day' => null])->includedDistance)->toBeNull();
});

test('tax is added per line, rounded half up in minor units', function () {
    $quote = priceFor(26 * 60, [], 0, 7.0);

    expect(array_map(fn (PriceLine $line) => $line->tax, $quote->lines))->toBe([350, 140])
        ->and($quote->tax())->toBe(490)
        ->and($quote->total())->toBe(7490)
        ->and(PriceLine::tax(1, 50.0))->toBe(1)
        ->and(PriceLine::tax(1, 49.0))->toBe(0)
        ->and(PriceLine::tax(-1, 50.0))->toBe(-1)
        ->and(PriceLine::tax(333, 8.25))->toBe(27);
});

test('a currency with no decimals is priced the same way', function () {
    // Yen: 5,000 a day, 8% tax.
    $quote = priceFor(2 * 1440, ['hourly_rate' => null, 'daily_rate' => 5000, 'weekly_rate' => null, 'monthly_rate' => null], 0, 8.0);

    expect($quote->subtotal())->toBe(10000)
        ->and($quote->tax())->toBe(800)
        ->and($quote->total())->toBe(10800);
});

test('the quote carries the deposit and describes its lines', function () {
    $quote = priceFor(26 * 60, [], 0, 10.0);

    expect($quote->toArray())->toBe([
        'lines' => [
            ['type' => 'base', 'unit' => 'day', 'description' => '1 day', 'quantity' => 1, 'unit_price' => 5000, 'tax_rate' => 10.0, 'amount' => 5000, 'tax' => 500],
            ['type' => 'base', 'unit' => 'hour', 'description' => '2 hours', 'quantity' => 2, 'unit_price' => 1000, 'tax_rate' => 10.0, 'amount' => 2000, 'tax' => 200],
        ],
        'hours'             => 26,
        'days'              => 2,
        'included_distance' => 400,
        'subtotal'          => 7000,
        'tax'               => 700,
        'total'             => 7700,
        'deposit'           => 30000,
        'currency'          => 'SGD',
    ]);
});

test('a range that is empty, backwards or too long is refused', function () {
    $start = Carbon::parse('2027-03-01T10:00:00Z');

    expect(fn () => (new PriceCalculator())->quote(rates(), $start, $start->copy()))->toThrow(PricingRefused::class, 'The return must be after the pick-up.')
        ->and(fn () => (new PriceCalculator())->quote(rates(), $start, $start->copy()->subHour()))->toThrow(PricingRefused::class)
        ->and(fn () => (new PriceCalculator())->quote(rates(), $start, $start->copy()->addDays(367)))->toThrow(PricingRefused::class, 'A rental can last at most 366 days.');
});

test('a plan without rates cannot be priced', function () {
    expect(fn () => priceFor(60, ['hourly_rate' => null, 'daily_rate' => null, 'weekly_rate' => null, 'monthly_rate' => null]))
        ->toThrow(PricingRefused::class, 'The rate plan offers no rates.');
});
