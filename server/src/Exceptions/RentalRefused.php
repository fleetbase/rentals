<?php

namespace Fleetbase\Rentals\Exceptions;

/**
 * A rental step that is not allowed. The message is written for the person who tried.
 */
class RentalRefused extends \RuntimeException
{
    public const LABELS = [
        'quote'     => 'a quote',
        'reserved'  => 'a reserved rental',
        'active'    => 'an active rental',
        'returned'  => 'a returned rental',
        'closed'    => 'a closed rental',
        'cancelled' => 'a cancelled rental',
        'no_show'   => 'a no-show',
    ];

    public static function step(string $step, string $status): self
    {
        return new self(sprintf('%s cannot be %s.', ucfirst(static::LABELS[$status] ?? $status), $step));
    }

    public static function needsCustomer(): self
    {
        return new self('Choose the customer before confirming.');
    }

    public static function unknown(string $what): self
    {
        return new self(sprintf('That %s was not found.', $what));
    }

    public static function notInFleet(): self
    {
        return new self('That vehicle is not in the rental fleet.');
    }

    public static function noRatePlan(): self
    {
        return new self('Choose a rate plan. The vehicle has no default plan.');
    }

    public static function ratePlanLocked(): self
    {
        return new self('The rates were fixed when the rental was confirmed, so its rate plan cannot change.');
    }

    public static function needsRenter(): self
    {
        return new self('Choose the renter before handing the vehicle over: their licence goes on the agreement.');
    }

    public static function licenceInvalid(): self
    {
        return new self('The renter\'s driving licence runs out before the vehicle is due back. Renew it on the renter profile first.');
    }

    public static function licenceNotChecked(): self
    {
        return new self('Check the renter\'s driving licence before handing the vehicle over.');
    }

    public static function needsSignatures(): self
    {
        return new self('The customer and a member of staff both sign at check-out.');
    }

    public static function odometerBelow(int $odometer): self
    {
        return new self(sprintf('The odometer cannot read less than at check-out (%s).', number_format($odometer)));
    }

    public static function unknownPhoto(): self
    {
        return new self('A photo was not found. Upload it again.');
    }

    public static function chargesClosed(string $status): self
    {
        return new self(sprintf('The charges of %s cannot change.', static::LABELS[$status] ?? $status));
    }

    public static function systemCharge(): self
    {
        return new self('This line is worked out by the rental itself. Waive it instead of changing it.');
    }

    public static function chargeInvoiced(): self
    {
        return new self('This line is already on an invoice, so it cannot change.');
    }

    public static function noDeposit(): self
    {
        return new self('This rental has no deposit. Set an amount on the rental first.');
    }

    public static function depositNotDue(string $state): self
    {
        return new self(sprintf('The deposit cannot be recorded as received: it is already %s.', $state));
    }

    public static function depositNotHeld(): self
    {
        return new self('Only a deposit that was received and is still held can be refunded.');
    }

    public static function depositUndecided(): self
    {
        return new self('Choose what happens to the deposit: refund it, put it towards the invoice, or keep holding it.');
    }

    public static function depositDue(): self
    {
        return new self('The deposit was never received. Record it as received, or set the deposit to zero, before putting it towards the invoice.');
    }

    public static function nothingToInvoice(): self
    {
        return new self('There is nothing to invoice: every line is already invoiced or waived.');
    }

    public static function invoiceFailed(string $reason): self
    {
        return new self(sprintf('The invoice could not be raised: %s', $reason));
    }

    public static function extendBeforePickup(): self
    {
        return new self('The new return time must be after the vehicle was picked up.');
    }

    public static function returnInPast(): self
    {
        return new self('The new return time is already past. Check the vehicle in instead.');
    }
}
