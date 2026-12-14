<?php

namespace Fleetbase\Rentals\Http\Filter;

use Fleetbase\Http\Filter\Filter;
use Fleetbase\Rentals\Models\RentalBooking;
use Illuminate\Support\Carbon;

/**
 * What the calendar asks for: the bookings that hold a vehicle within a window of time.
 * Released bookings are left out unless a status is asked for.
 */
class RentalBookingFilter extends Filter
{
    public function queryForInternal(): void
    {
        $this->builder->where('company_uuid', $this->session->get('company'))->with(['rental.customer']);

        if (!$this->request->filled('status')) {
            $this->builder->holding();
        }
    }

    /** Bookings that end after this time. */
    public function from(?string $from): void
    {
        if ($time = $this->time($from)) {
            $this->builder->where('ends_at', '>', $time);
        }
    }

    /** Bookings that start before this time. */
    public function to(?string $to): void
    {
        if ($time = $this->time($to)) {
            $this->builder->where('starts_at', '<', $time);
        }
    }

    /** One vehicle, or several separated by commas. */
    public function vehicle(string|array|null $vehicle): void
    {
        $this->builder->whereIn('vehicle_uuid', is_array($vehicle) ? $vehicle : explode(',', (string) $vehicle));
    }

    public function kind(?string $kind): void
    {
        $this->builder->where('kind', $kind);
    }

    /** One status, or several separated by commas. */
    public function status(string|array|null $status): void
    {
        $statuses = is_array($status) ? $status : explode(',', (string) $status);

        $this->builder->whereIn('status', array_intersect($statuses, [...RentalBooking::HOLDING, RentalBooking::STATUS_RELEASED]));
    }

    protected function time(?string $value): ?Carbon
    {
        try {
            return $value ? Carbon::parse($value)->utc() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
