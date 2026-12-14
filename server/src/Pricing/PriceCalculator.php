<?php

namespace Fleetbase\Rentals\Pricing;

use Carbon\CarbonInterface;

/**
 * Prices a rental from its rates and dates. Pure: no database, no settings, no clock.
 *
 * - The time is counted in whole hours from pick-up. Minutes past the last whole hour are not
 *   charged when they fall within the grace period; otherwise they count as another hour.
 * - The hours are covered by months (30 days), weeks, days and hours, whichever mix of the
 *   offered units costs least. Covering more time than booked is allowed, which is what caps
 *   hours at the daily rate and days at the weekly rate. On a tie the larger unit wins.
 * - Tax is one rate per line, added on top of the price, rounded half up in minor units.
 *
 * Every amount is an integer in the currency's minor units, so a currency with no decimals
 * needs nothing special.
 */
class PriceCalculator
{
    /** The units, largest first, with their length in hours and the rate that prices them. */
    public const UNITS = [
        'month' => ['hours' => 720, 'rate' => 'monthly_rate'],
        'week'  => ['hours' => 168, 'rate' => 'weekly_rate'],
        'day'   => ['hours' => 24, 'rate' => 'daily_rate'],
        'hour'  => ['hours' => 1, 'rate' => 'hourly_rate'],
    ];

    /** The longest rental priced, in days. Longer agreements are leases (version 2). */
    public const MAX_DAYS = 366;

    /**
     * @param array<string, mixed> $rates hourly_rate, daily_rate, weekly_rate, monthly_rate (null when not offered),
     *                                    included_distance_per_day (null for unlimited) and deposit_amount
     */
    public function quote(array $rates, CarbonInterface $start, CarbonInterface $end, int $graceMinutes = 0, float $taxRate = 0.0): PriceQuote
    {
        $minutes = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
        if ($minutes <= 0) {
            throw PricingRefused::invalidRange();
        }

        if ($minutes > self::MAX_DAYS * 1440) {
            throw PricingRefused::tooLong(self::MAX_DAYS);
        }

        $hours = $this->chargeableHours($minutes, $graceMinutes);
        $units = $this->cheapestUnits($rates, $hours);

        $lines = [];
        foreach ($units as $unit => $quantity) {
            $unitPrice = (int) $rates[self::UNITS[$unit]['rate']];
            $lines[]   = PriceLine::make('base', $unit, $quantity, $unitPrice, $taxRate);
        }

        $days     = max(1, (int) ceil($hours / 24));
        $perDay   = $rates['included_distance_per_day'] ?? null;
        $included = $perDay === null ? null : (int) $perDay * $days;

        return new PriceQuote($lines, $hours, $days, $included, (int) ($rates['deposit_amount'] ?? 0), $rates['currency'] ?? null);
    }

    /** Whole hours to charge for this many minutes, never less than one. */
    public function chargeableHours(int $minutes, int $graceMinutes = 0): int
    {
        $hours = intdiv($minutes, 60);
        $extra = $minutes % 60;

        if ($extra > max(0, $graceMinutes)) {
            $hours++;
        }

        return max(1, $hours);
    }

    /**
     * The cheapest mix of the offered units covering at least this many hours.
     *
     * @return array<string, int> unit => quantity, largest unit first, without zero quantities
     */
    public function cheapestUnits(array $rates, int $hours): array
    {
        $offered = array_filter(self::UNITS, fn (array $unit) => isset($rates[$unit['rate']]) && $rates[$unit['rate']] !== '');
        if (!$offered) {
            throw PricingRefused::noRates();
        }

        // cost[h]: least cost to cover h hours; choice[h]: the unit that achieves it.
        $cost   = [0 => 0];
        $choice = [];
        for ($h = 1; $h <= $hours; $h++) {
            foreach ($offered as $name => $unit) {
                $candidate = (int) $rates[$unit['rate']] + $cost[max(0, $h - $unit['hours'])];
                if (!isset($cost[$h]) || $candidate < $cost[$h]) {
                    $cost[$h]   = $candidate;
                    $choice[$h] = $name;
                }
            }
        }

        $quantities = array_fill_keys(array_keys($offered), 0);
        for ($h = $hours; $h > 0; $h = max(0, $h - self::UNITS[$choice[$h]]['hours'])) {
            $quantities[$choice[$h]]++;
        }

        return array_filter($quantities);
    }
}
