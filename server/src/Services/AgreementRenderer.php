<?php

namespace Fleetbase\Rentals\Services;

use Dompdf\Dompdf;
use Dompdf\Options;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\Models\Company;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalCharge;
use Fleetbase\Rentals\Models\RentalDamage;
use Fleetbase\Rentals\Models\RentalHandover;
use Fleetbase\Rentals\Pricing\ReturnCharges;
use Fleetbase\Rentals\Support\Money;
use Fleetbase\Rentals\Support\RentalSettings;
use Illuminate\Support\Carbon;

/**
 * The rental agreement the customer signs at check-out, as a PDF.
 *
 * It is rendered once, with the signatures in it, and stored; it is never rendered again,
 * so the fingerprint kept as signature evidence always matches the stored file. Dompdf does
 * the rendering: it needs no browser on the server.
 */
class AgreementRenderer
{
    public const TEMPLATE = __DIR__ . '/../../resources/agreement/agreement.php';

    /**
     * The agreement as PDF bytes.
     *
     * @param string|null $customerSignature PNG bytes
     * @param string|null $staffSignature    PNG bytes
     */
    public function render(Rental $rental, RentalHandover $handover, ?string $customerSignature, ?string $staffSignature, ?string $staffName): string
    {
        return $this->pdf($this->html($this->data($rental, $handover, $customerSignature, $staffSignature, $staffName)));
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

    public function pdf(string $html): string
    {
        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setDefaultFont('DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * Everything the template shows, as prepared strings.
     *
     * @return array<string, mixed>
     */
    public function data(Rental $rental, RentalHandover $handover, ?string $customerSignature, ?string $staffSignature, ?string $staffName): array
    {
        $company  = Company::query()->where('uuid', $rental->company_uuid)->first();
        $timezone = $company?->timezone ?: 'UTC';
        $when     = fn (?Carbon $time) => $time ? $time->copy()->setTimezone($timezone)->format('D j M Y, H:i') . ' (' . $timezone . ')' : '—';
        $currency = $rental->currency;
        $unit     = $rental->rates['distance_unit'] ?? RentalSettings::value('distance_unit') ?? 'km';
        $charges  = $rental->charges()->whereNull('waived_at')->orderBy('created_at')->get();
        $customer = $rental->customer;
        $profile  = $rental->renterProfile;
        $vehicle  = $rental->vehicle;

        return [
            'title'     => 'Rental agreement',
            'company'   => $company?->name ?? '',
            'number'    => $rental->number ?? $rental->public_id,
            'signed_at' => $when($handover->signed_at ?? $handover->performed_at),
            'customer'  => [
                'name'  => $customer?->name ?? '—',
                'lines' => array_values(array_filter([$customer?->email, $customer?->phone])),
            ],
            'driver'    => [
                'name'  => $profile?->contact?->name ?? $customer?->name ?? '—',
                'lines' => array_values(array_filter([
                    $profile?->licence_number ? 'Licence ' . $profile->licence_number . ($profile->licence_country ? ' (' . $profile->licence_country . ')' : '') : null,
                    $profile?->licence_class ? 'Class ' . $profile->licence_class : null,
                    $profile?->licence_expires_at ? 'Valid until ' . $profile->licence_expires_at->format('j M Y') : null,
                ])),
            ],
            'vehicle'   => [
                'name'  => $vehicle?->display_name ?? $vehicle?->name ?? '—',
                'lines' => array_values(array_filter([
                    $vehicle?->plate_number ? 'Plate ' . $vehicle->plate_number : null,
                    $handover->odometer !== null ? sprintf('Odometer %s %s', number_format($handover->odometer), $unit) : null,
                    $handover->fuel_level !== null ? sprintf('Fuel %d/8', (int) round($handover->fuel_level / ReturnCharges::EIGHTH)) : null,
                ])),
            ],
            'period'    => [
                'pickup' => $when($rental->pickup_at),
                'return' => $when($rental->return_due_at),
                'lines'  => array_values(array_filter([
                    $this->placeName($rental->pickup_place_uuid, 'Pick-up at'),
                    $this->placeName($rental->return_place_uuid, 'Return to'),
                ])),
            ],
            'price'     => [
                'lines'    => $charges->map(fn (RentalCharge $charge) => ['description' => ucfirst((string) $charge->description), 'amount' => Money::format($charge->amount, $currency)])->values()->all(),
                'subtotal' => Money::format((int) $charges->sum('amount'), $currency),
                'tax'      => Money::format((int) $charges->sum(fn (RentalCharge $charge) => $charge->tax()), $currency),
                'total'    => Money::format((int) $charges->sum(fn (RentalCharge $charge) => $charge->amount + $charge->tax()), $currency),
                'notes'    => $this->priceNotes($rental, $unit),
            ],
            'checklist'  => collect($handover->checklist ?? [])->map(fn ($checked, $item) => $item . ': ' . ($checked ? 'present' : 'missing'))->values()->all(),
            'damages'    => $handover->damages()->get()->map(fn (RentalDamage $damage) => $this->damageText($damage))->values()->all(),
            'notes'      => (string) ($handover->notes ?? ''),
            'terms'      => trim((string) ($rental->terms['agreement_terms'] ?? RentalSettings::value('agreement_terms') ?? '')),
            'signatures' => [
                'customer'      => $customerSignature ? 'data:image/png;base64,' . base64_encode($customerSignature) : null,
                'customer_name' => (string) ($handover->signer_name ?? ''),
                'staff'         => $staffSignature ? 'data:image/png;base64,' . base64_encode($staffSignature) : null,
                'staff_name'    => (string) ($staffName ?? ''),
            ],
        ];
    }

    /** @return array<int, string> */
    protected function priceNotes(Rental $rental, string $unit): array
    {
        $rates = $rental->rates ?? [];
        $notes = [];

        if ($rental->deposit_amount > 0) {
            $notes[] = sprintf('Deposit %s, held and refunded on return less any charges.', Money::format($rental->deposit_amount, $rental->currency));
        }

        if ($rental->included_distance !== null) {
            $excess  = (int) ($rates['excess_distance_rate'] ?? 0);
            $notes[] = sprintf('%s %s included%s.', number_format($rental->included_distance), $unit, $excess > 0 ? sprintf(', then %s per %s', Money::format($excess, $rental->currency), $unit) : '');
        } else {
            $notes[] = 'Unlimited distance.';
        }

        $grace   = (int) ($rates['grace_minutes'] ?? RentalSettings::value('grace_minutes'));
        $late    = (int) ($rates['late_fee_per_hour'] ?? 0);
        $notes[] = $late > 0
            ? sprintf('A return more than %d minutes late is charged %s per hour.', $grace, Money::format($late, $rental->currency))
            : sprintf('A return more than %d minutes late is charged at the rental rates.', $grace);

        return $notes;
    }

    protected function damageText(RentalDamage $damage): string
    {
        $text = implode(' — ', array_filter([$damage->area, $damage->description]));

        return $damage->severity ? trim($text . ' (' . $damage->severity . ')') : $text;
    }

    protected function placeName(?string $uuid, string $prefix): ?string
    {
        if (!$uuid) {
            return null;
        }

        $place = Place::query()->withoutGlobalScopes()->where('uuid', $uuid)->first();

        return $place ? $prefix . ' ' . ($place->name ?: $place->address ?? '') : null;
    }
}
