<?php

namespace Fleetbase\Rentals\Invoicing;

/**
 * What raising an invoice produced: a Ledger invoice, or a statement file.
 */
final class RaisedInvoice
{
    public function __construct(
        public readonly string $kind,
        public readonly ?string $invoiceUuid = null,
        public readonly ?string $number = null,
        public readonly int $total = 0,
        public readonly ?string $fileUuid = null,
        public readonly ?object $record = null,
    ) {
    }

    public function isLedger(): bool
    {
        return $this->kind === 'ledger';
    }
}
