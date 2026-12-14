<?php

namespace Fleetbase\Rentals\Http\Requests\Internal;

use Fleetbase\Http\Requests\FleetbaseRequest;
use Fleetbase\Rentals\Models\RentalRatePlan;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validates a rate plan on create. Amounts are integers in the currency's minor unit.
 */
class RentalRatePlanRequest extends FleetbaseRequest
{
    public const NO_PRICE = 'A rate plan needs at least one of the hourly, daily, weekly or monthly rates.';

    public function authorize(): bool
    {
        return true;
    }

    /** Whether a field may be left out (an update sends only what changed). */
    protected function presence(): string
    {
        return 'required';
    }

    public function rules(): array
    {
        $presence = $this->presence();
        $amount   = ['nullable', 'integer', 'min:0'];

        return [
            'name'                      => [$presence, 'string', 'max:191'],
            'description'               => ['nullable', 'string'],
            'currency'                  => [$presence, 'string', 'size:3'],
            'hourly_rate'               => $amount,
            'daily_rate'                => $amount,
            'weekly_rate'               => $amount,
            'monthly_rate'              => $amount,
            'included_distance_per_day' => ['nullable', 'integer', 'min:0'],
            'distance_unit'             => ['sometimes', Rule::in(['km', 'mi'])],
            'excess_distance_rate'      => $amount,
            'deposit_amount'            => ['sometimes', 'integer', 'min:0'],
            'tax_rate'                  => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'grace_minutes'             => ['nullable', 'integer', 'min:0', 'max:1440'],
            'late_fee_per_hour'         => $amount,
            'status'                    => ['sometimes', Rule::in([RentalRatePlan::STATUS_ACTIVE, RentalRatePlan::STATUS_INACTIVE])],
        ];
    }

    /** A plan must keep at least one price. */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $rates = array_merge($this->currentRates(), array_intersect_key($validator->getData(), array_flip(RentalRatePlan::RATE_UNITS)));

            if (collect($rates)->filter(fn ($rate) => $rate !== null && $rate !== '')->isEmpty()) {
                $validator->errors()->add('daily_rate', static::NO_PRICE);
            }
        });
    }

    /**
     * The rates the plan has before this request.
     *
     * @return array<string, int|null>
     */
    protected function currentRates(): array
    {
        return [];
    }
}
