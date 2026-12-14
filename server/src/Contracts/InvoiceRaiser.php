<?php

namespace Fleetbase\Rentals\Contracts;

use Fleetbase\Rentals\Invoicing\RaisedInvoice;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalCharge;
use Illuminate\Support\Collection;

/**
 * Turns a rental's charges into what the customer is billed with: a Ledger invoice when Ledger
 * is installed, a charges statement PDF when it is not. The service provider picks one.
 */
interface InvoiceRaiser
{
    /** ledger or statement. */
    public function name(): string;

    /**
     * Bill the given lines, less the part of the deposit put towards them. Runs inside the
     * rental's transaction, so it must not send anything: that is {@see deliver()}, after the commit.
     *
     * @param Collection<int, RentalCharge> $charges
     * @param int                           $depositApplied minor units of the held deposit that pay towards this bill
     */
    public function raise(Rental $rental, Collection $charges, int $depositApplied = 0): RaisedInvoice;

    /** Send what was raised, when the billing side is set up to send on creation. */
    public function deliver(RaisedInvoice $invoice): void;

    /**
     * What the console shows of each invoice, in the order given.
     *
     * @param array<int, string> $uuids
     *
     * @return array<int, array<string, mixed>>
     */
    public function summaries(array $uuids): array;

    /** @param array<int, string> $uuids whether every one of these invoices is paid; false for none */
    public function allPaid(array $uuids): bool;
}
