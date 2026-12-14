<?php

namespace Fleetbase\Rentals\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A line that ends up on the rental's invoice. System lines (the base price now; distance,
 * late return and fuel at check-in) are written by the extension; manual lines by staff.
 */
class RentalCharge extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use SoftDeletes;

    public const TYPES = ['base', 'extra', 'excess_distance', 'late', 'fuel', 'damage', 'cleaning', 'fine', 'toll', 'discount'];

    /** The lines staff add by hand. A discount's amount is stored below zero. */
    public const MANUAL_TYPES = ['extra', 'damage', 'cleaning', 'fine', 'toll', 'discount'];

    public const SOURCE_SYSTEM = 'system';
    public const SOURCE_MANUAL = 'manual';

    protected $table = 'rental_charges';

    protected $publicIdType = 'charge';

    protected $fillable = [
        'company_uuid',
        'created_by_uuid',
        'rental_uuid',
        'type',
        'description',
        'quantity',
        'unit_price',
        'tax_rate',
        'amount',
        'source',
        'waived_at',
        'invoiced_at',
        'meta',
    ];

    protected $casts = [
        'quantity'    => 'float',
        'unit_price'  => 'integer',
        'tax_rate'    => 'float',
        'amount'      => 'integer',
        'waived_at'   => 'datetime',
        'invoiced_at' => 'datetime',
        'meta'        => 'array',
    ];

    protected $attributes = [
        'source' => self::SOURCE_MANUAL,
    ];

    public function rental(): BelongsTo
    {
        return $this->belongsTo(Rental::class, 'rental_uuid', 'uuid');
    }

    public function isManual(): bool
    {
        return $this->source === self::SOURCE_MANUAL;
    }

    public function isWaived(): bool
    {
        return $this->waived_at !== null;
    }

    public function isInvoiced(): bool
    {
        return $this->invoiced_at !== null;
    }

    /** The line with its tax, in minor units. */
    public function gross(): int
    {
        return $this->amount + $this->tax();
    }

    /** The tax on this line, in minor units. */
    public function tax(): int
    {
        return (int) round($this->amount * $this->tax_rate / 100, 0, PHP_ROUND_HALF_UP);
    }
}
