<?php

namespace Fleetbase\Rentals\Http\Requests\Internal;

/**
 * Validates a change to a rental fleet vehicle. The Fleet-Ops vehicle itself cannot be
 * changed: the controller drops `vehicle_uuid` before saving.
 */
class UpdateRentalVehicleRequest extends RentalVehicleRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['vehicle_uuid']);

        return $rules;
    }
}
