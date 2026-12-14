<?php

namespace Fleetbase\Rentals\Services;

use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\Models\File;
use Fleetbase\Models\User;
use Fleetbase\Rentals\Events\RentalCheckedIn;
use Fleetbase\Rentals\Events\RentalCheckedOut;
use Fleetbase\Rentals\Exceptions\RentalRefused;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalCharge;
use Fleetbase\Rentals\Models\RentalDamage;
use Fleetbase\Rentals\Models\RentalHandover;
use Fleetbase\Rentals\Pricing\PriceLine;
use Fleetbase\Rentals\Pricing\ReturnCharges;
use Fleetbase\Rentals\Support\RentalSettings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * Check-out and check-in: the two handovers of a rental.
 *
 *     reserved ── check out ──▶ active ── check in ──▶ returned
 *
 * Check-out records the readings, checklist, photos and the damage already on the vehicle,
 * takes both signatures, and stores the signed agreement PDF with its fingerprint. Check-in
 * records the readings and new damage and adds the lines for distance over the allowance, a
 * late return, missing fuel and chargeable damage. Each runs in one transaction under the
 * rental's row lock; if any part fails, nothing is saved.
 *
 * Input, as the controller validated it:
 *     odometer, fuel_eighths (0–8), checklist {item: bool}, notes, photo_uuids [],
 *     damages [{area, description, severity, estimated_cost, chargeable, photo_uuids []}],
 *     signer_name, customer_signature and staff_signature (PNG data URLs), licence_checked
 */
class RentalHandovers
{
    public function __construct(
        protected BookingService $bookings,
        protected RentalFiles $files,
        protected AgreementRenderer $agreements,
        protected ReturnCharges $returnCharges,
    ) {
    }

    /**
     * Hand the vehicle over.
     *
     * @param array<string, mixed> $evidence ip and user_agent of the signing
     */
    public function checkOut(Rental $rental, array $input, array $evidence = []): Rental
    {
        $stored = [];

        try {
            $checkedOut = $this->connection()->transaction(function () use ($rental, $input, $evidence, &$stored) {
                $current = $this->lock($rental);
                if ($current->status !== Rental::STATUS_RESERVED) {
                    throw RentalRefused::step('checked out', $current->status);
                }

                $profile = $current->renterProfile;
                if (!$profile) {
                    throw RentalRefused::needsRenter();
                }

                if ($profile->isLicenceExpired() || $current->licenceExpiresBeforeReturn()) {
                    throw RentalRefused::licenceInvalid();
                }

                if (!($input['licence_checked'] ?? false)) {
                    throw RentalRefused::licenceNotChecked();
                }

                $customerSignature = RentalFiles::signatureBytes($input['customer_signature'] ?? null);
                $staffSignature    = RentalFiles::signatureBytes($input['staff_signature'] ?? null);
                if (!$customerSignature || !$staffSignature || trim((string) ($input['signer_name'] ?? '')) === '') {
                    throw RentalRefused::needsSignatures();
                }

                $photos   = $this->pendingPhotos($current, $input);
                $now      = now();
                $handover = $this->createHandover($current, RentalHandover::KIND_CHECK_OUT, $input, $now, $evidence);
                $this->recordDamage($current, $handover, $input['damages'] ?? [], true, $photos);
                $this->attachPhotos($photos, $input['photo_uuids'] ?? [], $handover);
                $stored = array_merge($stored, $this->storeSignatures($current, $handover, $customerSignature, $staffSignature));

                $settings         = RentalSettings::get();
                $current->terms   = array_merge($current->terms ?? [], ['agreement_terms' => $settings['agreement_terms'] ?? '']);
                if (!$settings['external_contract_mode']) {
                    $pdf                          = $this->agreements->render($current, $handover, $customerSignature, $staffSignature, $this->staffName());
                    $file                         = $this->files->storeBytes($current, $pdf, RentalFiles::AGREEMENT_TYPE, sprintf('Rental agreement %s.pdf', $current->number ?? $current->public_id), 'application/pdf');
                    $stored[]                     = $file;
                    $current->agreement_file_uuid = $file->uuid;
                    $handover->signature_evidence = array_merge($handover->signature_evidence ?? [], ['document_hash' => hash('sha256', $pdf), 'document_file_uuid' => $file->uuid]);
                    $handover->save();
                }

                $booking = $current->booking()->first();
                if ($booking) {
                    $this->bookings->activate($booking);
                }

                $current->status       = Rental::STATUS_ACTIVE;
                $current->picked_up_at = $now;
                $current->meta         = array_merge($current->meta ?? [], $this->vehicleOut($current, (int) $input['odometer'], $settings['sync_vehicle_status']));
                $current->save();

                return $current->fresh();
            });
        } catch (\Throwable $e) {
            // Files are not part of the transaction: remove what this attempt stored.
            $this->discard($stored);

            throw $e;
        }

        event(new RentalCheckedOut($checkedOut));

        return $checkedOut;
    }

    /**
     * The lines a check-in with these readings would add, without saving anything: shown for
     * review before the check-in is completed.
     *
     * @return array<int, PriceLine>
     */
    public function previewCheckIn(Rental $rental, array $input): array
    {
        if (!$rental->isActive()) {
            throw RentalRefused::step('checked in', $rental->status);
        }

        return $this->returnLines($rental, $this->checkOutOf($rental), $input, now());
    }

    /**
     * Take the vehicle back.
     *
     * @param array<string, mixed> $evidence ip and user_agent of the signing
     */
    public function checkIn(Rental $rental, array $input, array $evidence = []): Rental
    {
        $stored = [];

        try {
            $checkedIn = $this->connection()->transaction(function () use ($rental, $input, $evidence, &$stored) {
                $current = $this->lock($rental);
                if (!$current->isActive()) {
                    throw RentalRefused::step('checked in', $current->status);
                }

                $out    = $this->checkOutOf($current);
                $now    = now();
                $lines  = $this->returnLines($current, $out, $input, $now);
                $photos = $this->pendingPhotos($current, $input);

                $handover = $this->createHandover($current, RentalHandover::KIND_CHECK_IN, $input, $now, $evidence);
                $this->recordDamage($current, $handover, $input['damages'] ?? [], false, $photos);
                $this->attachPhotos($photos, $input['photo_uuids'] ?? [], $handover);
                $stored = array_merge($stored, $this->storeSignatures(
                    $current,
                    $handover,
                    RentalFiles::signatureBytes($input['customer_signature'] ?? null),
                    RentalFiles::signatureBytes($input['staff_signature'] ?? null)
                ));

                foreach ($lines as $line) {
                    RentalCharge::create([
                        'company_uuid'    => $current->company_uuid,
                        'created_by_uuid' => session('user'),
                        'rental_uuid'     => $current->uuid,
                        'type'            => $line->type,
                        'description'     => $line->description(),
                        'quantity'        => $line->quantity,
                        'unit_price'      => $line->unitPrice,
                        'tax_rate'        => $line->taxRate,
                        'amount'          => $line->amount,
                        'source'          => RentalCharge::SOURCE_SYSTEM,
                        'meta'            => ['unit' => $line->unit, 'handover_uuid' => $handover->uuid],
                    ]);
                }

                $booking = $current->booking()->first();
                if ($booking) {
                    $this->bookings->release($booking);
                }

                $current->status      = Rental::STATUS_RETURNED;
                $current->returned_at = $now;
                if ($current->depositHeld() > 0) {
                    $current->deposit_refund_due_at = $now->copy()->addDays((int) RentalSettings::value('deposit_refund_days'));
                }
                $current->meta        = $this->vehicleIn($current, (int) $input['odometer']);
                $current->save();

                return $current->fresh();
            });
        } catch (\Throwable $e) {
            $this->discard($stored);

            throw $e;
        }

        event(new RentalCheckedIn($checkedIn));

        return $checkedIn;
    }

    /** @return array<int, PriceLine> */
    protected function returnLines(Rental $rental, RentalHandover $out, array $input, Carbon $returnedAt): array
    {
        $odometer = (int) $input['odometer'];
        if ($out->odometer !== null && $odometer < $out->odometer) {
            throw RentalRefused::odometerBelow($out->odometer);
        }

        $rates = $rental->rates ?? [];

        return $this->returnCharges->lines(
            $rates,
            $rental->pickup_at,
            $rental->return_due_at,
            $returnedAt,
            $rental->included_distance,
            ['odometer' => $out->odometer, 'fuel' => $out->fuel_level],
            ['odometer' => $odometer, 'fuel' => ReturnCharges::eighthsToPercent((int) $input['fuel_eighths'])],
            (int) ($rates['grace_minutes'] ?? RentalSettings::value('grace_minutes')),
            (int) RentalSettings::value('refuel_charge_per_eighth'),
            array_map(fn ($damage) => (array) $damage, (array) ($input['damages'] ?? [])),
        );
    }

    protected function createHandover(Rental $rental, string $kind, array $input, Carbon $now, array $evidence): RentalHandover
    {
        $signed = trim((string) ($input['signer_name'] ?? '')) !== '' && ($input['customer_signature'] ?? null);

        return RentalHandover::create([
            'company_uuid'       => $rental->company_uuid,
            'created_by_uuid'    => session('user'),
            'rental_uuid'        => $rental->uuid,
            'kind'               => $kind,
            'performed_at'       => $now,
            'performed_by_uuid'  => session('user'),
            'odometer'           => (int) $input['odometer'],
            'fuel_level'         => ReturnCharges::eighthsToPercent((int) $input['fuel_eighths']),
            'checklist'          => $this->checklist($input['checklist'] ?? []),
            'notes'              => $this->text($input['notes'] ?? null),
            'signer_name'        => $signed ? mb_substr(trim((string) $input['signer_name']), 0, 191) : null,
            'signed_at'          => $signed ? $now : null,
            'signature_evidence' => $signed ? Arr::only($evidence, ['ip', 'user_agent']) : null,
        ]);
    }

    /**
     * @param array<int, mixed>   $damages
     * @param array<string, File> $photos  the rental's pending photos, by uuid
     */
    protected function recordDamage(Rental $rental, RentalHandover $handover, array $damages, bool $preExisting, array $photos): void
    {
        foreach ($damages as $input) {
            $input  = (array) $input;
            $damage = RentalDamage::create([
                'company_uuid'    => $rental->company_uuid,
                'created_by_uuid' => session('user'),
                'rental_uuid'     => $rental->uuid,
                'handover_uuid'   => $handover->uuid,
                'vehicle_uuid'    => $rental->vehicle_uuid,
                'area'            => mb_substr(trim((string) ($input['area'] ?? '')), 0, 191),
                'description'     => $this->text($input['description'] ?? null),
                'severity'        => in_array($input['severity'] ?? null, RentalDamage::SEVERITIES, true) ? $input['severity'] : null,
                'pre_existing'    => $preExisting,
                'estimated_cost'  => $preExisting ? null : (isset($input['estimated_cost']) ? max(0, (int) $input['estimated_cost']) : null),
                'chargeable'      => !$preExisting && (bool) ($input['chargeable'] ?? false),
            ]);

            $this->attachPhotos($photos, $input['photo_uuids'] ?? [], $damage);
        }
    }

    /**
     * The photos the input names, each one uploaded to this rental and not yet attached.
     *
     * @return array<string, File>
     */
    protected function pendingPhotos(Rental $rental, array $input): array
    {
        $uuids = array_merge((array) ($input['photo_uuids'] ?? []), ...array_map(fn ($damage) => (array) (((array) $damage)['photo_uuids'] ?? []), (array) ($input['damages'] ?? [])));
        $uuids = array_values(array_unique(array_filter($uuids, 'is_string')));
        if (!$uuids) {
            return [];
        }

        $photos = File::query()
            ->where('company_uuid', $rental->company_uuid)
            ->where('subject_uuid', $rental->uuid)
            ->where('subject_type', Rental::class)
            ->where('type', RentalHandover::PHOTO_TYPE)
            ->whereIn('uuid', $uuids)
            ->get()
            ->keyBy('uuid')
            ->all();

        if (count($photos) !== count($uuids)) {
            throw RentalRefused::unknownPhoto();
        }

        return $photos;
    }

    /** @param array<string, File> $photos */
    protected function attachPhotos(array $photos, mixed $uuids, object $subject): void
    {
        foreach ((array) $uuids as $uuid) {
            if (is_string($uuid) && isset($photos[$uuid]) && $photos[$uuid]->subject_type === Rental::class) {
                $this->files->attach($photos[$uuid], $subject);
            }
        }
    }

    /** @return array<int, File> the files stored */
    protected function storeSignatures(Rental $rental, RentalHandover $handover, ?string $customer, ?string $staff): array
    {
        $stored = [];
        foreach (['customer' => $customer, 'staff' => $staff] as $who => $bytes) {
            if (!$bytes) {
                continue;
            }

            $file                                        = $this->files->storeBytes($rental, $bytes, RentalHandover::SIGNATURE_TYPE, sprintf('%s-signature-%s.png', $who, $handover->kind), 'image/png', $handover);
            $handover->{$who . '_signature_file_uuid'}   = $file->uuid;
            $stored[]                                    = $file;
        }

        $handover->save();

        return $stored;
    }

    /**
     * Write the reading back to the Fleet-Ops vehicle and, when the setting is on, mark it in use.
     * The vehicle's own status is kept so the check-in only restores a status Rentals set.
     *
     * @return array<string, mixed> what the rental's meta records
     */
    protected function vehicleOut(Rental $rental, int $odometer, bool $syncStatus): array
    {
        $vehicle = Vehicle::query()->withoutGlobalScopes()->where('uuid', $rental->vehicle_uuid)->first();
        if (!$vehicle) {
            return [];
        }

        $changes = $this->odometerChange($vehicle, $odometer);
        $meta    = [];
        if ($syncStatus) {
            $meta['vehicle_status_before'] = $vehicle->getRawOriginal('status');
            $meta['vehicle_status_set']    = 'in_use';
            $changes['status']             = 'in_use';
        }

        if ($changes) {
            Vehicle::query()->withoutGlobalScopes()->where('uuid', $vehicle->uuid)->update($changes);
        }

        return $meta;
    }

    /** @return array<string, mixed> the rental's meta, with the status flag cleared */
    protected function vehicleIn(Rental $rental, int $odometer): array
    {
        $meta    = $rental->meta ?? [];
        $vehicle = Vehicle::query()->withoutGlobalScopes()->where('uuid', $rental->vehicle_uuid)->first();
        if (!$vehicle) {
            return $meta;
        }

        $changes = $this->odometerChange($vehicle, $odometer);
        $set     = $meta['vehicle_status_set'] ?? null;
        if ($set !== null && $vehicle->getRawOriginal('status') === $set) {
            $changes['status'] = 'available';
        }
        unset($meta['vehicle_status_set']);

        if ($changes) {
            Vehicle::query()->withoutGlobalScopes()->where('uuid', $vehicle->uuid)->update($changes);
        }

        return $meta;
    }

    /** @return array<string, int> */
    protected function odometerChange(Vehicle $vehicle, int $odometer): array
    {
        $current = $vehicle->getRawOriginal('odometer');

        return $current === null || $odometer > (int) $current ? ['odometer' => $odometer] : [];
    }

    protected function checkOutOf(Rental $rental): RentalHandover
    {
        return $rental->handovers()->where('kind', RentalHandover::KIND_CHECK_OUT)->latest('performed_at')->firstOrFail();
    }

    /**
     * The checklist as item → ticked, keeping only the company's items when it has any.
     *
     * @return array<string, bool>
     */
    protected function checklist(mixed $checklist): array
    {
        $items = RentalSettings::value('checklist_items') ?: [];
        $out   = [];
        foreach ((array) $checklist as $item => $ticked) {
            $item = trim((string) $item);
            if ($item !== '' && (!$items || in_array($item, $items, true))) {
                $out[$item] = (bool) $ticked;
            }
        }

        return $out;
    }

    protected function text(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : mb_substr($value, 0, 5000);
    }

    protected function staffName(): ?string
    {
        $user = session('user');

        return $user ? User::query()->where('uuid', $user)->value('name') : null;
    }

    /** @param array<int, File> $files */
    protected function discard(array $files): void
    {
        foreach ($files as $file) {
            try {
                $this->files->delete($file);
            } catch (\Throwable) {
                // Leave a file that cannot be removed: the rental is unchanged either way.
            }
        }
    }

    protected function lock(Rental $rental): Rental
    {
        return Rental::query()->where('uuid', $rental->uuid)->lockForUpdate()->firstOrFail();
    }

    protected function connection(): ConnectionInterface
    {
        return (new Rental())->getConnection();
    }
}
