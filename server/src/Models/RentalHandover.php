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
 * A check-out or a check-in: the readings, the checklist, the photos and damage found, and
 * the signatures. One of each kind per rental; neither changes once saved.
 */
class RentalHandover extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use SoftDeletes;

    public const KIND_CHECK_OUT = 'check_out';
    public const KIND_CHECK_IN  = 'check_in';
    public const KINDS          = [self::KIND_CHECK_OUT, self::KIND_CHECK_IN];

    /** Core file types of what a handover keeps. */
    public const PHOTO_TYPE     = 'rental_photo';
    public const SIGNATURE_TYPE = 'rental_signature';

    protected $table = 'rental_handovers';

    protected $publicIdType = 'handover';

    protected $fillable = [
        'company_uuid',
        'created_by_uuid',
        'rental_uuid',
        'kind',
        'performed_at',
        'performed_by_uuid',
        'odometer',
        'fuel_level',
        'checklist',
        'notes',
        'customer_signature_file_uuid',
        'staff_signature_file_uuid',
        'signer_name',
        'signed_at',
        'signature_evidence',
        'meta',
    ];

    protected $casts = [
        'performed_at'       => 'datetime',
        'signed_at'          => 'datetime',
        'odometer'           => 'integer',
        'fuel_level'         => 'integer',
        'checklist'          => 'array',
        'signature_evidence' => 'array',
        'meta'               => 'array',
    ];

    public function rental(): BelongsTo
    {
        return $this->belongsTo(Rental::class, 'rental_uuid', 'uuid');
    }

    public function damages(): HasMany
    {
        return $this->hasMany(RentalDamage::class, 'handover_uuid', 'uuid');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(File::class, 'subject_uuid', 'uuid')->where('type', static::PHOTO_TYPE);
    }

    public function isCheckOut(): bool
    {
        return $this->kind === static::KIND_CHECK_OUT;
    }
}
