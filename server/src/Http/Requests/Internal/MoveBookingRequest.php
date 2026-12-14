<?php

namespace Fleetbase\Rentals\Http\Requests\Internal;

/**
 * Validates moving or resizing a booking: new times, and optionally another vehicle.
 */
class MoveBookingRequest extends BlockBookingRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'vehicle_uuid' => ['sometimes', 'string'],
        ]);
    }
}
