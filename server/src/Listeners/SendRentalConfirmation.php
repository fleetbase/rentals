<?php

namespace Fleetbase\Rentals\Listeners;

use Fleetbase\Rentals\Events\RentalConfirmed;
use Fleetbase\Rentals\Notifications\RentalBookingConfirmed;
use Fleetbase\Rentals\Notifications\RentalLicenceExpiring;
use Fleetbase\Rentals\Support\RentalSettings;
use Fleetbase\Rentals\Support\StaffNotifier;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * A rental was confirmed: email the customer the booking, when the company sends customer
 * emails, and tell staff when the renter's licence runs out before the return. A failure is
 * logged and never undoes the confirmation.
 */
class SendRentalConfirmation
{
    public function __construct(protected StaffNotifier $staff)
    {
    }

    public function handle(RentalConfirmed $event): void
    {
        $rental = $event->rental;

        $email = $rental->customer?->email;
        if (RentalSettings::forCompany($rental->company_uuid)['email_customers'] && is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            try {
                Notification::route('mail', $email)->notify(new RentalBookingConfirmed($rental));
            } catch (\Throwable $e) {
                Log::warning('Rentals: the booking confirmation email could not be sent.', ['rental' => $rental->uuid, 'error' => $e->getMessage()]);
            }
        }

        if ($rental->licenceExpiresBeforeReturn()) {
            try {
                $this->staff->notify(RentalLicenceExpiring::class, $rental);
            } catch (\Throwable $e) {
                Log::warning('Rentals: the licence notice could not be sent.', ['rental' => $rental->uuid, 'error' => $e->getMessage()]);
            }
        }
    }
}
