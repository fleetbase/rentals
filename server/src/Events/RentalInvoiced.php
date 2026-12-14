<?php

namespace Fleetbase\Rentals\Events;

use Fleetbase\Rentals\Models\Rental;

/**
 * An invoice was raised for the charges so far, before the rental closes (payment up front). Dispatched after the transaction commits.
 */
class RentalInvoiced
{
    public function __construct(public readonly Rental $rental)
    {
    }
}
