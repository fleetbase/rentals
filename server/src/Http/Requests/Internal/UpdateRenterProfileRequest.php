<?php

namespace Fleetbase\Rentals\Http\Requests\Internal;

/**
 * Validates a change to a renter profile. Which contact it belongs to cannot change.
 */
class UpdateRenterProfileRequest extends RenterProfileRequest
{
    protected function presence(): string
    {
        return 'sometimes';
    }
}
