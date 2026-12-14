<?php

namespace Fleetbase\Rentals\Notifications\Concerns;

use Fleetbase\Models\Company;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Support\Utils;
use Illuminate\Support\Carbon;

/**
 * How a notification names a rental to people: its number, the vehicle with its plate, the
 * customer, and times in the company's time zone.
 */
trait DescribesRental
{
    protected ?Company $owner = null;

    protected function company(): ?Company
    {
        return $this->owner ??= Company::query()->where('uuid', $this->rental->company_uuid)->first();
    }

    protected function companyName(): string
    {
        return $this->company()?->name ?: 'Your rental company';
    }

    protected function timezone(): string
    {
        return $this->company()?->timezone ?: 'UTC';
    }

    protected function number(): string
    {
        return (string) ($this->rental->number ?? $this->rental->public_id);
    }

    /** "Corolla (WD68 KXR)", or "the vehicle" when it is not known. */
    protected function vehicle(): string
    {
        $vehicle = $this->rental->vehicle;
        if (!$vehicle) {
            return 'the vehicle';
        }

        $name = trim((string) ($vehicle->display_name ?? $vehicle->name ?? ''));

        return trim($name . ($vehicle->plate_number ? ' (' . $vehicle->plate_number . ')' : '')) ?: 'the vehicle';
    }

    protected function customer(): string
    {
        return (string) ($this->rental->customer?->name ?: 'the customer');
    }

    /** "Mon 15 Mar 2027, 09:00 (Europe/London)". */
    protected function when(?Carbon $at, bool $withZone = true): string
    {
        if (!$at) {
            return 'with no time set';
        }

        $zone = $this->timezone();

        return $at->copy()->setTimezone($zone)->format('D j M Y, H:i') . ($withZone ? ' (' . $zone . ')' : '');
    }

    protected function rentalUrl(): string
    {
        return Utils::consoleUrl('rentals/rentals/' . $this->rental->uuid);
    }
}
