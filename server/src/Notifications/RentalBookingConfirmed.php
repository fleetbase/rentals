<?php

namespace Fleetbase\Rentals\Notifications;

use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Notifications\Concerns\DescribesRental;
use Fleetbase\Rentals\Support\Money;
use Fleetbase\Rentals\Support\RentalSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the customer the rental is booked: the dates, the vehicle, the price so far and the
 * terms they will sign at pick-up.
 */
class RentalBookingConfirmed extends Notification implements ShouldQueue
{
    use Queueable;
    use DescribesRental;

    public function __construct(public Rental $rental)
    {
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $rental  = $this->rental;
        $company = $this->companyName();

        $message = (new MailMessage())
            ->from(config('mail.from.address'), $company)
            ->subject(sprintf('Your rental %s with %s is confirmed', $this->number(), $company))
            ->greeting(sprintf('Hello %s,', $rental->customer?->name ?? ''))
            ->line(sprintf('Your rental %s is confirmed.', $this->number()))
            ->line('Vehicle: ' . $this->vehicle())
            ->line('Pick-up: ' . $this->when($rental->pickup_at))
            ->line('Return: ' . $this->when($rental->return_due_at));

        if ((int) $rental->estimated_total > 0) {
            $message->line('Estimated price: ' . Money::format((int) $rental->estimated_total, $rental->currency) . '. The final amount is worked out when the vehicle comes back.');
        }

        if ((int) $rental->deposit_amount > 0) {
            $message->line('Deposit: ' . Money::format((int) $rental->deposit_amount, $rental->currency) . ', refunded after the return.');
        }

        $message->line('Bring your driving licence when you collect the vehicle.');

        $terms = RentalSettings::forCompany($rental->company_uuid)['agreement_terms'] ?? '';
        if ($terms !== '') {
            $message->line('You will sign these terms at pick-up:');
            foreach (preg_split('/\R/', $terms) as $line) {
                if (trim($line) !== '') {
                    $message->line(trim($line));
                }
            }
        }

        return $message;
    }
}
