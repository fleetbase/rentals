<?php

namespace Fleetbase\Rentals\Services;

use Fleetbase\Rentals\Exceptions\RentalRefused;
use Fleetbase\Rentals\Models\Rental;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;

/**
 * The deposit, recorded by hand: nothing is held on a card in version 1.
 *
 *     due ── received ──▶ held ── refunded ──▶ refunded
 *                           └──── at close, put towards the invoice ──▶ applied
 *
 * A deposit larger than the invoice is applied up to the invoice total; the rest stays held
 * until it is refunded.
 */
class RentalDeposits
{
    /** The deposit came in. */
    public function receive(Rental $rental, string $method, ?Carbon $receivedAt = null): Rental
    {
        return $this->connection()->transaction(function () use ($rental, $method, $receivedAt) {
            $current = $this->lock($rental);
            if (in_array($current->status, [Rental::STATUS_QUOTE, Rental::STATUS_CLOSED, Rental::STATUS_CANCELLED, Rental::STATUS_NO_SHOW], true)) {
                throw RentalRefused::step('given a deposit', $current->status);
            }

            if ($current->deposit_amount <= 0) {
                throw RentalRefused::noDeposit();
            }

            $state = $current->depositState();
            if ($state !== Rental::DEPOSIT_DUE) {
                throw RentalRefused::depositNotDue($state);
            }

            $current->deposit_status      = Rental::DEPOSIT_HELD;
            $current->deposit_method      = $method;
            $current->deposit_received_at = $receivedAt ?? now();
            $current->save();

            return $current->fresh();
        });
    }

    /** Give back what is still held. A cancelled rental's deposit can be refunded too. */
    public function refund(Rental $rental, ?Carbon $refundedAt = null): Rental
    {
        return $this->connection()->transaction(function () use ($rental, $refundedAt) {
            $current = $this->lock($rental);
            if ($current->depositHeld() <= 0) {
                throw RentalRefused::depositNotHeld();
            }

            $meta                           = $current->meta ?? [];
            $meta['deposit_refunded']       = $current->depositHeld();
            $current->meta                  = $meta;
            $current->deposit_status        = Rental::DEPOSIT_REFUNDED;
            $current->deposit_settled_at    = $refundedAt ?? now();
            $current->deposit_refund_due_at = null;
            $current->save();

            return $current->fresh();
        });
    }

    protected function lock(Rental $rental): Rental
    {
        return Rental::query()->where('uuid', $rental->uuid)->lockForUpdate()->firstOrFail();
    }

    protected function connection(): ConnectionInterface
    {
        return (new Rental())->getConnection();
    }
}
