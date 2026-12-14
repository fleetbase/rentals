<?php

namespace Fleetbase\Rentals\Notifications;

use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Notifications\Concerns\DescribesRental;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A notice to rental staff, in the console and by email. Who gets each one is chosen per
 * company under Settings › Notifications, where every notice is listed with its description.
 */
abstract class RentalStaffNotice extends Notification implements ShouldQueue
{
    use Queueable;
    use DescribesRental;

    public static string $package = 'rentals';

    public function __construct(public Rental $rental)
    {
    }

    /** The short line shown in the notification tray and the email subject. */
    abstract public function title(): string;

    /** What happened and what to do, in one or two sentences. */
    abstract public function sentence(): string;

    /** The event name kept with the stored notification. */
    abstract public function event(): string;

    public function via($notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject($this->title())
            ->line($this->sentence())
            ->action('Open the rental', $this->rentalUrl())
            ->line('You get this because you are chosen for it in Settings › Notifications.');
    }

    public function toArray($notifiable): array
    {
        return [
            'event'       => $this->event(),
            'title'       => $this->title(),
            'message'     => $this->sentence(),
            'rental_uuid' => $this->rental->uuid,
            'id'          => $this->rental->uuid,
            'type'        => 'rental',
            'number'      => $this->number(),
        ];
    }
}
