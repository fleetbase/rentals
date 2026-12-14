<?php

namespace Fleetbase\Rentals\Http\Resources\v1;

use Fleetbase\Http\Resources\FleetbaseResource;
use Fleetbase\Support\Http;

class RentalBooking extends FleetbaseResource
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        return [
            'id'           => $this->when(Http::isInternalRequest(), $this->uuid, $this->public_id),
            'uuid'         => $this->when(Http::isInternalRequest(), $this->uuid),
            'public_id'    => $this->when(Http::isInternalRequest(), $this->public_id),
            'company_uuid' => $this->when(Http::isInternalRequest(), $this->company_uuid),
            'vehicle_uuid' => $this->vehicle_uuid,
            'starts_at'    => $this->starts_at?->toIso8601ZuluString(),
            'ends_at'      => $this->ends_at?->toIso8601ZuluString(),
            'kind'         => $this->kind,
            'status'       => $this->status,
            'rental_uuid'  => $this->rental_uuid,
            'rental'       => $this->rentalSummary(),
            'reason'       => $this->reason,
            'meta'         => $this->meta ?? [],
            'created_at'   => $this->created_at,
            'updated_at'   => $this->updated_at,
        ];
    }

    /**
     * What the calendar writes on a rental's bar: its number and customer.
     *
     * @return array<string, mixed>|null
     */
    protected function rentalSummary(): ?array
    {
        $rental = $this->resource->rental_uuid ? $this->resource->rental : null;
        if (!$rental) {
            return null;
        }

        return [
            'id'            => Http::isInternalRequest() ? $rental->uuid : $rental->public_id,
            'public_id'     => $rental->public_id,
            'number'        => $rental->number,
            'status'        => $rental->status,
            'customer_name' => $rental->customer?->name,
        ];
    }
}
