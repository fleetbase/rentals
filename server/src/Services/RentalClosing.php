<?php

namespace Fleetbase\Rentals\Services;

use Fleetbase\Rentals\Contracts\InvoiceRaiser;
use Fleetbase\Rentals\Events\RentalClosed;
use Fleetbase\Rentals\Events\RentalInvoiced;
use Fleetbase\Rentals\Events\RentalPaid;
use Fleetbase\Rentals\Exceptions\RentalRefused;
use Fleetbase\Rentals\Invoicing\RaisedInvoice;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalCharge;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Billing a rental: an invoice up front for the charges so far, if wanted, and the close.
 *
 * Closing a returned rental decides the deposit, bills every line not yet billed, locks the
 * rental and records its total. With Ledger the bill is a Ledger invoice; without it, a
 * statement PDF (see {@see InvoiceRaiser}). A rental whose invoices are all paid is marked paid,
 * at close or later when Ledger reports the payment.
 */
class RentalClosing
{
    public const DEPOSIT_REFUND = 'refund';
    public const DEPOSIT_APPLY  = 'apply';
    public const DEPOSIT_HOLD   = 'hold';

    public const DEPOSIT_DECISIONS = [self::DEPOSIT_REFUND, self::DEPOSIT_APPLY, self::DEPOSIT_HOLD];

    public function __construct(protected InvoiceRaiser $raiser, protected RentalFiles $files)
    {
    }

    /** Invoice the charges so far, before the rental closes: for payment up front. */
    public function invoice(Rental $rental): Rental
    {
        $raised = null;

        try {
            $invoiced = $this->connection()->transaction(function () use ($rental, &$raised) {
                $current = $this->lock($rental);
                if (!in_array($current->status, [Rental::STATUS_RESERVED, Rental::STATUS_ACTIVE, Rental::STATUS_RETURNED], true)) {
                    throw RentalRefused::step('invoiced', $current->status);
                }

                $lines = $this->unbilled($current);
                if ($lines->isEmpty()) {
                    throw RentalRefused::nothingToInvoice();
                }

                $this->refuseNegative($lines);
                $raised = $this->raise($current, $lines, 0);
                $current->save();

                return $current->fresh();
            });
        } catch (\Throwable $e) {
            $this->discard($raised);

            throw $e;
        }

        $this->raiser->deliver($raised);
        event(new RentalInvoiced($invoiced));

        return $invoiced;
    }

    /**
     * Close a returned rental.
     *
     * @param string|null $deposit refund, apply or hold: needed while a deposit is held
     */
    public function close(Rental $rental, ?string $deposit = null): Rental
    {
        $raised = null;

        try {
            $closed = $this->connection()->transaction(function () use ($rental, $deposit, &$raised) {
                $current = $this->lock($rental);
                if (!$current->isReturned()) {
                    throw RentalRefused::step('closed', $current->status);
                }

                $held = $current->depositHeld();
                if ($held > 0 && !in_array($deposit, static::DEPOSIT_DECISIONS, true)) {
                    throw RentalRefused::depositUndecided();
                }

                if ($deposit === static::DEPOSIT_APPLY && $held <= 0) {
                    throw RentalRefused::depositDue();
                }

                $lines = $this->unbilled($current);
                $this->refuseNegative($lines);

                $total   = (int) $lines->sum(fn (RentalCharge $charge) => $charge->gross());
                $applied = $deposit === static::DEPOSIT_APPLY ? min($held, max(0, $total)) : 0;

                // Nothing to bill when every line is waived or discounted away.
                if ($lines->isNotEmpty() && $total > 0) {
                    $raised = $this->raise($current, $lines, $applied);
                }

                $this->settleDeposit($current, $deposit, $held, $applied);

                $current->total     = (int) $current->billableCharges()->get()->sum(fn (RentalCharge $charge) => $charge->gross());
                $current->status    = Rental::STATUS_CLOSED;
                $current->closed_at = now();
                if ($this->settled($current)) {
                    $current->paid_at = now();
                }
                $current->save();

                return $current->fresh();
            });
        } catch (\Throwable $e) {
            $this->discard($raised);

            throw $e;
        }

        if ($raised) {
            $this->raiser->deliver($raised);
        }

        // The renter's licence and identity details are kept for the retention period from now.
        app(RentalRetention::class)->schedule($closed, $closed->closed_at);

        event(new RentalClosed($closed));
        if ($closed->paid_at) {
            event(new RentalPaid($closed));
        }

        return $closed;
    }

    /**
     * A payment came in on one of the rental's invoices. A closed rental whose invoices are all
     * paid is marked paid; anything else waits.
     */
    public function recordPayment(Rental $rental): ?Rental
    {
        $paid = $this->connection()->transaction(function () use ($rental) {
            $current = $this->lock($rental);
            if (!$current->isClosed() || $current->paid_at || !$this->settled($current)) {
                return null;
            }

            $current->paid_at = now();
            $current->save();

            return $current->fresh();
        });

        if ($paid) {
            event(new RentalPaid($paid));
        }

        return $paid;
    }

    /** The lines billed by nothing yet and not waived, oldest first. */
    protected function unbilled(Rental $rental): Collection
    {
        return $rental->billableCharges()->whereNull('invoiced_at')->orderBy('created_at')->orderBy('id')->get();
    }

    /** Discounts may not exceed the charges they come off. */
    protected function refuseNegative(Collection $lines): void
    {
        if ($lines->isNotEmpty() && $lines->sum(fn (RentalCharge $charge) => $charge->gross()) < 0) {
            throw RentalRefused::invoiceFailed('the discounts come to more than the charges.');
        }
    }

    /** Bill the lines and mark them billed, recording the bill on the rental. */
    protected function raise(Rental $rental, Collection $lines, int $depositApplied): RaisedInvoice
    {
        try {
            $raised = $this->raiser->raise($rental, $lines, $depositApplied);
        } catch (RentalRefused $e) {
            throw $e;
        } catch (\Throwable $e) {
            // The detail (often SQL) is for whoever runs the instance, not for the desk.
            Log::error('Rentals: the rental invoice could not be raised.', ['rental' => $rental->uuid, 'billing' => $this->raiser->name(), 'error' => $e->getMessage()]);

            throw RentalRefused::invoiceFailed($this->raiser->name() === 'ledger' ? 'Ledger reported an error. Nothing was changed. Try again, or ask an administrator to check the logs.' : 'the statement could not be produced. Nothing was changed. Try again, or ask an administrator to check the logs.');
        }

        RentalCharge::query()->whereIn('uuid', $lines->pluck('uuid'))->update(['invoiced_at' => now()]);

        $meta = $rental->meta ?? [];
        if ($raised->invoiceUuid) {
            $meta['invoice_uuids']   = array_values(array_unique(array_merge((array) ($meta['invoice_uuids'] ?? []), [$raised->invoiceUuid])));
            $rental->invoice_uuid    = $raised->invoiceUuid;
        }

        if ($raised->fileUuid) {
            $rental->statement_file_uuid = $raised->fileUuid;
        }

        $meta['billing'] = $this->raiser->name();
        $rental->meta    = $meta;

        return $raised;
    }

    protected function settleDeposit(Rental $rental, ?string $decision, int $held, int $applied): void
    {
        if ($held <= 0) {
            return;
        }

        $meta = $rental->meta ?? [];

        if ($applied > 0) {
            $rental->deposit_applied += $applied;
            $meta['deposit_applied_at'] = now()->toIso8601ZuluString();
        }

        $remaining = $held - $applied;

        if ($decision === static::DEPOSIT_REFUND) {
            $meta['deposit_refunded']      = $remaining;
            $rental->deposit_status        = Rental::DEPOSIT_REFUNDED;
            $rental->deposit_settled_at    = now();
            $rental->deposit_refund_due_at = null;
        } elseif ($decision === static::DEPOSIT_APPLY && $remaining <= 0) {
            $rental->deposit_status        = Rental::DEPOSIT_APPLIED;
            $rental->deposit_settled_at    = now();
            $rental->deposit_refund_due_at = null;
        }

        // Holding, or applied with some left over: the rest stays held until it is refunded.
        $rental->meta = $meta;
    }

    /** Whether nothing is owed: every invoice paid, or nothing billed through Ledger at all. */
    protected function settled(Rental $rental): bool
    {
        $uuids = $rental->invoiceUuids();
        if ($uuids !== []) {
            return $this->raiser->allPaid($uuids);
        }

        // No invoice: settled only when nothing was owed. A statement does not track payment.
        return ($rental->meta['billing'] ?? null) !== 'statement' && $rental->billableCharges()->get()->sum(fn (RentalCharge $charge) => $charge->gross()) <= 0;
    }

    protected function discard(?RaisedInvoice $raised): void
    {
        if ($raised?->record instanceof \Fleetbase\Models\File) {
            try {
                $this->files->delete($raised->record);
            } catch (\Throwable) {
                // The transaction rolled back; a stray file is harmless.
            }
        }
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
