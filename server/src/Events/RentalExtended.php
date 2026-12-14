<?php

namespace Fleetbase\Rentals\Events;

use Fleetbase\Rentals\Models\Rental;

/**
 * An active rental's return time moved: its booking moved under the overlap check and the price was worked out again.
 */
class RentalExtended
{
    public function __construct(public readonly Rental $rental)
    {
    }
}
