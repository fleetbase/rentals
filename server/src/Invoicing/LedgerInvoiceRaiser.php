<?php

namespace Fleetbase\Rentals\Invoicing;

use Fleetbase\Rentals\Contracts\InvoiceRaiser;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalCharge;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Raises the rental invoice in Ledger: the rental's customer, one line per charge with its own
 * tax rate, and the rental's uuid and number in the invoice meta, which is how a payment finds
 * its way back. Revenue is recognised at once, so the books show the receivable.
 *
 * A deposit put towards the invoice is recorded as a payment on it (method "deposit"), not as
 * a line below zero: the deposit is money the customer already handed over, so it settles the
 * receivable rather than reducing the revenue.
 *
 * Ledger stores amounts through core's Money cast, which drops a minus sign. A discount line is
 * therefore created with its amounts as positive numbers and then written below zero directly.
 *
 * Ledger has no invoice factory other than one for Fleet-Ops orders, so the invoice is built
 * here from its models. Only this class knows Ledger, and only by name, so the package loads
 * without it.
 */
class LedgerInvoiceRaiser implements InvoiceRaiser
{
    public const INVOICE      = 'Fleetbase\\Ledger\\Models\\Invoice';
    public const INVOICE_ITEM = 'Fleetbase\\Ledger\\Models\\InvoiceItem';
    public const SERVICE      = 'Fleetbase\\Ledger\\Services\\InvoiceService';

    public function name(): string
    {
        return 'ledger';
    }

    public function raise(Rental $rental, Collection $charges, int $depositApplied = 0): RaisedInvoice
    {
        $invoiceClass = static::INVOICE;
        $itemClass    = static::INVOICE_ITEM;

        $invoice = $invoiceClass::create([
            'company_uuid'    => $rental->company_uuid,
            'created_by_uuid' => session('user'),
            'customer_uuid'   => $rental->customer_uuid,
            'customer_type'   => $rental->customer_type,
            'date'            => now(),
            'currency'        => $rental->currency,
            'status'          => 'draft',
            'notes'           => $this->notes($rental),
            'meta'            => ['rental_uuid' => $rental->uuid, 'rental_number' => $rental->number],
        ]);

        foreach ($charges as $charge) {
            $item  = $this->item($charge);
            $saved = $itemClass::create(array_merge(['invoice_uuid' => $invoice->uuid], $item));
            if ($item['amount'] < 0 || $item['unit_price'] < 0) {
                $itemClass::query()->where('uuid', $saved->uuid)->toBase()->update(Arr::only($item, ['unit_price', 'amount', 'tax_amount']));
            }
        }

        $invoice->calculateTotals();
        $invoice->save();

        $service = app(static::SERVICE);
        $service->recogniseRevenue($invoice);

        if ($depositApplied > 0) {
            $invoice = $service->recordPayment($invoice, $depositApplied, [
                'payment_method' => 'deposit',
                'reference'      => sprintf('Deposit held on rental %s', $rental->number ?? $rental->public_id),
            ]);
        }

        return new RaisedInvoice('ledger', $invoice->uuid, $invoice->number, (int) $invoice->total_amount, null, $invoice);
    }

    public function deliver(RaisedInvoice $raised): void
    {
        $invoiceClass = static::INVOICE;
        $invoice      = $invoiceClass::query()->where('uuid', $raised->invoiceUuid)->first();
        if (!$invoice) {
            return;
        }

        try {
            app(static::SERVICE)->autoSendOnCreation($invoice);
        } catch (\Throwable $e) {
            Log::warning('Rentals: the rental invoice was raised but could not be sent.', ['invoice_uuid' => $invoice->uuid, 'error' => $e->getMessage()]);
        }
    }

    public function summaries(array $uuids): array
    {
        if ($uuids === []) {
            return [];
        }

        $invoiceClass = static::INVOICE;
        $invoices     = $invoiceClass::query()->whereIn('uuid', $uuids)->get()->keyBy('uuid');

        return collect($uuids)->map(fn (string $uuid) => $invoices->get($uuid))->filter()->map(fn ($invoice) => [
            'uuid'        => $invoice->uuid,
            'public_id'   => $invoice->public_id,
            'number'      => $invoice->number,
            'status'      => $invoice->status,
            'currency'    => $invoice->currency,
            'total'       => (int) $invoice->total_amount,
            'amount_paid' => (int) $invoice->amount_paid,
            'balance'     => (int) $invoice->balance,
            'paid_at'     => $invoice->paid_at?->toIso8601ZuluString(),
        ])->values()->all();
    }

    public function allPaid(array $uuids): bool
    {
        if ($uuids === []) {
            return false;
        }

        $invoiceClass = static::INVOICE;
        $invoices     = $invoiceClass::query()->whereIn('uuid', $uuids)->get(['uuid', 'status']);

        return $invoices->count() === count(array_unique($uuids)) && $invoices->every(fn ($invoice) => $invoice->status === 'paid');
    }

    /**
     * One invoice line. Ledger counts whole units, so a line with a part quantity goes on as
     * one unit at its amount, with the quantity in the description.
     *
     * @return array<string, mixed>
     */
    protected function item(RentalCharge $charge): array
    {
        $quantity = (float) $charge->quantity;
        $whole    = abs($quantity - round($quantity)) < 0.0005 && $quantity >= 1;

        return [
            'description' => $whole ? (string) $charge->description : sprintf('%s (%s)', $charge->description, rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.')),
            'quantity'    => $whole ? (int) round($quantity) : 1,
            'unit_price'  => $whole ? $charge->unit_price : $charge->amount,
            'amount'      => $charge->amount,
            'tax_rate'    => $charge->tax_rate,
            'tax_amount'  => $charge->tax(),
            'meta'        => ['rental_charge_uuid' => $charge->uuid, 'type' => $charge->type],
        ];
    }

    protected function notes(Rental $rental): string
    {
        $vehicle = $rental->vehicle;
        $parts   = array_filter([
            'Rental ' . ($rental->number ?? $rental->public_id),
            $vehicle ? trim(($vehicle->display_name ?? $vehicle->name ?? '') . ($vehicle->plate_number ? ' (' . $vehicle->plate_number . ')' : '')) : null,
            $rental->picked_up_at || $rental->pickup_at ? sprintf('%s to %s', ($rental->picked_up_at ?? $rental->pickup_at)->format('j M Y'), ($rental->returned_at ?? $rental->return_due_at)?->format('j M Y')) : null,
        ]);

        return implode(' · ', $parts);
    }
}
