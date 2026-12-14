<?php

namespace Fleetbase\Rentals\Listeners;

use Fleetbase\Rentals\Events\RentalCheckedOut;
use Fleetbase\Rentals\Notifications\RentalAgreementSigned;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Emails the signed agreement to the customer once the vehicle has gone out. A customer without
 * an email address gets nothing, and a mail failure never undoes the check-out.
 */
class SendRentalAgreement
{
    public function handle(RentalCheckedOut $event): void
    {
        $rental = $event->rental;
        $email  = $rental->customer?->email;
        if (!$rental->agreement_file_uuid || !is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        try {
            Notification::route('mail', $email)->notify(new RentalAgreementSigned($rental));
        } catch (\Throwable $e) {
            Log::warning('Rentals: the agreement email could not be sent.', ['rental' => $rental->uuid, 'error' => $e->getMessage()]);
        }
    }
}
