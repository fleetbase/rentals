<?php

namespace Fleetbase\Rentals\Notifications;

use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Notifications\Concerns\DescribesRental;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Reminds the customer when the vehicle is due back. */
class RentalReturnReminder extends Notification implements ShouldQueue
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
        $company = $this->companyName();

        return (new MailMessage())
            ->from(config('mail.from.address'), $company)
            ->subject(sprintf('%s is due back %s', ucfirst($this->vehicle()), $this->when($this->rental->return_due_at, false)))
            ->greeting(sprintf('Hello %s,', $this->rental->customer?->name ?? ''))
            ->line(sprintf('This is a reminder that %s from rental %s is due back on %s.', $this->vehicle(), $this->number(), $this->when($this->rental->return_due_at)))
            ->line(sprintf('If you need it for longer, contact %s before then.', $company));
    }
}
