<?php

namespace Fleetbase\Rentals\Pricing;

use Carbon\CarbonInterface;

/**
 * The lines a check-in adds on top of the rental price: distance over the allowance, a late
 * return, fuel missing and chargeable damage. A pure class: it reads only what it is given.
 *
 * Fuel is read in eighths of a tank, the way rental forms record it, and kept as a percentage.
 */
class ReturnCharges
{
    public const EIGHTH = 12.5;

    public function __construct(protected PriceCalculator $calculator = new PriceCalculator())
    {
    }

    /**
     * @param array<string, mixed>              $rates           the rates the rental was confirmed with
     * @param array{odometer: ?int, fuel: ?int} $out             readings at check-out
     * @param array{odometer: ?int, fuel: ?int} $in              readings at check-in
     * @param array<int, array<string, mixed>>  $damages         new damage: area, estimated_cost, chargeable
     * @param int                               $refuelPerEighth the company's refuelling charge, minor units (0: none)
     *
     * @return array<int, PriceLine>
     */
    public function lines(
        array $rates,
        CarbonInterface $pickupAt,
        CarbonInterface $dueAt,
        CarbonInterface $returnedAt,
        ?int $includedDistance,
        array $out,
        array $in,
        int $graceMinutes,
        int $refuelPerEighth = 0,
        array $damages = [],
    ): array {
        $taxRate = (float) ($rates['tax_rate'] ?? 0);

        return array_values(array_filter([
            $this->excessDistance($rates, $includedDistance, $out['odometer'] ?? null, $in['odometer'] ?? null, $taxRate),
            $this->late($rates, $pickupAt, $dueAt, $returnedAt, $graceMinutes, $taxRate),
            $this->fuel($out['fuel'] ?? null, $in['fuel'] ?? null, $refuelPerEighth, $taxRate),
            ...$this->damage($damages, $taxRate),
        ]));
    }

    /** Distance driven beyond the allowance, at the plan's excess rate. Unlimited plans add nothing. */
    public function excessDistance(array $rates, ?int $includedDistance, ?int $odometerOut, ?int $odometerIn, float $taxRate): ?PriceLine
    {
        $rate = (int) ($rates['excess_distance_rate'] ?? 0);
        if ($includedDistance === null || $rate <= 0 || $odometerOut === null || $odometerIn === null) {
            return null;
        }

        $excess = ($odometerIn - $odometerOut) - $includedDistance;
        if ($excess <= 0) {
            return null;
        }

        $unit = (string) ($rates['distance_unit'] ?? 'km');

        return PriceLine::make('excess_distance', $unit, $excess, $rate, $taxRate, sprintf('%d %s over the allowance', $excess, $unit));
    }

    /**
     * A return after the due time and its grace period. With a late fee the hours late are charged
     * at it; without one the rental is priced again to the return and the difference is charged.
     */
    public function late(array $rates, CarbonInterface $pickupAt, CarbonInterface $dueAt, CarbonInterface $returnedAt, int $graceMinutes, float $taxRate): ?PriceLine
    {
        $minutesLate = intdiv($returnedAt->getTimestamp() - $dueAt->getTimestamp(), 60);
        if ($minutesLate <= $graceMinutes) {
            return null;
        }

        $fee = (int) ($rates['late_fee_per_hour'] ?? 0);
        if ($fee > 0) {
            $hours = (int) ceil($minutesLate / 60);

            return PriceLine::make('late', 'hour', $hours, $fee, $taxRate, sprintf('Late return, %d %s', $hours, $hours === 1 ? 'hour' : 'hours'));
        }

        $booked   = $this->calculator->quote($rates, $pickupAt, $dueAt, $graceMinutes, $taxRate)->subtotal();
        $returned = $this->calculator->quote($rates, $pickupAt, $returnedAt, $graceMinutes, $taxRate)->subtotal();
        if ($returned <= $booked) {
            return null;
        }

        return PriceLine::make('late', 'return', 1, $returned - $booked, $taxRate, 'Late return, priced to the return time');
    }

    /** Eighths of a tank missing at the return, at the company's refuelling charge. */
    public function fuel(?int $fuelOut, ?int $fuelIn, int $perEighth, float $taxRate): ?PriceLine
    {
        if ($perEighth <= 0 || $fuelOut === null || $fuelIn === null) {
            return null;
        }

        $eighths = (int) round(($fuelOut - $fuelIn) / self::EIGHTH);
        if ($eighths <= 0) {
            return null;
        }

        return PriceLine::make('fuel', 'eighth', $eighths, $perEighth, $taxRate, sprintf('Refuelling, %d/8 of a tank', $eighths));
    }

    /**
     * New chargeable damage with an estimated cost, one line each.
     *
     * @param array<int, array<string, mixed>> $damages
     *
     * @return array<int, PriceLine>
     */
    public function damage(array $damages, float $taxRate): array
    {
        $lines = [];
        foreach ($damages as $damage) {
            $cost = (int) ($damage['estimated_cost'] ?? 0);
            if (!($damage['chargeable'] ?? false) || $cost <= 0) {
                continue;
            }

            $area    = trim((string) ($damage['area'] ?? ''));
            $lines[] = PriceLine::make('damage', 'repair', 1, $cost, $taxRate, $area === '' ? 'Damage' : 'Damage: ' . $area);
        }

        return $lines;
    }

    /** A fuel reading in eighths, as a percentage of the tank. */
    public static function eighthsToPercent(int $eighths): int
    {
        return (int) round(max(0, min(8, $eighths)) * self::EIGHTH);
    }
}
