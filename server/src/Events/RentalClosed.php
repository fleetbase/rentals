<?php

namespace Fleetbase\Rentals\Events;

use Fleetbase\Rentals\Models\Rental;

/**
 * The rental is closed: its invoice is raised, or its statement issued, and the deposit decided. Dispatched after the transaction commits.
 */
class RentalClosed
{
    public function __construct(public readonly Rental $rental)
    {
    }
}
