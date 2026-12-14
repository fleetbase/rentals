<?php

namespace Fleetbase\Rentals\Http\Controllers\Internal\v1;

use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\Models\File;
use Fleetbase\Rentals\Http\Controllers\RentalsResourceController;
use Fleetbase\Rentals\Http\Requests\Internal\RenterProfileRequest;
use Fleetbase\Rentals\Http\Requests\Internal\UpdateRenterProfileRequest;
use Fleetbase\Rentals\Models\RentalRenterProfile;
use Fleetbase\Rentals\Services\RenterDocuments;
use Fleetbase\Rentals\Support\Permissions;
use Fleetbase\Rentals\Support\RentalSettings;
use Fleetbase\Support\Http;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/**
 * Renter profiles: a Fleet-Ops contact's driving licence and identity details, and the scans.
 *
 * The scans sit behind "view-documents" on top of the route's own permission, are handed out
 * only as short-lived links, and every link handed out is logged on the profile.
 */
class RenterProfileController extends RentalsResourceController
{
    public $resource = 'rental_renter_profile';

    public $createRequest = RenterProfileRequest::class;

    public $updateRequest = UpdateRenterProfileRequest::class;

    /** What a create or update may set directly. */
    public const EDITABLE = ['licence_number', 'licence_country', 'licence_class', 'licence_expires_at', 'date_of_birth', 'id_document_type'];

    public const VIEW_DOCUMENTS = 'rentals view-documents rental-renter-profile';

    /** Kinds of scan a person can label a document as. */
    public const DOCUMENT_LABELS = ['licence_front', 'licence_back', 'id_document', 'other'];

    public function createRecord(Request $request)
    {
        try {
            $this->validateRequest($request);
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        }

        $input   = (array) $this->model->getApiPayloadFromRequest($request);
        $profile = RentalRenterProfile::withTrashed()->where('company_uuid', session('company'))->where('contact_uuid', $input['contact_uuid'])->first();
        if ($profile && !$profile->trashed()) {
            return response()->error('This contact already has a renter profile.');
        }

        // A contact whose profile was removed gets the same row back, emptied.
        $profile ??= new RentalRenterProfile(['company_uuid' => session('company'), 'contact_uuid' => $input['contact_uuid']]);
        if ($profile->trashed()) {
            $profile->restore();
            $profile->fill(array_fill_keys(array_merge(static::EDITABLE, ['id_number', 'verified_at', 'verified_by_uuid', 'purge_after', 'meta']), null));
        }

        $profile->created_by_uuid ??= session('user');
        $this->apply($profile, $input);

        return $this->respond($profile);
    }

    public function updateRecord(Request $request, string $id)
    {
        $profile = $this->findProfile($request, $id);
        if (!$profile) {
            return response()->error('Renter not found.', 404);
        }

        try {
            $this->validateRequest($request);
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        }

        $this->apply($profile, Arr::except((array) $this->model->getApiPayloadFromRequest($request), ['contact_uuid']));

        return $this->respond($profile);
    }

    /** Remove a profile and its scans. Rentals keep their own record of who drove. */
    public function deleteRecord($id, Request $request)
    {
        $profile = $this->findProfile($request, $id);
        if (!$profile) {
            return response()->error('Renter not found.', 404);
        }

        $documents = app(RenterDocuments::class);
        foreach ($profile->documents()->get() as $file) {
            $documents->delete($file);
        }

        $profile->fill(['id_number' => null])->save();
        $profile->delete();

        return $this->respond($profile);
    }

    /** Not offered: each profile's scans must be removed with it. */
    public function bulkDelete(Request $request)
    {
        return response()->error('Renters cannot be removed in bulk.');
    }

    /** The profile's scans, without links. Needs "view-documents". */
    public function documents(Request $request, string $id)
    {
        [$profile, $refusal] = $this->documentAccess($request, $id);
        if ($refusal) {
            return $refusal;
        }

        return response()->json(['documents' => $profile->documents()->get()->map(fn (File $file) => $this->documentSummary($file))->values()->all()]);
    }

    /** Add a scan. Needs "view-documents", and the company must keep scans. */
    public function uploadDocuments(Request $request, string $id)
    {
        [$profile, $refusal] = $this->documentAccess($request, $id);
        if ($refusal) {
            return $refusal;
        }

        if (!RentalSettings::value('store_document_files')) {
            return response()->error('Your company keeps licence and identity numbers only, without scans. This can be changed in Settings.');
        }

        $validator = Validator::make($request->all(), [
            'file'  => ['required', 'file', 'max:10240', 'mimes:jpg,jpeg,png,webp,heic,pdf'],
            'label' => ['nullable', 'in:' . implode(',', static::DOCUMENT_LABELS)],
        ], [
            'file.required' => 'Choose a file to upload.',
            'file.max'      => 'A scan can be at most 10 MB.',
            'file.mimes'    => 'Upload a photo (JPG, PNG, WebP or HEIC) or a PDF.',
            'label.in'      => 'Label the scan as the licence front, licence back, identity document or other.',
        ]);
        if ($validator->fails()) {
            return response()->error($validator->errors()->all());
        }

        $file = app(RenterDocuments::class)->store($profile, $request->file('file'), $request->input('label'));

        return response()->json(['document' => $this->documentSummary($file)]);
    }

    /** A link to one scan that works for a few minutes. Needs "view-documents"; logged on the profile. */
    public function viewDocuments(Request $request, string $id, string $file)
    {
        [$profile, $refusal] = $this->documentAccess($request, $id);
        if ($refusal) {
            return $refusal;
        }

        $document = $profile->documents()->where('uuid', $file)->first();
        if (!$document) {
            return response()->error('Document not found.', 404);
        }

        $documents = app(RenterDocuments::class);
        $documents->logView($profile, $document);

        return response()->json(['url' => $documents->link($document), 'expires_in' => RenterDocuments::LINK_MINUTES * 60]);
    }

    /** Remove one scan. Needs "view-documents" and "update". */
    public function deleteDocuments(Request $request, string $id, string $file)
    {
        [$profile, $refusal] = $this->documentAccess($request, $id);
        if ($refusal) {
            return $refusal;
        }

        $document = $profile->documents()->where('uuid', $file)->first();
        if (!$document) {
            return response()->error('Document not found.', 404);
        }

        app(RenterDocuments::class)->delete($document);

        return response()->json(['status' => 'OK']);
    }

    /** Serve a scan for a signed link. The signature, checked by the route, is the permission. */
    public function downloadDocument(Request $request, string $file)
    {
        $document = File::query()->where('uuid', $file)->where('type', RentalRenterProfile::DOCUMENT_TYPE)->first();
        if (!$document) {
            return response()->error('Document not found.', 404);
        }

        return app('filesystem')->disk($document->disk)->response($document->path, $document->original_filename, ['Cache-Control' => 'private, no-store']);
    }

    /** @return array{0: RentalRenterProfile|null, 1: mixed} the profile, or the response refusing access */
    protected function documentAccess(Request $request, string $id): array
    {
        if (!app(Permissions::class)->allows(static::VIEW_DOCUMENTS)) {
            return [null, response()->error('You do not have permission to view licence and identity documents.', 403)];
        }

        $profile = $this->findProfile($request, $id);
        if (!$profile) {
            return [null, response()->error('Renter not found.', 404)];
        }

        return [$profile, null];
    }

    protected function apply(RentalRenterProfile $profile, array $input): void
    {
        $profile->fill(Arr::only($input, static::EDITABLE));
        if (isset($input['licence_country'])) {
            $profile->licence_country = strtoupper($input['licence_country']);
        }

        // An empty identity number leaves the stored one alone: the console never has it to send back.
        if (!empty($input['id_number'])) {
            $profile->id_number = $input['id_number'];
        }

        if (array_key_exists('verified', $input)) {
            $verified = filter_var($input['verified'], FILTER_VALIDATE_BOOLEAN);
            if ($verified && !$profile->verified_at) {
                $profile->fill(['verified_at' => now(), 'verified_by_uuid' => session('user')]);
            } elseif (!$verified) {
                $profile->fill(['verified_at' => null, 'verified_by_uuid' => null]);
            }
        }

        if (array_key_exists('notes', $input)) {
            $profile->meta = array_merge($profile->meta ?? [], ['notes' => $input['notes']]);
        }

        $profile->save();
    }

    /** @return array<string, mixed> */
    protected function documentSummary(File $file): array
    {
        return [
            'uuid'         => $file->uuid,
            'name'         => $file->original_filename,
            'label'        => $file->caption,
            'content_type' => $file->content_type,
            'size'         => (int) $file->file_size,
            'created_at'   => $file->created_at?->toIso8601ZuluString(),
        ];
    }

    /** A profile of the caller's company, by uuid (console) or public id, within the caller's directives. */
    protected function findProfile(Request $request, string $id): ?RentalRenterProfile
    {
        $builder = RentalRenterProfile::query()
            ->where('company_uuid', session('company'))
            ->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id));

        return $this->model->applyDirectivesToQuery($request, $builder)->first();
    }

    protected function respond(RentalRenterProfile $profile)
    {
        if (Http::isInternalRequest()) {
            $this->resource::wrap($this->resourceSingularlName);
        }

        return new $this->resource($profile->trashed() ? $profile : $profile->fresh(['contact']));
    }
}
