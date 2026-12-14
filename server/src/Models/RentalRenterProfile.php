<?php

namespace Fleetbase\Rentals\Models;

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\Models\File;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Licence and identity details for a Fleet-Ops contact who drives a rented vehicle.
 *
 * The identity number is encrypted at rest and is never used to look anything up. Document
 * scans are core files with this profile as their subject and the type {@see DOCUMENT_TYPE};
 * they are stored privately and only handed out as short-lived signed links.
 *
 * @property string                          $uuid
 * @property string                          $contact_uuid
 * @property string|null                     $licence_number
 * @property \Illuminate\Support\Carbon|null $licence_expires_at
 * @property string|null                     $id_number
 */
class RentalRenterProfile extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use SoftDeletes;

    /** The core file type of a licence or identity scan. */
    public const DOCUMENT_TYPE = 'rental-renter-document';

    public const ID_DOCUMENT_TYPES = ['passport', 'national_id', 'residence_permit', 'other'];

    protected $table = 'rental_renter_profiles';

    protected $publicIdType = 'renter';

    protected $fillable = [
        'company_uuid',
        'created_by_uuid',
        'contact_uuid',
        'licence_number',
        'licence_country',
        'licence_class',
        'licence_expires_at',
        'date_of_birth',
        'id_document_type',
        'id_number',
        'verified_at',
        'verified_by_uuid',
        'purge_after',
        'meta',
    ];

    protected $hidden = ['id_number'];

    protected $casts = [
        'licence_expires_at' => 'date',
        'date_of_birth'      => 'date',
        'verified_at'        => 'datetime',
        'purge_after'        => 'datetime',
        'id_number'          => 'encrypted',
        'meta'               => 'array',
    ];

    /** The Fleet-Ops contact. */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_uuid', 'uuid')->withoutGlobalScopes();
    }

    /** Licence and identity scans. */
    public function documents(): HasMany
    {
        return $this->hasMany(File::class, 'subject_uuid', 'uuid')->where('type', static::DOCUMENT_TYPE)->latest();
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }

    public function isLicenceExpired(): bool
    {
        return $this->licence_expires_at !== null && $this->licence_expires_at->copy()->endOfDay()->isPast();
    }

    /** The identity number with all but its last four characters hidden. */
    public function maskedIdNumber(): ?string
    {
        $number = $this->id_number;
        if ($number === null || $number === '') {
            return null;
        }

        $visible = mb_substr($number, -4);

        return str_repeat('•', max(0, mb_strlen($number) - mb_strlen($visible))) . $visible;
    }
}
