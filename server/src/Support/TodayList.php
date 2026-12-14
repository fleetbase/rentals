<?php

namespace Fleetbase\Rentals\Support;

use Fleetbase\Rentals\Models\Rental;
use Illuminate\Support\Collection;

/**
 * Rentals as the Today screen lists them: just enough to recognise each one and act on it.
 */
class TodayList
{
    /**
     * @param Collection<int, Rental> $rentals
     *
     * @return array<int, array<string, mixed>>
     */
    public static function of(Collection $rentals): array
    {
        return $rentals->map(fn (Rental $rental) => [
            'id'              => $rental->uuid,
            'public_id'       => $rental->public_id,
            'number'          => $rental->number,
            'status'          => $rental->status,
            'customer'        => $rental->customer?->name,
            'renter'          => $rental->renterProfile?->contact?->name,
            'has_renter'      => $rental->renter_profile_uuid !== null,
            'vehicle'         => $rental->vehicle?->display_name ?? $rental->vehicle?->name,
            'plate_number'    => $rental->vehicle?->plate_number,
            'pickup_at'       => $rental->pickup_at?->toIso8601ZuluString(),
            'return_due_at'   => $rental->return_due_at?->toIso8601ZuluString(),
            'picked_up_at'    => $rental->picked_up_at?->toIso8601ZuluString(),
            'licence_warning' => $rental->licenceExpiresBeforeReturn(),
        ])->values()->all();
    }
}
