<?php

namespace Fleetbase\Rentals\Notifications;

/** A rented vehicle is late back, past the grace period. */
class RentalReturnOverdue extends RentalStaffNotice
{
    public static string $name        = 'Rental Return Overdue';
    public static string $description = 'Notify once when a rented vehicle is not back by its return time and the grace period has passed.';

    public function title(): string
    {
        return sprintf('Overdue: %s, %s', $this->number(), $this->vehicle());
    }

    public function sentence(): string
    {
        return sprintf('%s was due back from %s on %s and has not been checked in. Contact the customer, or move the return time if it was agreed.', ucfirst($this->vehicle()), $this->customer(), $this->when($this->rental->return_due_at));
    }

    public function event(): string
    {
        return 'rental.return_overdue';
    }
}
