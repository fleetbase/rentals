<?php

namespace Fleetbase\Rentals\Http\Requests\Internal;

use Fleetbase\Http\Requests\FleetbaseRequest;
use Fleetbase\Rentals\Models\RentalRenterProfile;
use Illuminate\Validation\Rule;

/**
 * Validates a renter's licence and identity details.
 */
class RenterProfileRequest extends FleetbaseRequest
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
            'contact_uuid'       => [$this->presence(), 'string', Rule::exists('contacts', 'uuid')->where('company_uuid', session('company'))->whereNull('deleted_at')],
            'licence_number'     => ['nullable', 'string', 'max:64'],
            'licence_country'    => ['nullable', 'string', 'size:2'],
            'licence_class'      => ['nullable', 'string', 'max:32'],
            'licence_expires_at' => ['nullable', 'date'],
            'date_of_birth'      => ['nullable', 'date', 'before:today'],
            'id_document_type'   => ['nullable', Rule::in(RentalRenterProfile::ID_DOCUMENT_TYPES)],
            'id_number'          => ['nullable', 'string', 'max:64'],
            'verified'           => ['sometimes', 'boolean'],
            'notes'              => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'contact_uuid.required' => 'Choose the contact this licence belongs to.',
            'contact_uuid.exists'   => 'That contact was not found in Fleet-Ops.',
            'licence_country.size'  => 'Choose the country that issued the licence.',
            'date_of_birth.before'  => 'The date of birth must be in the past.',
            'id_document_type.in'   => 'Choose passport, national ID, residence permit or other as the identity document.',
        ];
    }
}
