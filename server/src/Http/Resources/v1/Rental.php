<?php

namespace Fleetbase\Rentals\Http\Resources\v1;

use Fleetbase\Http\Resources\FleetbaseResource;
use Fleetbase\Rentals\Contracts\InvoiceRaiser;
use Fleetbase\Rentals\Models\RentalCharge;
use Fleetbase\Support\Http;

class Rental extends FleetbaseResource
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        $rental   = $this->resource;
        $charges  = $rental->charges()->orderBy('created_at')->orderBy('id')->get();
        $billable = $charges->reject(fn (RentalCharge $charge) => $charge->isWaived());

        return [
            'id'                    => $this->when(Http::isInternalRequest(), $rental->uuid, $rental->public_id),
            'uuid'                  => $this->when(Http::isInternalRequest(), $rental->uuid),
            'public_id'             => $this->when(Http::isInternalRequest(), $rental->public_id),
            'company_uuid'          => $this->when(Http::isInternalRequest(), $rental->company_uuid),
            'number'                => $rental->number,
            'status'                => $rental->status,
            'customer_uuid'         => $rental->customer_uuid,
            'customer_type'         => $rental->customerKind(),
            'customer'              => $this->customerSummary(),
            'renter_profile_uuid'   => $rental->renter_profile_uuid,
            'renter'                => $this->renterSummary(),
            'vehicle_uuid'          => $rental->vehicle_uuid,
            'vehicle'               => $this->vehicleSummary(),
            'rate_plan_uuid'        => $rental->rate_plan_uuid,
            'rate_plan_name'        => $rental->rates['name'] ?? $rental->ratePlan?->name,
            'rates'                 => $rental->rates,
            'pickup_at'             => $rental->pickup_at?->toIso8601ZuluString(),
            'return_due_at'         => $rental->return_due_at?->toIso8601ZuluString(),
            'picked_up_at'          => $rental->picked_up_at?->toIso8601ZuluString(),
            'returned_at'           => $rental->returned_at?->toIso8601ZuluString(),
            'pickup_place_uuid'     => $rental->pickup_place_uuid,
            'return_place_uuid'     => $rental->return_place_uuid,
            'included_distance'     => $rental->included_distance,
            'distance_unit'         => $rental->rates['distance_unit'] ?? $rental->ratePlan?->distance_unit,
            'currency'              => $rental->currency,
            'charges'               => $charges->map(fn (RentalCharge $charge) => $this->chargeSummary($charge))->values()->all(),
            'subtotal'              => (int) $billable->sum('amount'),
            'tax'                   => (int) $billable->sum(fn (RentalCharge $charge) => $charge->tax()),
            'charges_total'         => (int) $billable->sum(fn (RentalCharge $charge) => $charge->gross()),
            'unbilled_total'        => (int) $billable->reject(fn (RentalCharge $charge) => $charge->isInvoiced())->sum(fn (RentalCharge $charge) => $charge->gross()),
            'estimated_total'       => $rental->estimated_total,
            'total'                 => $rental->total,
            'deposit_amount'        => $rental->deposit_amount,
            'deposit_status'        => $rental->depositState(),
            'deposit_method'        => $rental->deposit_method,
            'deposit_held'          => $rental->depositHeld(),
            'deposit_applied'       => $rental->deposit_applied,
            'deposit_refunded'      => (int) ($rental->meta['deposit_refunded'] ?? 0),
            'deposit_received_at'   => $rental->deposit_received_at?->toIso8601ZuluString(),
            'deposit_refund_due_at' => $rental->deposit_refund_due_at?->toIso8601ZuluString(),
            'deposit_settled_at'    => $rental->deposit_settled_at?->toIso8601ZuluString(),
            'closed_at'             => $rental->closed_at?->toIso8601ZuluString(),
            'paid_at'               => $rental->paid_at?->toIso8601ZuluString(),
            'billing'               => $rental->meta['billing'] ?? null,
            'invoices'              => $this->invoices(),
            'statement_file_uuid'   => $rental->statement_file_uuid,
            'extensions'            => array_values((array) ($rental->meta['extensions'] ?? [])),
            'external_contract_ref' => $rental->external_contract_ref,
            'agreement_file_uuid'   => $rental->agreement_file_uuid,
            'notes'                 => $rental->meta['notes'] ?? null,
            'licence_warning'       => $rental->licenceExpiresBeforeReturn(),
            'cancelled_at'          => $rental->cancelled_at?->toIso8601ZuluString(),
            'cancel_reason'         => $rental->cancel_reason,
            'meta'                  => $rental->meta ?? [],
            'created_at'            => $rental->created_at,
            'updated_at'            => $rental->updated_at,
        ];
    }

    /**
     * The rental's Ledger invoices as they stand now, the last one first. Ledger is asked only
     * when the rental has invoices.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function invoices(): array
    {
        $uuids = $this->resource->invoiceUuids();
        if ($uuids === []) {
            return [];
        }

        try {
            return app(InvoiceRaiser::class)->summaries($uuids);
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array<string, mixed>|null */
    protected function customerSummary(): ?array
    {
        $customer = $this->resource->customer;
        if (!$customer) {
            return null;
        }

        return [
            'uuid'      => $customer->uuid,
            'public_id' => $customer->public_id,
            'name'      => $customer->name,
            'email'     => $customer->email,
            'phone'     => $customer->phone,
        ];
    }

    /** @return array<string, mixed>|null */
    protected function renterSummary(): ?array
    {
        $profile = $this->resource->renterProfile;
        if (!$profile) {
            return null;
        }

        return [
            'uuid'               => $profile->uuid,
            'public_id'          => $profile->public_id,
            'name'               => $profile->contact?->name,
            'licence_number'     => $profile->licence_number,
            'licence_expires_at' => $profile->licence_expires_at?->toDateString(),
            'verified'           => $profile->isVerified(),
        ];
    }

    /** @return array<string, mixed>|null */
    protected function vehicleSummary(): ?array
    {
        $vehicle = $this->resource->vehicle;
        if (!$vehicle) {
            return null;
        }

        return [
            'uuid'         => $vehicle->uuid,
            'public_id'    => $vehicle->public_id,
            'display_name' => $vehicle->display_name ?? $vehicle->name,
            'plate_number' => $vehicle->plate_number,
            'status'       => $vehicle->status,
        ];
    }

    /** @return array<string, mixed> */
    protected function chargeSummary(RentalCharge $charge): array
    {
        return [
            'uuid'        => $charge->uuid,
            'type'        => $charge->type,
            'description' => $charge->description,
            'quantity'    => $charge->quantity,
            'unit_price'  => $charge->unit_price,
            'tax_rate'    => $charge->tax_rate,
            'amount'      => $charge->amount,
            'tax'         => $charge->tax(),
            'source'      => $charge->source,
            'unit'        => $charge->meta['unit'] ?? null,
            'waived'      => $charge->isWaived(),
            'invoiced'    => $charge->isInvoiced(),
            'editable'    => $charge->isManual() && !$charge->isInvoiced() && !$charge->isWaived(),
        ];
    }
}
