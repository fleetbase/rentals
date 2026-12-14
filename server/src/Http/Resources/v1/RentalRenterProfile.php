<?php

namespace Fleetbase\Rentals\Http\Resources\v1;

use Fleetbase\Http\Resources\FleetbaseResource;
use Fleetbase\Rentals\Support\Permissions;
use Fleetbase\Support\Http;

class RentalRenterProfile extends FleetbaseResource
{
    /**
     * The identity number is never sent: only its last four characters, and only to someone
     * who may view documents.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        $profile      = $this->resource;
        $mayView      = app(Permissions::class)->allows('rentals view-documents rental-renter-profile');
        $contact      = $profile->contact;

        return [
            'id'                 => $this->when(Http::isInternalRequest(), $profile->uuid, $profile->public_id),
            'uuid'               => $this->when(Http::isInternalRequest(), $profile->uuid),
            'public_id'          => $this->when(Http::isInternalRequest(), $profile->public_id),
            'company_uuid'       => $this->when(Http::isInternalRequest(), $profile->company_uuid),
            'contact_uuid'       => $profile->contact_uuid,
            'contact'            => $contact ? ['uuid' => $contact->uuid, 'public_id' => $contact->public_id, 'name' => $contact->name, 'email' => $contact->email, 'phone' => $contact->phone] : null,
            'licence_number'     => $profile->licence_number,
            'licence_country'    => $profile->licence_country,
            'licence_class'      => $profile->licence_class,
            'licence_expires_at' => $profile->licence_expires_at?->toDateString(),
            'licence_expired'    => $profile->isLicenceExpired(),
            'date_of_birth'      => $profile->date_of_birth?->toDateString(),
            'id_document_type'   => $profile->id_document_type,
            'id_number_masked'   => $mayView ? $profile->maskedIdNumber() : null,
            'has_id_number'      => $profile->id_number !== null && $profile->id_number !== '',
            'verified'           => $profile->isVerified(),
            'verified_at'        => $profile->verified_at?->toIso8601ZuluString(),
            'documents_count'    => $mayView ? (int) ($profile->documents_count ?? $profile->documents()->count()) : null,
            'can_view_documents' => $mayView,
            'notes'              => $profile->meta['notes'] ?? null,
            'purge_after'        => $profile->purge_after?->toIso8601ZuluString(),
            'meta'               => $profile->meta ?? [],
            'created_at'         => $profile->created_at,
            'updated_at'         => $profile->updated_at,
        ];
    }
}
