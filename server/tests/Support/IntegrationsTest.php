<?php

use Fleetbase\Rentals\Support\Integrations;

final class RentalsIntegrationsWithLedger extends Integrations
{
    public const LEDGER_INVOICE_SERVICE = stdClass::class;
}

test('Ledger is reported as missing when its invoice service is not installed', function () {
    expect(class_exists(Integrations::LEDGER_INVOICE_SERVICE))->toBeFalse()
        ->and(Integrations::ledger())->toBeFalse()
        ->and(Integrations::all())->toBe(['ledger' => false]);
});

test('Ledger is reported as installed when its invoice service exists', function () {
    expect(RentalsIntegrationsWithLedger::ledger())->toBeTrue()
        ->and(RentalsIntegrationsWithLedger::all())->toBe(['ledger' => true]);
});
