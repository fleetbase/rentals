<?php

namespace Fleetbase\Rentals\Events;

use Fleetbase\Rentals\Models\Rental;

/**
 * The vehicle went out: the check-out is saved, the agreement stored and the rental active.
 * Dispatched after the transaction commits.
 */
class RentalCheckedOut
{
    public function __construct(public readonly Rental $rental)
    {
    }
}
