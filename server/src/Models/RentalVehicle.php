<?php

namespace Fleetbase\Rentals\Models;

use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A Fleet-Ops vehicle the company rents out. There is one row per vehicle and company;
 * booking the vehicle locks this row, so bookings for one vehicle never interleave.
 *
 * @property string      $uuid
 * @property string      $public_id
 * @property string      $company_uuid
 * @property string      $vehicle_uuid
 * @property string|null $class
 * @property string|null $rate_plan_uuid
 * @property bool        $active
 * @property string|null $notes
 */
class RentalVehicle extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use SoftDeletes;

    protected $table = 'rental_vehicles';

    protected $publicIdType = 'rental_vehicle';

    protected $fillable = [
        'company_uuid',
        'created_by_uuid',
        'vehicle_uuid',
        'class',
        'rate_plan_uuid',
        'active',
        'notes',
        'meta',
    ];

    protected $casts = [
        'active' => 'boolean',
        'meta'   => 'array',
    ];

    protected $attributes = [
        'active' => true,
    ];

    /** The Fleet-Ops vehicle. */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_uuid', 'uuid');
    }

    /** The plan new rentals of this vehicle are priced with, unless another is chosen. */
    public function ratePlan(): BelongsTo
    {
        return $this->belongsTo(RentalRatePlan::class, 'rate_plan_uuid', 'uuid');
    }
}
