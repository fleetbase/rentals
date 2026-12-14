<?php

namespace Fleetbase\Rentals\Services;

use Carbon\CarbonInterface;
use Fleetbase\Rentals\Exceptions\BookingRefused;
use Fleetbase\Rentals\Models\RentalBooking;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Support\RentalSettings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The one way to hold, move and release a vehicle's time.
 *
 * MySQL has no exclusion constraint, so the overlap check runs here under a lock: each
 * write opens a transaction and locks the vehicle's rental_vehicles row first. Bookings for
 * one vehicle are then serialized; two people dragging onto the same free slot get one
 * booking and one refusal.
 *
 * The turnaround buffer from the settings is kept free on both sides of every booking.
 */
class BookingService
{
    /**
     * Hold a vehicle from $startsAt to $endsAt.
     *
     * A rental needs a rentable vehicle; a block can also go on a paused one.
     *
     * @param array<string, mixed> $attributes rental_uuid, reason, meta
     *
     * @throws BookingRefused
     */
    public function hold(string $vehicleUuid, CarbonInterface|string|null $startsAt, CarbonInterface|string|null $endsAt, string $kind = RentalBooking::KIND_RENTAL, array $attributes = []): RentalBooking
    {
        if (!in_array($kind, RentalBooking::KINDS, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown booking kind "%s".', $kind));
        }

        [$start, $end] = $this->range($startsAt, $endsAt);

        return $this->connection()->transaction(function () use ($vehicleUuid, $start, $end, $kind, $attributes) {
            $this->lockVehicle($vehicleUuid, $kind);
            $this->refuseOverlap($vehicleUuid, $start, $end);
            $this->beforeWrite();

            return RentalBooking::create([
                'company_uuid'    => $this->company(),
                'created_by_uuid' => session('user'),
                'vehicle_uuid'    => $vehicleUuid,
                'starts_at'       => $start,
                'ends_at'         => $end,
                'kind'            => $kind,
                'status'          => RentalBooking::STATUS_HELD,
                'rental_uuid'     => $attributes['rental_uuid'] ?? null,
                'reason'          => $attributes['reason'] ?? null,
                'meta'            => $attributes['meta'] ?? null,
            ]);
        });
    }

    /**
     * Move or resize a booking, onto the same vehicle or another one.
     *
     * @throws BookingRefused
     */
    public function move(RentalBooking $booking, ?string $vehicleUuid, CarbonInterface|string|null $startsAt, CarbonInterface|string|null $endsAt): RentalBooking
    {
        [$start, $end] = $this->range($startsAt, $endsAt);
        $vehicleUuid ??= $booking->vehicle_uuid;

        return $this->connection()->transaction(function () use ($booking, $vehicleUuid, $start, $end) {
            $this->lockVehicle($vehicleUuid, $booking->kind);

            // Re-read under a lock: another change may have released or moved it meanwhile.
            $current = RentalBooking::query()->where('uuid', $booking->uuid)->lockForUpdate()->firstOrFail();
            if ($current->isReleased()) {
                throw BookingRefused::released();
            }

            $this->refuseOverlap($vehicleUuid, $start, $end, $current->uuid);
            $this->beforeWrite();

            $current->fill(['vehicle_uuid' => $vehicleUuid, 'starts_at' => $start, 'ends_at' => $end])->save();

            return $current;
        });
    }

    /**
     * Free the vehicle. The booking stays, released, as a record of what was held.
     */
    /** The vehicle has gone out on the booking. */
    public function activate(RentalBooking $booking): RentalBooking
    {
        $booking->status = RentalBooking::STATUS_ACTIVE;
        $booking->save();

        return $booking;
    }

    public function release(RentalBooking $booking, ?string $reason = null): RentalBooking
    {
        if ($booking->isReleased()) {
            return $booking;
        }

        $booking->status = RentalBooking::STATUS_RELEASED;
        if ($reason !== null) {
            $booking->reason = $reason;
        }
        $booking->save();

        return $booking;
    }

    /**
     * The booking that clashes with a range on a vehicle, buffer included, if any.
     */
    public function conflictFor(string $vehicleUuid, CarbonInterface $start, CarbonInterface $end, ?string $exceptUuid = null): ?RentalBooking
    {
        $buffer = $this->bufferMinutes();

        return RentalBooking::query()
            ->where('company_uuid', $this->company())
            ->where('vehicle_uuid', $vehicleUuid)
            ->holding()
            ->where('starts_at', '<', $end->copy()->addMinutes($buffer))
            ->where('ends_at', '>', $start->copy()->subMinutes($buffer))
            ->when($exceptUuid, fn ($query) => $query->where('uuid', '!=', $exceptUuid))
            ->orderBy('starts_at')
            ->first();
    }

    /**
     * Lock the vehicle's rental_vehicles row for the rest of the transaction, and check it
     * may take this kind of booking.
     *
     * @throws BookingRefused
     */
    protected function lockVehicle(string $vehicleUuid, string $kind): RentalVehicle
    {
        $query = RentalVehicle::query()->where('company_uuid', $this->company())->where('vehicle_uuid', $vehicleUuid);

        /** @var RentalVehicle|null $vehicle */
        $vehicle = $this->locking($query)->first();

        if (!$vehicle) {
            throw BookingRefused::notInFleet();
        }

        if ($kind === RentalBooking::KIND_RENTAL && !$vehicle->active) {
            throw BookingRefused::paused();
        }

        return $vehicle;
    }

    /** The lock itself. Separate so the concurrency test can show what happens without it. */
    protected function locking(Builder $query): Builder
    {
        return $query->lockForUpdate();
    }

    /** Runs between the overlap check and the write. Empty; the concurrency test widens the gap here. */
    protected function beforeWrite(): void
    {
    }

    /**
     * @throws BookingRefused
     */
    protected function refuseOverlap(string $vehicleUuid, CarbonInterface $start, CarbonInterface $end, ?string $exceptUuid = null): void
    {
        $conflict = $this->conflictFor($vehicleUuid, $start, $end, $exceptUuid);

        if ($conflict) {
            throw BookingRefused::overlaps($conflict, $this->bufferMinutes());
        }
    }

    /**
     * Both ends as UTC times, the end after the start.
     *
     * @return array{0: CarbonInterface, 1: CarbonInterface}
     *
     * @throws BookingRefused
     */
    protected function range(CarbonInterface|string|null $startsAt, CarbonInterface|string|null $endsAt): array
    {
        try {
            $start = $startsAt ? Carbon::parse($startsAt)->utc() : null;
            $end   = $endsAt ? Carbon::parse($endsAt)->utc() : null;
        } catch (\Throwable) {
            throw BookingRefused::invalidRange();
        }

        if (!$start || !$end || $end->lessThanOrEqualTo($start)) {
            throw BookingRefused::invalidRange();
        }

        return [$start, $end];
    }

    protected function bufferMinutes(): int
    {
        return max(0, (int) RentalSettings::value('turnaround_buffer_minutes'));
    }

    protected function company(): ?string
    {
        return session('company');
    }

    protected function connection(): ConnectionInterface
    {
        return (new RentalBooking())->getConnection();
    }
}
