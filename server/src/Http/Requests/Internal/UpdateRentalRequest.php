<?php

namespace Fleetbase\Rentals\Http\Requests\Internal;

/**
 * Validates a change to a quote or a reserved rental: every field is optional.
 */
class UpdateRentalRequest extends RentalRequest
{
    protected function presence(): string
    {
        return 'sometimes';
    }

    protected function returnRules(): array
    {
        return [];
    }
}
