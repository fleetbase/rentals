<?php

namespace Fleetbase\Rentals\Http\Requests\Internal;

use Fleetbase\Http\Requests\FleetbaseRequest;
use Illuminate\Validation\Rule;

/**
 * Validates adding a Fleet-Ops vehicle to the rental fleet, or changing it.
 */
class RentalVehicleRequest extends FleetbaseRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function presence(): string
    {
        return 'required';
    }

    public function rules(): array
    {
        $company = session('company');

        return [
            'vehicle_uuid'   => [$this->presence(), 'string', Rule::exists('vehicles', 'uuid')->where('company_uuid', $company)->whereNull('deleted_at')],
            'class'          => ['nullable', 'string', 'max:100'],
            'rate_plan_uuid' => ['nullable', 'string', Rule::exists('rental_rate_plans', 'uuid')->where('company_uuid', $company)->whereNull('deleted_at')],
            'active'         => ['sometimes', 'boolean'],
            'notes'          => ['nullable', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'vehicle_uuid.exists'   => 'That vehicle was not found in Fleet-Ops.',
            'rate_plan_uuid.exists' => 'That rate plan was not found.',
        ];
    }
}
