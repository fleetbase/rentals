<?php

namespace Fleetbase\Rentals\Http\Filter;

use Fleetbase\Http\Filter\Filter;

class RentalVehicleFilter extends Filter
{
    public function queryForInternal(): void
    {
        $this->builder->where('company_uuid', $this->session->get('company'))->with(['vehicle', 'ratePlan']);
    }

    /** Search by class or by the Fleet-Ops vehicle's name, plate or public id. */
    public function query(?string $searchQuery): void
    {
        $like = '%' . $searchQuery . '%';

        $this->builder->where(function ($query) use ($like) {
            $query->where('class', 'like', $like)->orWhereHas('vehicle', function ($vehicle) use ($like) {
                $vehicle->where('name', 'like', $like)->orWhere('plate_number', 'like', $like)->orWhere('public_id', 'like', $like);
            });
        });
    }

    public function class(?string $class): void
    {
        $this->builder->where('class', $class);
    }

    public function ratePlan(?string $ratePlan): void
    {
        $this->builder->where('rate_plan_uuid', $ratePlan);
    }

    public function active($active): void
    {
        $this->builder->where('active', filter_var($active, FILTER_VALIDATE_BOOLEAN));
    }
}
