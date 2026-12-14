<?php

namespace Fleetbase\Rentals\Pricing;

/**
 * The price of a rental: its lines and totals, the chargeable days and the distance included.
 */
final class PriceQuote
{
    /**
     * @param array<int, PriceLine> $lines
     */
    public function __construct(
        public readonly array $lines,
        public readonly int $hours,
        public readonly int $days,
        public readonly ?int $includedDistance,
        public readonly int $deposit,
        public readonly ?string $currency = null,
    ) {
    }

    public function subtotal(): int
    {
        return array_sum(array_map(fn (PriceLine $line) => $line->amount, $this->lines));
    }

    public function tax(): int
    {
        return array_sum(array_map(fn (PriceLine $line) => $line->tax, $this->lines));
    }

    public function total(): int
    {
        return $this->subtotal() + $this->tax();
    }

    public function toArray(): array
    {
        return [
            'lines'             => array_map(fn (PriceLine $line) => $line->toArray(), $this->lines),
            'hours'             => $this->hours,
            'days'              => $this->days,
            'included_distance' => $this->includedDistance,
            'subtotal'          => $this->subtotal(),
            'tax'               => $this->tax(),
            'total'             => $this->total(),
            'deposit'           => $this->deposit,
            'currency'          => $this->currency,
        ];
    }
}
