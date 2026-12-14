<?php

namespace Fleetbase\Rentals\Notifications;

/** A reserved rental's pick-up is coming up. */
class RentalPickupDue extends RentalStaffNotice
{
    public static string $name        = 'Rental Pick-up Due';
    public static string $description = 'Notify before a reserved rental is due to be picked up. How long before is set in the Rentals settings.';

    public function title(): string
    {
        return sprintf('Pick-up due: %s, %s', $this->number(), $this->vehicle());
    }

    public function sentence(): string
    {
        return sprintf('%s collects %s for rental %s on %s. Have the vehicle ready for check-out.', ucfirst($this->customer()), $this->vehicle(), $this->number(), $this->when($this->rental->pickup_at));
    }

    public function event(): string
    {
        return 'rental.pickup_due';
    }
}
