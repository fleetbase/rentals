<?php

namespace Fleetbase\Rentals\Events;

use Fleetbase\Rentals\Models\Rental;

/**
 * The vehicle came back: the check-in is saved, its charges added and the vehicle freed.
 * Dispatched after the transaction commits.
 */
class RentalCheckedIn
{
    public function __construct(public readonly Rental $rental)
    {
    }
}
