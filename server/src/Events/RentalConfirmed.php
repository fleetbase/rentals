<?php

namespace Fleetbase\Rentals\Events;

use Fleetbase\Rentals\Models\Rental;

/**
 * A quote became a reservation: the vehicle is booked and the rental has its number.
 * Dispatched after the transaction commits.
 */
class RentalConfirmed
{
    public function __construct(public readonly Rental $rental)
    {
    }
}
