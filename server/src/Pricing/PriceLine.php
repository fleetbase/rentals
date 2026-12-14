<?php

namespace Fleetbase\Rentals\Pricing;

/**
 * One priced line: a quantity of a unit at a unit price, with its own tax rate.
 */
final class PriceLine
{
    public function __construct(
        public readonly string $type,
        public readonly string $unit,
        public readonly int $quantity,
        public readonly int $unitPrice,
        public readonly float $taxRate,
        public readonly int $amount,
        public readonly int $tax,
        public readonly ?string $label = null,
    ) {
    }

    /** A line of `$quantity` units. `$label` replaces the description worked out from the unit. */
    public static function make(string $type, string $unit, int $quantity, int $unitPrice, float $taxRate, ?string $label = null): self
    {
        $amount = $quantity * $unitPrice;

        return new self($type, $unit, $quantity, $unitPrice, $taxRate, $amount, self::tax($amount, $taxRate), $label);
    }

    /** Tax on an amount in minor units, rounded half up (away from zero for a negative amount). */
    public static function tax(int $amount, float $taxRate): int
    {
        return (int) round($amount * $taxRate / 100, 0, PHP_ROUND_HALF_UP);
    }

    /** A line description such as "3 days", or the line's own label. */
    public function description(): string
    {
        if ($this->label !== null) {
            return $this->label;
        }

        return $this->quantity . ' ' . $this->unit . ($this->quantity === 1 ? '' : 's');
    }

    public function toArray(): array
    {
        return [
            'type'        => $this->type,
            'unit'        => $this->unit,
            'description' => $this->description(),
            'quantity'    => $this->quantity,
            'unit_price'  => $this->unitPrice,
            'tax_rate'    => $this->taxRate,
            'amount'      => $this->amount,
            'tax'         => $this->tax,
        ];
    }
}
