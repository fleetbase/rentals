<?php

namespace Fleetbase\Rentals\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * The prices a rentable vehicle is let at.
 *
 * Every amount is an integer in the minor unit of `currency` (cents for USD, whole units
 * for a currency without decimals). `tax_rate` is a percentage, exclusive of the price.
 *
 * @property string   $uuid
 * @property string   $public_id
 * @property string   $company_uuid
 * @property string   $name
 * @property string   $currency
 * @property int|null $hourly_rate
 * @property int|null $daily_rate
 * @property int|null $weekly_rate
 * @property int|null $monthly_rate
 * @property int|null $included_distance_per_day
 * @property string   $distance_unit
 * @property int|null $excess_distance_rate
 * @property int      $deposit_amount
 * @property float    $tax_rate
 * @property int|null $grace_minutes
 * @property int|null $late_fee_per_hour
 * @property string   $status
 */
class RentalRatePlan extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use SoftDeletes;

    public const STATUS_ACTIVE   = 'active';
    public const STATUS_INACTIVE = 'inactive';

    /** The units a rate can be charged by, smallest first. */
    public const RATE_UNITS = ['hourly_rate', 'daily_rate', 'weekly_rate', 'monthly_rate'];

    protected $table = 'rental_rate_plans';

    protected $publicIdType = 'rate_plan';

    protected $fillable = [
        'company_uuid',
        'created_by_uuid',
        'name',
        'description',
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
        'status',
        'meta',
    ];

    protected $casts = [
        'hourly_rate'               => 'integer',
        'daily_rate'                => 'integer',
        'weekly_rate'               => 'integer',
        'monthly_rate'              => 'integer',
        'included_distance_per_day' => 'integer',
        'excess_distance_rate'      => 'integer',
        'deposit_amount'            => 'integer',
        'tax_rate'                  => 'float',
        'grace_minutes'             => 'integer',
        'late_fee_per_hour'         => 'integer',
        'meta'                      => 'array',
    ];

    protected $attributes = [
        'distance_unit'  => 'km',
        'deposit_amount' => 0,
        'tax_rate'       => 0,
        'status'         => self::STATUS_ACTIVE,
    ];

    /** The rentable vehicles that use this plan by default. */
    public function vehicles(): HasMany
    {
        return $this->hasMany(RentalVehicle::class, 'rate_plan_uuid', 'uuid');
    }

    /** Whether new rentals may be priced with this plan. */
    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /** The rate units this plan has a price for, e.g. ['daily_rate', 'weekly_rate']. */
    public function pricedUnits(): array
    {
        return array_values(array_filter(self::RATE_UNITS, fn (string $unit) => $this->{$unit} !== null));
    }
}
