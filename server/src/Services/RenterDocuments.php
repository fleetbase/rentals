<?php

namespace Fleetbase\Rentals\Services;

use Fleetbase\Models\File;
use Fleetbase\Models\User;
use Fleetbase\Rentals\Models\RentalRenterProfile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

/**
 * Licence and identity scans. They are stored privately, under a random name, and handed out
 * only as links that stop working after a few minutes. Every link handed out is logged.
 */
class RenterDocuments
{
    /** How long a link to a document works. */
    public const LINK_MINUTES = 5;

    public const ROUTE = 'rentals.renter-documents.download';

    public function store(RentalRenterProfile $profile, UploadedFile $upload, ?string $label = null): File
    {
        $disk      = $this->disk();
        $extension = strtolower($upload->getClientOriginalExtension() ?: ($upload->guessExtension() ?: 'bin'));
        $folder    = sprintf('rentals/renter-documents/%s', $profile->company_uuid);
        $path      = Storage::disk($disk)->putFileAs($folder, $upload, Str::uuid() . '.' . $extension, ['visibility' => 'private']);

        return File::create([
            'company_uuid'      => $profile->company_uuid,
            'uploader_uuid'     => session('user'),
            'subject_uuid'      => $profile->uuid,
            'subject_type'      => RentalRenterProfile::class,
            'disk'              => $disk,
            'path'              => $path,
            'original_filename' => $upload->getClientOriginalName(),
            'content_type'      => $upload->getClientMimeType(),
            'file_size'         => $upload->getSize(),
            'type'              => RentalRenterProfile::DOCUMENT_TYPE,
            'caption'           => $label,
        ]);
    }

    /** A short-lived link to the document: the storage's own signed URL, or a signed route to this server. */
    public function link(File $file): string
    {
        $expires = now()->addMinutes(static::LINK_MINUTES);

        if (in_array(config('filesystems.disks.' . $file->disk . '.driver'), ['s3', 'gcs'], true)) {
            return Storage::disk($file->disk)->temporaryUrl($file->path, $expires);
        }

        return URL::temporarySignedRoute(static::ROUTE, $expires, ['file' => $file->uuid]);
    }

    /** Record that someone opened a document, on the profile's activity log (core's activity table). */
    public function logView(RentalRenterProfile $profile, File $file): void
    {
        Activity::create([
            'log_name'     => 'rentals',
            'description'  => 'Viewed a renter document',
            'event'        => 'document_viewed',
            'subject_type' => RentalRenterProfile::class,
            'subject_id'   => $profile->uuid,
            'causer_type'  => session('user') ? User::class : null,
            'causer_id'    => session('user'),
            'company_id'   => $profile->company_uuid,
            'properties'   => ['file_uuid' => $file->uuid, 'name' => $file->original_filename],
        ]);
    }

    /** Remove a document from storage and from the profile. */
    public function delete(File $file): void
    {
        Storage::disk($file->disk)->delete($file->path);
        $file->delete();
    }

    /** Where documents are kept: the rentals setting, else the default disk. */
    public function disk(): string
    {
        return (string) (config('rentals.documents.disk') ?: config('filesystems.default', 'local'));
    }
}
