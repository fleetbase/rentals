<?php

namespace Fleetbase\Rentals\Pricing;

/**
 * A rental that cannot be priced. The message is shown to the person who asked.
 */
class PricingRefused extends \RuntimeException
{
    public static function invalidRange(): self
    {
        return new self('The return must be after the pick-up.');
    }

    public static function tooLong(int $days): self
    {
        return new self(sprintf('A rental can last at most %d days.', $days));
    }

    public static function noRates(): self
    {
        return new self('The rate plan offers no rates. Add an hourly, daily, weekly or monthly rate to it.');
    }
}
