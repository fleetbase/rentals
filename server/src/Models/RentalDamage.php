<?php

namespace Fleetbase\Rentals\Models;

use Fleetbase\Models\File;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A mark on a vehicle: recorded at check-out as already there, or found at check-in. Together
 * they are the vehicle's damage history. Estimated costs are minor units in the rental's currency.
 */
class RentalDamage extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use SoftDeletes;

    public const SEVERITIES = ['minor', 'moderate', 'major'];

    protected $table = 'rental_damages';

    protected $publicIdType = 'damage';

    protected $fillable = [
        'company_uuid',
        'created_by_uuid',
        'rental_uuid',
        'handover_uuid',
        'vehicle_uuid',
        'area',
        'description',
        'severity',
        'pre_existing',
        'estimated_cost',
        'chargeable',
        'meta',
    ];

    protected $casts = [
        'pre_existing'   => 'boolean',
        'chargeable'     => 'boolean',
        'estimated_cost' => 'integer',
        'meta'           => 'array',
    ];

    protected $attributes = [
        'pre_existing' => false,
        'chargeable'   => false,
    ];

    public function rental(): BelongsTo
    {
        return $this->belongsTo(Rental::class, 'rental_uuid', 'uuid');
    }

    public function handover(): BelongsTo
    {
        return $this->belongsTo(RentalHandover::class, 'handover_uuid', 'uuid');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(File::class, 'subject_uuid', 'uuid')->where('type', RentalHandover::PHOTO_TYPE);
    }
}
