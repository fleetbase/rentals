<?php

namespace Fleetbase\Rentals\Services;

use Fleetbase\Rentals\Events\RentalCancelled;
use Fleetbase\Rentals\Events\RentalConfirmed;
use Fleetbase\Rentals\Events\RentalExtended;
use Fleetbase\Rentals\Exceptions\BookingRefused;
use Fleetbase\Rentals\Exceptions\RentalRefused;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalBooking;
use Fleetbase\Rentals\Models\RentalCharge;
use Fleetbase\Rentals\Models\RentalRatePlan;
use Fleetbase\Rentals\Models\RentalRenterProfile;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Pricing\PriceCalculator;
use Fleetbase\Rentals\Pricing\PriceQuote;
use Fleetbase\Rentals\Support\RentalSettings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * Every change of a rental's status, with a guard per step. Controllers never set a status.
 *
 *     quote ── confirm ──▶ reserved ── check-out ──▶ active ── check-in ──▶ returned ── close ──▶ closed
 *       │                     │                      └─ extend (moves the return)
 *       └── cancel ──▶ cancelled ◀── cancel ┘   reserved ── no-show ──▶ no_show
 *
 * Check-out and check-in live in RentalHandovers; invoicing and the close in RentalClosing.
 *
 * A quote is priced from its rate plan as the plan stands and holds nothing. Confirming books
 * the vehicle under its lock, allocates the number and copies the rates and terms onto the
 * rental, all in one transaction: if the vehicle was taken meanwhile, nothing changes.
 */
class RentalLifecycle
{
    /** What a quote's details may hold, as the console sends them. */
    public const DETAILS = [
        'customer_uuid',
        'customer_type',
        'renter_profile_uuid',
        'vehicle_uuid',
        'rate_plan_uuid',
        'pickup_at',
        'return_due_at',
        'pickup_place_uuid',
        'return_place_uuid',
        'deposit_amount',
        'external_contract_ref',
        'notes',
    ];

    /** What may still change once the rates are fixed: not the rate plan. */
    public const RESERVED_DETAILS = [
        'customer_uuid',
        'customer_type',
        'renter_profile_uuid',
        'vehicle_uuid',
        'pickup_at',
        'return_due_at',
        'pickup_place_uuid',
        'return_place_uuid',
        'deposit_amount',
        'external_contract_ref',
        'notes',
    ];

    /** The rate plan columns copied onto a rental when it is confirmed. */
    public const RATE_FIELDS = [
        'name',
        'currency',
        'hourly_rate',
        'daily_rate',
        'weekly_rate',
        'monthly_rate',
        'included_distance_per_day',
        'distance_unit',
        'excess_distance_rate',
        'deposit_amount',
        'tax_rate',
        'grace_minutes',
        'late_fee_per_hour',
    ];

    public function __construct(
        protected BookingService $bookings,
        protected RentalNumbers $numbers,
        protected PriceCalculator $calculator,
    ) {
    }

    /** Price a rental without saving anything: for the quote shown while the form is filled in. */
    public function price(array $input): PriceQuote
    {
        $plan  = $this->planFor($input['vehicle_uuid'] ?? null, $input['rate_plan_uuid'] ?? null);
        $rates = $this->ratesOf($plan);

        return $this->calculator->quote($rates, Carbon::parse($input['pickup_at'])->utc(), Carbon::parse($input['return_due_at'])->utc(), $this->graceOf($rates), (float) $rates['tax_rate']);
    }

    /** A new quote. Nothing is held on the vehicle. */
    public function quote(array $input): Rental
    {
        $rental = new Rental(['company_uuid' => $this->company(), 'created_by_uuid' => session('user'), 'status' => Rental::STATUS_QUOTE]);
        $this->fill($rental, Arr::only($input, static::DETAILS), true);

        return $this->connection()->transaction(function () use ($rental) {
            $quote = $this->priceRental($rental);
            $rental->save();
            $this->writeCharges($rental, $quote);

            return $rental->fresh();
        });
    }

    /**
     * Change a quote, or the dates, vehicle, customer or deposit of a reserved rental. A reserved
     * rental's booking moves under the vehicle's lock and its price is worked out again from the
     * rates it was confirmed with.
     */
    public function update(Rental $rental, array $input): Rental
    {
        if (!in_array($rental->status, [Rental::STATUS_QUOTE, Rental::STATUS_RESERVED], true)) {
            throw RentalRefused::step('changed here', $rental->status);
        }

        return $this->connection()->transaction(function () use ($rental, $input) {
            $current = $this->lock($rental);

            if ($current->isQuote()) {
                $this->fill($current, Arr::only($input, static::DETAILS));
            } else {
                if (array_key_exists('rate_plan_uuid', $input) && $input['rate_plan_uuid'] !== $current->rate_plan_uuid) {
                    throw RentalRefused::ratePlanLocked();
                }

                $this->fill($current, Arr::only($input, static::RESERVED_DETAILS));
                if ($current->isDirty(['vehicle_uuid', 'pickup_at', 'return_due_at'])) {
                    $this->bookings->move($this->bookingOf($current), $current->vehicle_uuid, $current->pickup_at, $current->return_due_at);
                }
            }

            $quote = $this->priceRental($current);
            if (!$current->isQuote()) {
                $this->trackDeposit($current);
            }
            $current->save();
            $this->writeCharges($current, $quote);

            return $current->fresh();
        });
    }

    /** Turn a quote into a reservation: book the vehicle, number the rental, fix its rates. */
    public function confirm(Rental $rental): Rental
    {
        $this->numbers->ensureCounter($rental->company_uuid);

        $confirmed = $this->connection()->transaction(function () use ($rental) {
            $current = $this->lock($rental);
            if (!$current->isQuote()) {
                throw RentalRefused::step('confirmed', $current->status);
            }

            if (!$current->customer_uuid) {
                throw RentalRefused::needsCustomer();
            }

            $plan           = $this->planFor($current->vehicle_uuid, $current->rate_plan_uuid);
            $current->rates = $this->ratesOf($plan);
            $current->terms = Arr::only(RentalSettings::get(), ['grace_minutes', 'turnaround_buffer_minutes', 'distance_unit', 'external_contract_mode']);
            $quote          = $this->priceRental($current);

            $this->bookings->hold($current->vehicle_uuid, $current->pickup_at, $current->return_due_at, RentalBooking::KIND_RENTAL, ['rental_uuid' => $current->uuid]);

            $current->number = $this->numbers->next($current->company_uuid);
            $current->status = Rental::STATUS_RESERVED;
            $this->trackDeposit($current);
            $current->save();
            $this->writeCharges($current, $quote);

            return $current->fresh();
        });

        event(new RentalConfirmed($confirmed));

        return $confirmed;
    }

    /** Cancel a quote or a reservation. A reservation's vehicle is freed. */
    public function cancel(Rental $rental, ?string $reason = null): Rental
    {
        return $this->end($rental, Rental::STATUS_CANCELLED, [Rental::STATUS_QUOTE, Rental::STATUS_RESERVED], 'cancelled', $reason);
    }

    /** The renter never came for a reservation. The vehicle is freed. */
    public function noShow(Rental $rental, ?string $reason = null): Rental
    {
        return $this->end($rental, Rental::STATUS_NO_SHOW, [Rental::STATUS_RESERVED], 'marked as a no-show', $reason);
    }

    protected function end(Rental $rental, string $status, array $from, string $step, ?string $reason): Rental
    {
        $ended = $this->connection()->transaction(function () use ($rental, $status, $from, $step, $reason) {
            $current = $this->lock($rental);
            if (!in_array($current->status, $from, true)) {
                throw RentalRefused::step($step, $current->status);
            }

            $booking = $current->booking()->first();
            if ($booking) {
                $this->bookings->release($booking);
            }

            $current->fill(['status' => $status, 'cancelled_at' => now(), 'cancel_reason' => $reason])->save();

            return $current->fresh();
        });

        app(RentalRetention::class)->schedule($ended, $ended->cancelled_at);

        event(new RentalCancelled($ended));

        return $ended;
    }

    /**
     * Move an active rental's return time, later or earlier. The booking moves under the vehicle's
     * lock, so a later return that runs into another booking is refused, and the price is worked
     * out again from the rental's own rates.
     */
    public function extend(Rental $rental, mixed $returnDueAt): Rental
    {
        try {
            $return = Carbon::parse($returnDueAt)->utc();
        } catch (\Throwable) {
            throw BookingRefused::invalidRange();
        }

        $extended = $this->connection()->transaction(function () use ($rental, $return) {
            $current = $this->lock($rental);
            if (!$current->isActive()) {
                throw RentalRefused::step('extended', $current->status);
            }

            if ($return->lessThanOrEqualTo($current->picked_up_at ?? $current->pickup_at)) {
                throw RentalRefused::extendBeforePickup();
            }

            if ($return->isPast()) {
                throw RentalRefused::returnInPast();
            }

            $booking = $this->bookingOf($current);
            $this->bookings->move($booking, $current->vehicle_uuid, $booking->starts_at, $return);

            $meta                 = $current->meta ?? [];
            $meta['extensions']   = array_merge((array) ($meta['extensions'] ?? []), [[
                'from' => $current->return_due_at?->toIso8601ZuluString(),
                'to'   => $return->toIso8601ZuluString(),
                'at'   => now()->toIso8601ZuluString(),
                'by'   => session('user'),
            ]]);
            $current->meta          = $meta;
            $current->return_due_at = $return;

            $quote = $this->priceRental($current);
            $current->save();
            $this->writeCharges($current, $quote);

            return $current->fresh();
        });

        event(new RentalExtended($extended));

        return $extended;
    }

    /** A confirmed rental's deposit is due while it has an amount and has not come in yet. */
    protected function trackDeposit(Rental $rental): void
    {
        if (!in_array($rental->deposit_status, [null, Rental::DEPOSIT_DUE], true)) {
            return;
        }

        $rental->deposit_status = $rental->deposit_amount > 0 ? Rental::DEPOSIT_DUE : null;
    }

    /** Apply the console's details to the rental, checking that what they point at is the company's. */
    protected function fill(Rental $rental, array $input, bool $creating = false): void
    {
        // The renter first: a customer who is a person and has no renter chosen drives on their own licence.
        if (array_key_exists('renter_profile_uuid', $input)) {
            $rental->renter_profile_uuid = $this->profileUuid($input['renter_profile_uuid']);
        }

        if (array_key_exists('customer_type', $input) || array_key_exists('customer_uuid', $input)) {
            $customerUuid = array_key_exists('customer_uuid', $input) ? $input['customer_uuid'] : $rental->customer_uuid;
            $this->fillCustomer($rental, $customerUuid, $input['customer_type'] ?? null);
        }

        if (array_key_exists('vehicle_uuid', $input)) {
            $vehicle = RentalVehicle::query()->where('company_uuid', $this->company())->where('vehicle_uuid', $input['vehicle_uuid'])->first();
            if (!$vehicle) {
                throw RentalRefused::notInFleet();
            }

            $rental->vehicle_uuid = $vehicle->vehicle_uuid;
            if ($creating && !array_key_exists('rate_plan_uuid', $input)) {
                $rental->rate_plan_uuid = $vehicle->rate_plan_uuid;
            }
        }

        if (array_key_exists('rate_plan_uuid', $input)) {
            $rental->rate_plan_uuid = $input['rate_plan_uuid'] ? $this->planFor(null, $input['rate_plan_uuid'])->uuid : null;
        }

        foreach (['pickup_at', 'return_due_at'] as $field) {
            if (array_key_exists($field, $input)) {
                $rental->{$field} = Carbon::parse($input[$field])->utc();
            }
        }

        foreach (['pickup_place_uuid', 'return_place_uuid', 'external_contract_ref'] as $field) {
            if (array_key_exists($field, $input)) {
                $rental->{$field} = $input[$field];
            }
        }

        if (array_key_exists('deposit_amount', $input) && $input['deposit_amount'] !== null) {
            $rental->deposit_amount = (int) $input['deposit_amount'];
            $rental->meta           = array_merge($rental->meta ?? [], ['deposit_set' => true]);
        }

        if (array_key_exists('notes', $input)) {
            $rental->meta = array_merge($rental->meta ?? [], ['notes' => $input['notes']]);
        }
    }

    protected function fillCustomer(Rental $rental, ?string $customerUuid, ?string $type): void
    {
        if (!$customerUuid) {
            $rental->customer_uuid = null;
            $rental->customer_type = null;

            return;
        }

        $class = Rental::customerClass($type) ?? ($type === null ? $rental->customer_type : null);
        if (!$class || !$class::query()->withoutGlobalScopes()->where('uuid', $customerUuid)->where('company_uuid', $this->company())->exists()) {
            throw RentalRefused::unknown('customer');
        }

        $rental->customer_uuid = $customerUuid;
        $rental->customer_type = $class;

        if ($rental->customerKind() === 'contact' && !$rental->renter_profile_uuid) {
            $rental->renter_profile_uuid = RentalRenterProfile::query()->where('company_uuid', $this->company())->where('contact_uuid', $customerUuid)->value('uuid');
        }
    }

    protected function profileUuid(?string $id): ?string
    {
        if (!$id) {
            return null;
        }

        $uuid = RentalRenterProfile::query()->where('company_uuid', $this->company())->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->value('uuid');
        if (!$uuid) {
            throw RentalRefused::unknown('renter');
        }

        return $uuid;
    }

    /** Work out the rental's price: from its own rates once confirmed, from the plan before. */
    protected function priceRental(Rental $rental): PriceQuote
    {
        $rates = $rental->rates ?: $this->ratesOf($this->planFor($rental->vehicle_uuid, $rental->rate_plan_uuid));
        $quote = $this->calculator->quote($rates, $rental->pickup_at, $rental->return_due_at, $this->graceOf($rates), (float) $rates['tax_rate']);

        $rental->rate_plan_uuid ??= $rates['uuid'] ?? null;
        $rental->currency          = $rates['currency'];
        $rental->included_distance = $quote->includedDistance;
        $rental->estimated_total   = $quote->total();
        if (!($rental->meta['deposit_set'] ?? false)) {
            $rental->deposit_amount = $quote->deposit;
        }

        return $quote;
    }

    /** The base price lines, replaced each time the rental is priced again. */
    protected function writeCharges(Rental $rental, PriceQuote $quote): void
    {
        $system   = RentalCharge::query()->where('rental_uuid', $rental->uuid)->where('type', 'base')->where('source', RentalCharge::SOURCE_SYSTEM);
        $invoiced = (clone $system)->whereNotNull('invoiced_at')->get();
        (clone $system)->whereNull('invoiced_at')->forceDelete();

        // Lines already invoiced stay as they are: only the difference to the new price is added.
        if ($invoiced->isNotEmpty()) {
            $difference = (int) collect($quote->lines)->sum(fn ($line) => $line->amount) - (int) $invoiced->sum('amount');
            if ($difference !== 0) {
                RentalCharge::create([
                    'company_uuid'    => $rental->company_uuid,
                    'created_by_uuid' => session('user'),
                    'rental_uuid'     => $rental->uuid,
                    'type'            => 'base',
                    'description'     => 'Price change for the new return time',
                    'quantity'        => 1,
                    'unit_price'      => $difference,
                    'tax_rate'        => $invoiced->first()->tax_rate,
                    'amount'          => $difference,
                    'source'          => RentalCharge::SOURCE_SYSTEM,
                    'meta'            => ['unit' => 'adjustment'],
                ]);
            }

            return;
        }

        foreach ($quote->lines as $line) {
            RentalCharge::create([
                'company_uuid'    => $rental->company_uuid,
                'created_by_uuid' => session('user'),
                'rental_uuid'     => $rental->uuid,
                'type'            => $line->type,
                'description'     => $line->description(),
                'quantity'        => $line->quantity,
                'unit_price'      => $line->unitPrice,
                'tax_rate'        => $line->taxRate,
                'amount'          => $line->amount,
                'source'          => RentalCharge::SOURCE_SYSTEM,
                'meta'            => ['unit' => $line->unit],
            ]);
        }
    }

    protected function planFor(?string $vehicleUuid, ?string $planUuid): RentalRatePlan
    {
        $planUuid ??= RentalVehicle::query()->where('company_uuid', $this->company())->where('vehicle_uuid', $vehicleUuid)->value('rate_plan_uuid');
        if (!$planUuid) {
            throw RentalRefused::noRatePlan();
        }

        $plan = RentalRatePlan::query()->where('company_uuid', $this->company())->where(fn ($query) => $query->where('uuid', $planUuid)->orWhere('public_id', $planUuid))->first();
        if (!$plan) {
            throw RentalRefused::unknown('rate plan');
        }

        return $plan;
    }

    /** The plan's prices as a rental keeps them. */
    protected function ratesOf(RentalRatePlan $plan): array
    {
        $rates = ['uuid' => $plan->uuid];
        foreach (static::RATE_FIELDS as $field) {
            $rates[$field] = $plan->{$field};
        }

        return $rates;
    }

    /** The plan's grace period, or the company's when the plan has none. */
    protected function graceOf(array $rates): int
    {
        return (int) ($rates['grace_minutes'] ?? RentalSettings::value('grace_minutes'));
    }

    protected function bookingOf(Rental $rental): RentalBooking
    {
        return $rental->booking()->firstOrFail();
    }

    /** The rental, read again under its row lock: another change may have moved it on meanwhile. */
    protected function lock(Rental $rental): Rental
    {
        return Rental::query()->where('uuid', $rental->uuid)->lockForUpdate()->firstOrFail();
    }

    protected function company(): ?string
    {
        return session('company');
    }

    protected function connection(): ConnectionInterface
    {
        return (new Rental())->getConnection();
    }
}
