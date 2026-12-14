<?php

namespace Fleetbase\Rentals\Support;

/**
 * The optional extensions Vehicle Rentals works with when they are installed.
 *
 * Nothing here is imported, so the package loads on an instance without them.
 */
class Integrations
{
    /**
     * Ledger's invoice service, which raises the rental invoice when Ledger is installed.
     */
    public const LEDGER_INVOICE_SERVICE = 'Fleetbase\\Ledger\\Services\\InvoiceService';

    /**
     * Ledger's invoice model. Its "updated" event, with the status turned to paid, marks the
     * rental paid. Ledger's own InvoicePaid event is not used: one of Ledger's listeners for it
     * returns false when it has nothing to settle, which stops the event before later listeners.
     */
    public const LEDGER_INVOICE = 'Fleetbase\\Ledger\\Models\\Invoice';

    /**
     * Whether Ledger is installed on this instance.
     */
    public static function ledger(): bool
    {
        return class_exists(static::LEDGER_INVOICE_SERVICE);
    }

    /**
     * What the console needs to know about this instance.
     *
     * @return array{ledger: bool}
     */
    public static function all(): array
    {
        return [
            'ledger' => static::ledger(),
        ];
    }
}
