<?php

namespace Fleetbase\Rentals\Notifications;

/** A rental on the road is due back soon. */
class RentalReturnDue extends RentalStaffNotice
{
    public static string $name        = 'Rental Return Due';
    public static string $description = 'Notify before a rented vehicle is due back. How long before is set in the Rentals settings.';

    public function title(): string
    {
        return sprintf('Return due: %s, %s', $this->number(), $this->vehicle());
    }

    public function sentence(): string
    {
        return sprintf('%s is due back from %s on %s (rental %s).', ucfirst($this->vehicle()), $this->customer(), $this->when($this->rental->return_due_at), $this->number());
    }

    public function event(): string
    {
        return 'rental.return_due';
    }
}
