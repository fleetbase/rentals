<?php

namespace Fleetbase\Rentals\Http\Requests\Internal;

use Fleetbase\Http\Requests\FleetbaseRequest;
use Fleetbase\Rentals\Models\Rental;
use Illuminate\Validation\Rule;

/**
 * Validates a new quote. Who and what it points at is checked again by the lifecycle service,
 * against the caller's company.
 */
class RentalRequest extends FleetbaseRequest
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
        return [
            'customer_uuid'         => ['nullable', 'string', 'max:64'],
            'customer_type'         => ['nullable', 'required_with:customer_uuid', Rule::in(array_keys(Rental::CUSTOMER_TYPES))],
            'renter_profile_uuid'   => ['nullable', 'string', 'max:191'],
            'vehicle_uuid'          => [$this->presence(), 'string', 'max:64'],
            'rate_plan_uuid'        => ['nullable', 'string', 'max:191'],
            'pickup_at'             => [$this->presence(), 'date'],
            'return_due_at'         => [$this->presence(), 'date', ...$this->returnRules()],
            'pickup_place_uuid'     => ['nullable', 'string', 'max:64'],
            'return_place_uuid'     => ['nullable', 'string', 'max:64'],
            'deposit_amount'        => ['nullable', 'integer', 'min:0'],
            'external_contract_ref' => ['nullable', 'string', 'max:191'],
            'notes'                 => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'vehicle_uuid.required'          => 'Choose a vehicle.',
            'pickup_at.required'             => 'Choose when the vehicle is picked up.',
            'return_due_at.required'         => 'Choose when the vehicle is due back.',
            'return_due_at.after'            => 'The return must be after the pick-up.',
            'customer_type.required_with'    => 'Choose a contact or a vendor as the customer.',
            'customer_type.in'               => 'The customer must be a Fleet-Ops contact or vendor.',
            'deposit_amount.min'             => 'The deposit cannot be negative.',
        ];
    }

    /**
     * The return must come after the pick-up. A change may send only one of the two dates, so it
     * is checked there by the price calculator instead, which also refuses a rental too long to price.
     */
    protected function returnRules(): array
    {
        return ['after:pickup_at'];
    }
}
