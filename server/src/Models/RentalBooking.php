<?php

namespace Fleetbase\Rentals\Models;

use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Time a vehicle is held, by a rental or by a manual block. This is the only table the
 * calendar and the overlap check read. A booking occupies [starts_at, ends_at): one that
 * ends at 10:00 does not clash with one that starts at 10:00.
 *
 * Bookings are written only through {@see \Fleetbase\Rentals\Services\BookingService},
 * which holds the vehicle's lock while it checks for overlap.
 *
 * @property string                     $uuid
 * @property string                     $public_id
 * @property string                     $company_uuid
 * @property string                     $vehicle_uuid
 * @property \Illuminate\Support\Carbon $starts_at
 * @property \Illuminate\Support\Carbon $ends_at
 * @property string                     $kind
 * @property string                     $status
 * @property string|null                $rental_uuid
 * @property string|null                $reason
 */
class RentalBooking extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use SoftDeletes;

    public const KIND_RENTAL = 'rental';
    public const KIND_BLOCK  = 'block';
    public const KINDS       = [self::KIND_RENTAL, self::KIND_BLOCK];

    public const STATUS_HELD     = 'held';
    public const STATUS_ACTIVE   = 'active';
    public const STATUS_RELEASED = 'released';

    /** The statuses that keep the vehicle from being booked again. */
    public const HOLDING = [self::STATUS_HELD, self::STATUS_ACTIVE];

    protected $table = 'rental_bookings';

    protected $publicIdType = 'booking';

    protected $fillable = [
        'company_uuid',
        'created_by_uuid',
        'vehicle_uuid',
        'starts_at',
        'ends_at',
        'kind',
        'status',
        'rental_uuid',
        'reason',
        'meta',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at'   => 'datetime',
        'meta'      => 'array',
    ];

    protected $attributes = [
        'kind'   => self::KIND_RENTAL,
        'status' => self::STATUS_HELD,
    ];

    /** The Fleet-Ops vehicle. */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_uuid', 'uuid');
    }

    /** The rental the booking holds the vehicle for; none for a block. */
    public function rental(): BelongsTo
    {
        return $this->belongsTo(Rental::class, 'rental_uuid', 'uuid');
    }

    /** Bookings that still hold their vehicle. */
    public function scopeHolding(Builder $query): Builder
    {
        return $query->whereIn('status', static::HOLDING);
    }

    public function isBlock(): bool
    {
        return $this->kind === static::KIND_BLOCK;
    }

    public function isReleased(): bool
    {
        return $this->status === static::STATUS_RELEASED;
    }

    /** How the booking is named to people: a block by its reason, a rental by its number. */
    public function reference(): string
    {
        if ($this->isBlock()) {
            return $this->reason ? sprintf('a block (%s)', $this->reason) : sprintf('block %s', $this->public_id);
        }

        return $this->rental ? $this->rental->reference() : sprintf('booking %s', $this->public_id);
    }
}
