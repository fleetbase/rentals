<?php

namespace Fleetbase\Rentals\Models;

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Models\Vendor;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One rental agreement, from quote to closed.
 *
 * The status only changes through {@see \Fleetbase\Rentals\Services\RentalLifecycle}, which
 * guards every step. A quote holds nothing; confirming it books the vehicle, allocates the
 * rental number and copies the rates, so later edits to the rate plan leave it unchanged.
 *
 * @property string                          $uuid
 * @property string|null                     $number
 * @property string                          $status
 * @property string|null                     $customer_uuid
 * @property string|null                     $customer_type
 * @property string|null                     $renter_profile_uuid
 * @property string|null                     $vehicle_uuid
 * @property string|null                     $rate_plan_uuid
 * @property array|null                      $rates
 * @property \Illuminate\Support\Carbon|null $pickup_at
 * @property \Illuminate\Support\Carbon|null $return_due_at
 * @property string|null                     $currency
 * @property int                             $estimated_total
 * @property int                             $deposit_amount
 * @property string|null                     $deposit_status
 * @property int                             $deposit_applied
 * @property \Illuminate\Support\Carbon|null $closed_at
 * @property \Illuminate\Support\Carbon|null $paid_at
 */
class Rental extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use SoftDeletes;

    public const STATUS_QUOTE     = 'quote';
    public const STATUS_RESERVED  = 'reserved';
    public const STATUS_ACTIVE    = 'active';
    public const STATUS_RETURNED  = 'returned';
    public const STATUS_CLOSED    = 'closed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_NO_SHOW   = 'no_show';

    /** The deposit: due until it comes in, then held until it is refunded or goes towards the invoice. */
    public const DEPOSIT_DUE      = 'due';
    public const DEPOSIT_HELD     = 'held';
    public const DEPOSIT_REFUNDED = 'refunded';
    public const DEPOSIT_APPLIED  = 'applied';

    public const DEPOSIT_METHODS = ['cash', 'card', 'bank_transfer', 'other'];

    public const STATUSES = [
        self::STATUS_QUOTE,
        self::STATUS_RESERVED,
        self::STATUS_ACTIVE,
        self::STATUS_RETURNED,
        self::STATUS_CLOSED,
        self::STATUS_CANCELLED,
        self::STATUS_NO_SHOW,
    ];

    /** The customer types a rental accepts, by the names the console sends. */
    public const CUSTOMER_TYPES = [
        'contact'           => Contact::class,
        'vendor'            => Vendor::class,
        'fleet-ops:contact' => Contact::class,
        'fleet-ops:vendor'  => Vendor::class,
        Contact::class      => Contact::class,
        Vendor::class       => Vendor::class,
    ];

    protected $table = 'rentals';

    protected $publicIdType = 'rental';

    protected $fillable = [
        'company_uuid',
        'created_by_uuid',
        'number',
        'status',
        'kind',
        'customer_uuid',
        'customer_type',
        'renter_profile_uuid',
        'vehicle_uuid',
        'rate_plan_uuid',
        'rates',
        'pickup_at',
        'return_due_at',
        'picked_up_at',
        'returned_at',
        'pickup_place_uuid',
        'return_place_uuid',
        'included_distance',
        'currency',
        'estimated_total',
        'total',
        'deposit_amount',
        'deposit_status',
        'deposit_method',
        'deposit_applied',
        'deposit_received_at',
        'deposit_refund_due_at',
        'deposit_settled_at',
        'closed_at',
        'paid_at',
        'external_contract_ref',
        'agreement_file_uuid',
        'statement_file_uuid',
        'invoice_uuid',
        'terms',
        'cancelled_at',
        'cancel_reason',
        'meta',
    ];

    protected $casts = [
        'rates'                 => 'array',
        'terms'                 => 'array',
        'meta'                  => 'array',
        'pickup_at'             => 'datetime',
        'return_due_at'         => 'datetime',
        'picked_up_at'          => 'datetime',
        'returned_at'           => 'datetime',
        'deposit_refund_due_at' => 'datetime',
        'deposit_received_at'   => 'datetime',
        'deposit_settled_at'    => 'datetime',
        'closed_at'             => 'datetime',
        'paid_at'               => 'datetime',
        'cancelled_at'          => 'datetime',
        'deposit_applied'       => 'integer',
        'included_distance'     => 'integer',
        'estimated_total'       => 'integer',
        'total'                 => 'integer',
        'deposit_amount'        => 'integer',
    ];

    protected $attributes = [
        'status'          => self::STATUS_QUOTE,
        'kind'            => 'rental',
        'estimated_total' => 0,
        'total'           => 0,
        'deposit_amount'  => 0,
        'deposit_applied' => 0,
    ];

    /** The Fleet-Ops contact or vendor who rents. */
    public function customer(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'customer_type', 'customer_uuid', 'uuid')->withoutGlobalScopes();
    }

    /** The Fleet-Ops vehicle. */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_uuid', 'uuid');
    }

    public function ratePlan(): BelongsTo
    {
        return $this->belongsTo(RentalRatePlan::class, 'rate_plan_uuid', 'uuid');
    }

    /** The licence holder who drives. */
    public function renterProfile(): BelongsTo
    {
        return $this->belongsTo(RentalRenterProfile::class, 'renter_profile_uuid', 'uuid');
    }

    /** The booking that holds the vehicle, while one does. */
    public function booking(): HasOne
    {
        return $this->hasOne(RentalBooking::class, 'rental_uuid', 'uuid')->holding()->latest('starts_at');
    }

    public function handovers(): HasMany
    {
        return $this->hasMany(RentalHandover::class, 'rental_uuid', 'uuid');
    }

    public function damages(): HasMany
    {
        return $this->hasMany(RentalDamage::class, 'rental_uuid', 'uuid');
    }

    /** The signed agreement PDF, a core file. */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(\Fleetbase\Models\File::class, 'agreement_file_uuid', 'uuid');
    }

    public function charges(): HasMany
    {
        return $this->hasMany(RentalCharge::class, 'rental_uuid', 'uuid');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isQuote(): bool
    {
        return $this->status === self::STATUS_QUOTE;
    }

    public function isReturned(): bool
    {
        return $this->status === self::STATUS_RETURNED;
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }

    /** Whether charges can still be added, changed or waived: from quote until the rental closes. */
    public function chargesOpen(): bool
    {
        return in_array($this->status, [self::STATUS_QUOTE, self::STATUS_RESERVED, self::STATUS_ACTIVE, self::STATUS_RETURNED], true);
    }

    /**
     * Where the deposit stands. A rental confirmed before deposits were tracked has no status
     * yet: it is due when there is an amount, and there is nothing to track when there is none.
     */
    public function depositState(): ?string
    {
        if ($this->deposit_status) {
            return $this->deposit_status;
        }

        return $this->deposit_amount > 0 ? self::DEPOSIT_DUE : null;
    }

    /** The part of the deposit still held: received, and neither refunded nor applied. */
    public function depositHeld(): int
    {
        return $this->depositState() === self::DEPOSIT_HELD ? max(0, $this->deposit_amount - $this->deposit_applied) : 0;
    }

    /** The lines that are charged: every line not waived. */
    public function billableCharges(): HasMany
    {
        return $this->charges()->whereNull('waived_at');
    }

    /** The Ledger invoices raised for the rental, the last one first. */
    public function invoiceUuids(): array
    {
        $uuids = array_values(array_filter((array) ($this->meta['invoice_uuids'] ?? [])));
        if ($this->invoice_uuid && !in_array($this->invoice_uuid, $uuids, true)) {
            $uuids[] = $this->invoice_uuid;
        }

        return array_reverse($uuids);
    }

    /** The class name stored for a customer type the console sent, or null when it is not one. */
    public static function customerClass(?string $type): ?string
    {
        return $type === null ? null : (self::CUSTOMER_TYPES[$type] ?? null);
    }

    /** The console's name for the customer type: contact or vendor. */
    public function customerKind(): ?string
    {
        return match ($this->customer_type) {
            Contact::class => 'contact',
            Vendor::class  => 'vendor',
            default        => null,
        };
    }

    /** Whether the renter's licence runs out before the vehicle is due back. */
    public function licenceExpiresBeforeReturn(): bool
    {
        $expires = $this->renterProfile?->licence_expires_at;

        return $expires !== null && $this->return_due_at !== null && $expires->copy()->endOfDay()->lessThan($this->return_due_at);
    }

    /** How the rental is named to people: its number once it has one. */
    public function reference(): string
    {
        return $this->number ? sprintf('rental %s', $this->number) : sprintf('quote %s', $this->public_id);
    }
}
