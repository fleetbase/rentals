<?php

namespace Fleetbase\Rentals\Http\Resources\v1;

use Fleetbase\Http\Resources\FleetbaseResource;
use Fleetbase\Support\Http;

class RentalVehicle extends FleetbaseResource
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        return [
            'id'             => $this->when(Http::isInternalRequest(), $this->uuid, $this->public_id),
            'uuid'           => $this->when(Http::isInternalRequest(), $this->uuid),
            'public_id'      => $this->when(Http::isInternalRequest(), $this->public_id),
            'company_uuid'   => $this->when(Http::isInternalRequest(), $this->company_uuid),
            'vehicle_uuid'   => $this->vehicle_uuid,
            'class'          => $this->class,
            'rate_plan_uuid' => $this->rate_plan_uuid,
            'active'         => (bool) $this->active,
            'notes'          => $this->notes,
            'vehicle'        => $this->vehicleSummary(),
            'rate_plan'      => $this->ratePlanSummary(),
            'meta'           => $this->meta ?? [],
            'created_at'     => $this->created_at,
            'updated_at'     => $this->updated_at,
        ];
    }

    /**
     * What the rental fleet list shows about the Fleet-Ops vehicle. Null when the vehicle
     * has been deleted in Fleet-Ops.
     *
     * @return array<string, mixed>|null
     */
    protected function vehicleSummary(): ?array
    {
        $vehicle = $this->resource->vehicle;
        if (!$vehicle) {
            return null;
        }

        return [
            'uuid'         => $vehicle->uuid,
            'public_id'    => $vehicle->public_id,
            'display_name' => $vehicle->display_name ?? $vehicle->name,
            'plate_number' => $vehicle->plate_number,
            'make'         => $vehicle->make,
            'model'        => $vehicle->model,
            'year'         => $vehicle->year,
            'status'       => $vehicle->status,
            'photo_url'    => $vehicle->photo_url,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function ratePlanSummary(): ?array
    {
        $plan = $this->resource->ratePlan;
        if (!$plan) {
            return null;
        }

        return [
            'uuid'       => $plan->uuid,
            'public_id'  => $plan->public_id,
            'name'       => $plan->name,
            'currency'   => $plan->currency,
            'daily_rate' => $plan->daily_rate,
            'status'     => $plan->status,
        ];
    }
}
