<?php

namespace Fleetbase\Rentals\Notifications;

use Fleetbase\Models\Company;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Services\RentalFiles;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The signed rental agreement, emailed to the customer with the PDF attached.
 */
class RentalAgreementSigned extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly Rental $rental)
    {
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $rental   = $this->rental;
        $owner    = Company::query()->where('uuid', $rental->company_uuid)->first();
        $company  = $owner?->name ?: 'Your rental company';
        $timezone = $owner?->timezone ?: 'UTC';
        $number   = $rental->number ?? $rental->public_id;
        $vehicle  = $rental->vehicle?->display_name ?? $rental->vehicle?->name;
        $file     = $rental->agreement;

        $details = implode(' · ', array_filter([
            $vehicle ? 'Vehicle: ' . $vehicle : null,
            $rental->return_due_at ? 'Due back: ' . $rental->return_due_at->copy()->setTimezone($timezone)->format('D j M Y, H:i') . ' (' . $timezone . ')' : null,
        ]));

        $message = (new MailMessage())
            ->from(config('mail.from.address'), $company)
            ->subject(sprintf('Your rental agreement %s from %s', $number, $company))
            ->greeting(sprintf('Hello %s,', $rental->customer?->name ?? ''))
            ->line(sprintf('Thank you for renting with %s. Your signed agreement for rental %s is attached.', $company, $number));

        if ($details !== '') {
            $message->line($details);
        }

        $message->line('Keep this email: the agreement lists the condition of the vehicle when you collected it.');

        if ($file) {
            $message->attachData(app(RentalFiles::class)->read($file), $file->original_filename ?: 'Rental agreement.pdf', ['mime' => 'application/pdf']);
        }

        return $message;
    }
}
