<?php

namespace Fleetbase\Rentals\Services;

use Fleetbase\Rentals\Exceptions\RentalRefused;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalCharge;
use Illuminate\Database\ConnectionInterface;

/**
 * The lines staff add by hand (extras, damage, cleaning, fines, tolls, discounts), and waiving
 * any line. Lines change only until they are invoiced and while the rental is open.
 *
 * A manual line's amount is its quantity times its unit price; a discount is stored below zero
 * whatever sign it was entered with. System lines are never edited: they are waived.
 */
class RentalCharges
{
    /** @param array{type: string, description?: ?string, quantity?: float|int|string, unit_price: int|string, tax_rate?: float|int|string|null} $input */
    public function add(Rental $rental, array $input): RentalCharge
    {
        return $this->connection()->transaction(function () use ($rental, $input) {
            $current = $this->open($rental);

            $charge = new RentalCharge([
                'company_uuid'    => $current->company_uuid,
                'created_by_uuid' => session('user'),
                'rental_uuid'     => $current->uuid,
                'source'          => RentalCharge::SOURCE_MANUAL,
            ]);
            $this->fill($charge, $input, $current);
            $charge->save();

            return $charge;
        });
    }

    /** @param array<string, mixed> $input */
    public function update(Rental $rental, RentalCharge $charge, array $input): RentalCharge
    {
        return $this->connection()->transaction(function () use ($rental, $charge, $input) {
            $current = $this->open($rental);
            $line    = $this->editable($charge);
            $this->fill($line, array_merge([
                'type'        => $line->type,
                'description' => $line->description,
                'quantity'    => $line->quantity,
                'unit_price'  => abs($line->unit_price),
                'tax_rate'    => $line->tax_rate,
            ], $input), $current);
            $line->save();

            return $line;
        });
    }

    public function remove(Rental $rental, RentalCharge $charge): void
    {
        $this->connection()->transaction(function () use ($rental, $charge) {
            $this->open($rental);
            $this->editable($charge)->delete();
        });
    }

    /** Take a line off the bill, or put it back. Any line not yet invoiced can be waived. */
    public function waive(Rental $rental, RentalCharge $charge, bool $waived = true, ?string $reason = null): RentalCharge
    {
        return $this->connection()->transaction(function () use ($rental, $charge, $waived, $reason) {
            $this->open($rental);
            $line = $this->locked($charge);
            if ($line->isInvoiced()) {
                throw RentalRefused::chargeInvoiced();
            }

            $meta                 = $line->meta ?? [];
            $meta['waived_by']    = $waived ? session('user') : null;
            $meta['waive_reason'] = $waived ? $reason : null;

            $line->waived_at = $waived ? now() : null;
            $line->meta      = array_filter($meta, fn ($value) => $value !== null);
            $line->save();

            return $line;
        });
    }

    /** Set a manual line's type, wording, quantity, price and tax. */
    protected function fill(RentalCharge $charge, array $input, Rental $rental): void
    {
        $quantity  = round((float) ($input['quantity'] ?? 1), 3);
        $unitPrice = abs((int) $input['unit_price']);
        $type      = (string) $input['type'];
        if ($type === 'discount') {
            $unitPrice = -$unitPrice;
        }

        $description = trim((string) ($input['description'] ?? ''));

        $charge->type        = $type;
        $charge->description = $description === '' ? ucfirst(str_replace('_', ' ', $type)) : mb_substr($description, 0, 191);
        $charge->quantity    = $quantity;
        $charge->unit_price  = $unitPrice;
        $charge->tax_rate    = round((float) ($input['tax_rate'] ?? ($rental->rates['tax_rate'] ?? 0)), 2);
        $charge->amount      = (int) round($quantity * $unitPrice, 0, PHP_ROUND_HALF_UP);
    }

    /** The rental, read again under its lock, refused unless its charges can still change. */
    protected function open(Rental $rental): Rental
    {
        $current = Rental::query()->where('uuid', $rental->uuid)->lockForUpdate()->firstOrFail();
        if (!$current->chargesOpen()) {
            throw RentalRefused::chargesClosed($current->status);
        }

        return $current;
    }

    /** A manual line that is not yet invoiced. */
    protected function editable(RentalCharge $charge): RentalCharge
    {
        $line = $this->locked($charge);
        if (!$line->isManual()) {
            throw RentalRefused::systemCharge();
        }

        if ($line->isInvoiced()) {
            throw RentalRefused::chargeInvoiced();
        }

        return $line;
    }

    protected function locked(RentalCharge $charge): RentalCharge
    {
        return RentalCharge::query()->where('uuid', $charge->uuid)->lockForUpdate()->firstOrFail();
    }

    protected function connection(): ConnectionInterface
    {
        return (new Rental())->getConnection();
    }
}
