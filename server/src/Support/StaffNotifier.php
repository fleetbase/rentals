<?php

namespace Fleetbase\Rentals\Support;

use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Support\NotificationRegistry;

/**
 * Sends a staff notice to the people the rental's company chose for it under
 * Settings › Notifications. A seam, so tests can record notices instead.
 */
class StaffNotifier
{
    /**
     * @param class-string<\Fleetbase\Rentals\Notifications\RentalStaffNotice> $notice
     */
    public function notify(string $notice, Rental $rental): void
    {
        NotificationRegistry::notify($notice, $rental);
    }
}
