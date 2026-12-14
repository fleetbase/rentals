<?php

namespace Fleetbase\Rentals\Invoicing;

use Fleetbase\Models\Company;
use Fleetbase\Rentals\Contracts\InvoiceRaiser;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalCharge;
use Fleetbase\Rentals\Services\AgreementRenderer;
use Fleetbase\Rentals\Services\RentalFiles;
use Fleetbase\Rentals\Support\Money;
use Illuminate\Support\Collection;

/**
 * Without Ledger a rental closes with a statement of its charges as a PDF, stored on the rental.
 * There is no invoice to pay, so payment is not tracked.
 */
class StatementOnly implements InvoiceRaiser
{
    public const TEMPLATE  = __DIR__ . '/../../resources/statement/statement.php';
    public const FILE_TYPE = 'rental_statement';

    public function __construct(protected AgreementRenderer $renderer, protected RentalFiles $files)
    {
    }

    public function name(): string
    {
        return 'statement';
    }

    public function raise(Rental $rental, Collection $charges, int $depositApplied = 0): RaisedInvoice
    {
        $data = $this->data($rental, $charges, $depositApplied);
        $pdf  = $this->renderer->pdf($this->html($data));
        $file = $this->files->storeBytes($rental, $pdf, static::FILE_TYPE, sprintf('statement-%s.pdf', $rental->number ?? $rental->public_id), 'application/pdf', $rental);

        return new RaisedInvoice('statement', null, null, $data['total_minor'], $file->uuid, $file);
    }

    public function deliver(RaisedInvoice $invoice): void
    {
    }

    public function summaries(array $uuids): array
    {
        return [];
    }

    public function allPaid(array $uuids): bool
    {
        return false;
    }

    /** @param array<string, mixed> $d */
    public function html(array $d): string
    {
        $e = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        ob_start();
        try {
            include static::TEMPLATE;
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /**
     * @param Collection<int, RentalCharge> $charges
     *
     * @return array<string, mixed>
     */
    public function data(Rental $rental, Collection $charges, int $depositApplied): array
    {
        $company  = Company::query()->where('uuid', $rental->company_uuid)->first();
        $timezone = $company?->timezone ?: 'UTC';
        $currency = $rental->currency;
        $customer = $rental->customer;
        $vehicle  = $rental->vehicle;
        $from     = $rental->picked_up_at ?? $rental->pickup_at;
        $to       = $rental->returned_at ?? $rental->return_due_at;
        $total    = (int) $charges->sum(fn (RentalCharge $charge) => $charge->gross());

        return [
            'title'       => 'Statement of charges',
            'company'     => $company?->name ?? '',
            'number'      => $rental->number ?? $rental->public_id,
            'issued_at'   => now()->setTimezone($timezone)->format('j M Y'),
            'customer'    => [
                'name'  => $customer?->name ?? '—',
                'lines' => array_values(array_filter([$customer?->email, $customer?->phone])),
            ],
            'vehicle'     => $vehicle ? trim(($vehicle->display_name ?? $vehicle->name ?? '') . ($vehicle->plate_number ? ' · ' . $vehicle->plate_number : '')) : '—',
            'period'      => $from && $to ? sprintf('%s to %s', $from->copy()->setTimezone($timezone)->format('j M Y, H:i'), $to->copy()->setTimezone($timezone)->format('j M Y, H:i')) : '',
            'lines'       => $charges->map(fn (RentalCharge $charge) => [
                'description' => ucfirst((string) $charge->description),
                'quantity'    => rtrim(rtrim(number_format((float) $charge->quantity, 3, '.', ','), '0'), '.'),
                'unit_price'  => Money::format($charge->unit_price, $currency),
                'tax_rate'    => rtrim(rtrim(number_format((float) $charge->tax_rate, 2), '0'), '.') . '%',
                'amount'      => Money::format($charge->amount, $currency),
            ])->values()->all(),
            'subtotal'        => Money::format((int) $charges->sum('amount'), $currency),
            'tax'             => Money::format((int) $charges->sum(fn (RentalCharge $charge) => $charge->tax()), $currency),
            'total'           => Money::format($total, $currency),
            'total_minor'     => $total,
            'deposit_applied' => $depositApplied > 0 ? Money::format($depositApplied, $currency) : null,
            'balance'         => Money::format($total - $depositApplied, $currency),
        ];
    }
}
