<?php

namespace Fleetbase\Rentals\Http\Filter;

use Fleetbase\Http\Filter\Filter;

class RentalRatePlanFilter extends Filter
{
    public function queryForInternal(): void
    {
        $this->builder->where('company_uuid', $this->session->get('company'));
    }

    public function query(?string $searchQuery): void
    {
        $this->builder->where(function ($query) use ($searchQuery) {
            $query->where('name', 'like', '%' . $searchQuery . '%')->orWhere('public_id', 'like', '%' . $searchQuery . '%');
        });
    }

    public function status(?string $status): void
    {
        $this->builder->where('status', $status);
    }

    public function currency(?string $currency): void
    {
        $this->builder->where('currency', strtoupper((string) $currency));
    }
}
