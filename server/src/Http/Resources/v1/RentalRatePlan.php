<?php

namespace Fleetbase\Rentals\Http\Resources\v1;

use Fleetbase\Http\Resources\FleetbaseResource;
use Fleetbase\Support\Http;

class RentalRatePlan extends FleetbaseResource
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        return [
            'id'                        => $this->when(Http::isInternalRequest(), $this->uuid, $this->public_id),
            'uuid'                      => $this->when(Http::isInternalRequest(), $this->uuid),
            'public_id'                 => $this->when(Http::isInternalRequest(), $this->public_id),
            'company_uuid'              => $this->when(Http::isInternalRequest(), $this->company_uuid),
            'name'                      => $this->name,
            'description'               => $this->description,
            'currency'                  => $this->currency,
            'hourly_rate'               => $this->hourly_rate,
            'daily_rate'                => $this->daily_rate,
            'weekly_rate'               => $this->weekly_rate,
            'monthly_rate'              => $this->monthly_rate,
            'included_distance_per_day' => $this->included_distance_per_day,
            'distance_unit'             => $this->distance_unit,
            'excess_distance_rate'      => $this->excess_distance_rate,
            'deposit_amount'            => $this->deposit_amount,
            'tax_rate'                  => $this->tax_rate,
            'grace_minutes'             => $this->grace_minutes,
            'late_fee_per_hour'         => $this->late_fee_per_hour,
            'status'                    => $this->status,
            'meta'                      => $this->meta ?? [],
            'created_at'                => $this->created_at,
            'updated_at'                => $this->updated_at,
        ];
    }
}
