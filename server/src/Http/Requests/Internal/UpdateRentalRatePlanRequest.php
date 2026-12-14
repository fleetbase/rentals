<?php

namespace Fleetbase\Rentals\Http\Requests\Internal;

use Fleetbase\Rentals\Models\RentalRatePlan;

/**
 * Validates a rate plan on update: every field is optional, the same limits apply, and
 * the plan must still have a price afterwards.
 */
class UpdateRentalRatePlanRequest extends RentalRatePlanRequest
{
    protected function presence(): string
    {
        return 'sometimes';
    }

    protected function currentRates(): array
    {
        $id   = $this->route('id');
        $plan = $id ? RentalRatePlan::where('company_uuid', session('company'))
            ->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))
            ->first() : null;

        return $plan ? $plan->only(RentalRatePlan::RATE_UNITS) : [];
    }
}
