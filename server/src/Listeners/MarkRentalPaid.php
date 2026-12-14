<?php

namespace Fleetbase\Rentals\Listeners;

use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Services\RentalClosing;
use Illuminate\Support\Facades\Log;

/**
 * A Ledger invoice turned paid. When it is a rental's invoice (its meta carries the rental), the
 * rental is marked paid once all of its invoices are.
 *
 * Registered only when Ledger is installed, on the invoice model's "updated" event (see
 * Integrations::LEDGER_INVOICE for why not on Ledger's InvoicePaid). Nothing is type-hinted to
 * Ledger, so this class loads without it.
 */
class MarkRentalPaid
{
    public function __construct(protected RentalClosing $closing)
    {
    }

    /** A Ledger invoice was saved: act only when its status just turned to paid. */
    public function invoiceUpdated(object $invoice): void
    {
        if (!method_exists($invoice, 'wasChanged') || !$invoice->wasChanged('status') || $invoice->status !== 'paid') {
            return;
        }

        $this->forInvoice($invoice);
    }

    /** An event carrying the paid invoice, such as Ledger's InvoicePaid. */
    public function handle(object $event): void
    {
        $this->forInvoice($event->invoice ?? null);
    }

    protected function forInvoice(?object $invoice): void
    {
        $rentalUuid = $invoice ? data_get($invoice->meta, 'rental_uuid') : null;
        if (!$rentalUuid) {
            return;
        }

        $rental = Rental::query()->where('uuid', $rentalUuid)->where('company_uuid', $invoice->company_uuid)->first();
        if (!$rental) {
            return;
        }

        try {
            $this->closing->recordPayment($rental);
        } catch (\Throwable $e) {
            // The payment stands in Ledger whatever happens here; the rental catches up on the next one.
            Log::warning('Rentals: a rental invoice was paid but the rental could not be marked paid.', ['rental_uuid' => $rental->uuid, 'error' => $e->getMessage()]);
        }
    }
}
