<?php

namespace Fleetbase\Rentals\Http\Filter;

use Fleetbase\Http\Filter\Filter;
use Fleetbase\Rentals\Models\Rental;

class RentalFilter extends Filter
{
    public function queryForInternal(): void
    {
        $this->builder->where('company_uuid', $this->session->get('company'))->with(['customer', 'vehicle', 'ratePlan', 'renterProfile.contact']);
    }

    /** Search by number, by the customer's name or by the vehicle's name or plate. */
    public function query(?string $searchQuery): void
    {
        $like = '%' . $searchQuery . '%';
        $this->builder->where(function ($query) use ($like) {
            $query->where('number', 'like', $like)
                ->orWhere('public_id', 'like', $like)
                ->orWhereHas('vehicle', fn ($vehicle) => $vehicle->where('name', 'like', $like)->orWhere('plate_number', 'like', $like))
                ->orWhereHasMorph('customer', array_unique(array_values(Rental::CUSTOMER_TYPES)), fn ($customer) => $customer->where('name', 'like', $like));
        });
    }

    /** One status, or several separated by commas. */
    public function status(?string $status): void
    {
        $statuses = array_values(array_intersect(array_map('trim', explode(',', (string) $status)), Rental::STATUSES));
        if ($statuses) {
            $this->builder->whereIn('status', $statuses);
        }
    }

    public function vehicle(?string $vehicle): void
    {
        $this->builder->where('vehicle_uuid', $vehicle);
    }

    public function customer(?string $customer): void
    {
        $this->builder->where('customer_uuid', $customer);
    }

    public function renterProfile(?string $profile): void
    {
        $this->builder->where('renter_profile_uuid', $profile);
    }
}
