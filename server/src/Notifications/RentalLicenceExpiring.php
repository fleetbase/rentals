<?php

namespace Fleetbase\Rentals\Notifications;

/** A confirmed rental's renter has a driving licence that runs out before the return. */
class RentalLicenceExpiring extends RentalStaffNotice
{
    public static string $name        = 'Rental Licence Expires Before Return';
    public static string $description = "Notify when a rental is confirmed and the renter's driving licence runs out before the vehicle is due back.";

    public function title(): string
    {
        return sprintf('Licence runs out during %s', $this->number());
    }

    public function sentence(): string
    {
        $expires = $this->rental->renterProfile?->licence_expires_at;

        return sprintf(
            "The renter's driving licence runs out on %s, before %s is due back on %s. Check a renewed licence at check-out.",
            $expires ? $expires->format('j M Y') : 'an earlier date',
            $this->vehicle(),
            $this->when($this->rental->return_due_at)
        );
    }

    public function event(): string
    {
        return 'rental.licence_expiring';
    }
}
