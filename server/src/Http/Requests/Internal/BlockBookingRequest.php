<?php

namespace Fleetbase\Rentals\Http\Requests\Internal;

use Fleetbase\Http\Requests\FleetbaseRequest;

/**
 * Validates the shape of a new block. Whether the vehicle is in the fleet and free is
 * decided by the booking service, under the vehicle's lock.
 */
class BlockBookingRequest extends FleetbaseRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'vehicle_uuid' => ['required', 'string'],
            'starts_at'    => ['required', 'date'],
            'ends_at'      => ['required', 'date', 'after:starts_at'],
            'reason'       => ['nullable', 'string', 'max:191'],
        ];
    }

    public function messages(): array
    {
        return [
            'ends_at.after' => 'The end must be after the start.',
        ];
    }
}
