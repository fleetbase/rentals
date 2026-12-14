<?php

namespace Fleetbase\Rentals\Exceptions;

use Fleetbase\Rentals\Models\RentalBooking;

/**
 * A booking that cannot be made or changed. The message is written for the person who
 * tried, and is shown to them as it is.
 */
class BookingRefused extends \RuntimeException
{
    public function __construct(string $message, public readonly ?RentalBooking $conflict = null)
    {
        parent::__construct($message);
    }

    public static function invalidRange(): self
    {
        return new self('A booking needs a start and an end, and the end must be after the start.');
    }

    public static function notInFleet(): self
    {
        return new self('That vehicle is not in the rental fleet.');
    }

    public static function paused(): self
    {
        return new self('That vehicle is paused, so it cannot be rented. A block can still be placed on it.');
    }

    public static function released(): self
    {
        return new self('This booking has been released and can no longer be changed.');
    }

    public static function overlaps(RentalBooking $conflict, int $bufferMinutes): self
    {
        $message = sprintf('This overlaps %s on the same vehicle.', $conflict->reference());

        if ($bufferMinutes > 0) {
            $message .= sprintf(' %d minutes are kept free before and after every booking.', $bufferMinutes);
        }

        return new self($message, $conflict);
    }
}
