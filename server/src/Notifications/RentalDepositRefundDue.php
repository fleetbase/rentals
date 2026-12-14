<?php

namespace Fleetbase\Rentals\Notifications;

use Fleetbase\Rentals\Support\Money;

/** A deposit is still held after the date it should have gone back. */
class RentalDepositRefundDue extends RentalStaffNotice
{
    public static string $name        = 'Rental Deposit Refund Due';
    public static string $description = 'Notify when a deposit is still held on the date it should be refunded. The number of days after the return is set in the Rentals settings.';

    public function title(): string
    {
        return sprintf('Deposit to refund: %s', $this->number());
    }

    public function sentence(): string
    {
        return sprintf(
            '%s of the deposit on rental %s for %s is still held. It was due back by %s. Refund it, or record why it is kept.',
            Money::format($this->rental->depositHeld(), $this->rental->currency),
            $this->number(),
            $this->customer(),
            $this->when($this->rental->deposit_refund_due_at, false)
        );
    }

    public function event(): string
    {
        return 'rental.deposit_refund_due';
    }
}
