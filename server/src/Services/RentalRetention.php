<?php

namespace Fleetbase\Rentals\Services;

use Fleetbase\Models\File;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalRenterProfile;
use Fleetbase\Rentals\Support\RentalSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;

/**
 * How long a renter's licence and identity details are kept. When a rental ends (closed,
 * cancelled or no-show) the renter's profile is marked to be purged once the company's
 * retention period has passed; a later rental moves the date on. The daily purge removes the
 * document scans and blanks the identity fields of profiles past their date, unless the renter
 * has a rental that has not ended. The profile itself, and the rentals, stay.
 */
class RentalRetention
{
    /** Rentals still running: their renter's details are needed. */
    public const OPEN = [Rental::STATUS_QUOTE, Rental::STATUS_RESERVED, Rental::STATUS_ACTIVE, Rental::STATUS_RETURNED];

    /** The fields blanked by the purge. */
    public const PURGED_FIELDS = [
        'licence_number',
        'licence_country',
        'licence_class',
        'licence_expires_at',
        'date_of_birth',
        'id_document_type',
        'id_number',
        'verified_at',
        'verified_by_uuid',
    ];

    public function __construct(protected RenterDocuments $documents)
    {
    }

    /** Mark the rental's renter to be purged after the retention period, counted from when it ended. */
    public function schedule(Rental $rental, ?Carbon $endedAt = null): void
    {
        $profile = $rental->renter_profile_uuid ? RentalRenterProfile::query()->where('uuid', $rental->renter_profile_uuid)->first() : null;
        if (!$profile) {
            return;
        }

        $days = (int) RentalSettings::forCompany($rental->company_uuid)['retention_days'];
        $date = ($endedAt ?? Carbon::now())->copy()->addDays($days);

        if ($profile->purge_after === null || $profile->purge_after->lessThan($date)) {
            $profile->purge_after = $date;
            $profile->save();
        }
    }

    /**
     * Purge every profile past its date whose renter has no rental still running.
     *
     * @return array{profiles: int, documents: int, failed: int}
     */
    public function purge(?Carbon $now = null): array
    {
        $now    = $now ?? Carbon::now();
        $result = ['profiles' => 0, 'documents' => 0, 'failed' => 0];

        RentalRenterProfile::query()
            ->whereNotNull('purge_after')
            ->where('purge_after', '<=', $now)
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('rentals')
                    ->whereColumn('rentals.renter_profile_uuid', 'rental_renter_profiles.uuid')
                    ->whereIn('rentals.status', static::OPEN)
                    ->whereNull('rentals.deleted_at');
            })
            ->chunkById(100, function ($profiles) use (&$result, $now) {
                foreach ($profiles as $profile) {
                    try {
                        $result['documents'] += $this->purgeProfile($profile, $now);
                        $result['profiles']++;
                    } catch (\Throwable $e) {
                        $result['failed']++;
                        Log::warning('Rentals: a renter profile could not be purged.', ['profile' => $profile->uuid, 'error' => $e->getMessage()]);
                    }
                }
            });

        return $result;
    }

    /** Remove one profile's scans and identity details. Returns how many documents were removed. */
    public function purgeProfile(RentalRenterProfile $profile, ?Carbon $now = null): int
    {
        $files = File::withTrashed()->where('subject_uuid', $profile->uuid)->where('type', RentalRenterProfile::DOCUMENT_TYPE)->get();
        foreach ($files as $file) {
            if ($file->path && $file->disk) {
                Storage::disk($file->disk)->delete($file->path);
            }
            $file->forceDelete();
        }

        $profile->fill(array_fill_keys(static::PURGED_FIELDS, null));
        $profile->purge_after = null;
        $profile->meta        = array_merge($profile->meta ?? [], ['purged_at' => ($now ?? Carbon::now())->toIso8601ZuluString()]);
        $profile->save();

        Activity::create([
            'log_name'     => 'rentals',
            'description'  => 'Purged renter documents and identity details',
            'event'        => 'purged',
            'subject_type' => RentalRenterProfile::class,
            'subject_id'   => $profile->uuid,
            'company_id'   => $profile->company_uuid,
            'properties'   => ['documents' => $files->count()],
        ]);

        return $files->count();
    }
}
