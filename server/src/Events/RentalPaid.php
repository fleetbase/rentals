<?php

namespace Fleetbase\Rentals\Events;

use Fleetbase\Rentals\Models\Rental;

/**
 * Every invoice of a closed rental is paid.
 */
class RentalPaid
{
    public function __construct(public readonly Rental $rental)
    {
    }
}
