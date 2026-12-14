<?php

namespace Fleetbase\Rentals\Events;

use Fleetbase\Rentals\Models\Rental;

/**
 * A quote or reservation was cancelled, or a reservation was marked as a no-show. The vehicle is free again.
 */
class RentalCancelled
{
    public function __construct(public readonly Rental $rental)
    {
    }
}
