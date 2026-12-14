<?php

namespace Fleetbase\Rentals\Http\Controllers\Internal\v1;

use Fleetbase\Attributes\SkipAuthorizationCheck;
use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\Models\File;
use Fleetbase\Models\User;
use Fleetbase\Rentals\Exceptions\BookingRefused;
use Fleetbase\Rentals\Exceptions\RentalRefused;
use Fleetbase\Rentals\Http\Controllers\RentalsResourceController;
use Fleetbase\Rentals\Http\Requests\Internal\RentalRequest;
use Fleetbase\Rentals\Http\Requests\Internal\UpdateRentalRequest;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalCharge;
use Fleetbase\Rentals\Models\RentalDamage;
use Fleetbase\Rentals\Models\RentalHandover;
use Fleetbase\Rentals\Pricing\PriceLine;
use Fleetbase\Rentals\Pricing\PricingRefused;
use Fleetbase\Rentals\Pricing\ReturnCharges;
use Fleetbase\Rentals\Services\RentalCharges;
use Fleetbase\Rentals\Services\RentalClosing;
use Fleetbase\Rentals\Services\RentalDeposits;
use Fleetbase\Rentals\Services\RentalFiles;
use Fleetbase\Rentals\Services\RentalHandovers;
use Fleetbase\Rentals\Services\RentalLifecycle;
use Fleetbase\Rentals\Support\Permissions;
use Fleetbase\Rentals\Support\TodayList;
use Fleetbase\Support\Http;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/**
 * Rentals: quotes, reservations and everything after.
 *
 * Every write goes through the lifecycle service: a create makes a quote, an update changes a
 * quote or a reservation, and each status change has its own route and permission (confirm,
 * cancel, no-show). Nothing here sets a status directly.
 */
class RentalController extends RentalsResourceController
{
    public $resource = 'rental';

    public $createRequest = RentalRequest::class;

    public $updateRequest = UpdateRentalRequest::class;

    /** Make a quote. */
    public function createRecord(Request $request)
    {
        return $this->attempt($request, function (RentalLifecycle $lifecycle, array $input) {
            return $lifecycle->quote($input);
        });
    }

    /** Change a quote, or a reservation's dates, vehicle, customer or deposit. */
    public function updateRecord(Request $request, string $id)
    {
        $rental = $this->findRental($request, $id);
        if (!$rental) {
            return response()->error('Rental not found.', 404);
        }

        return $this->attempt($request, fn (RentalLifecycle $lifecycle, array $input) => $lifecycle->update($rental, $input));
    }

    /** Only a quote can be deleted. Anything confirmed is cancelled instead, and kept. */
    public function deleteRecord($id, Request $request)
    {
        $rental = $this->findRental($request, $id);
        if (!$rental) {
            return response()->error('Rental not found.', 404);
        }

        if (!$rental->isQuote()) {
            return response()->error('Only a quote can be deleted. Cancel a confirmed rental instead.');
        }

        $rental->charges()->delete();
        $rental->delete();

        return $this->respond($rental);
    }

    /** Not offered: rentals are cancelled one at a time, with a reason. */
    public function bulkDelete(Request $request)
    {
        return response()->error('Rentals cannot be removed in bulk.');
    }

    /** The price of a rental that has not been saved: shown while the form is filled in. */
    public function price(Request $request, RentalLifecycle $lifecycle)
    {
        $input     = (array) ($request->input('rental') ?? $request->all());
        $validator = Validator::make($input, (new RentalRequest())->rules(), (new RentalRequest())->messages());
        if ($validator->fails()) {
            return response()->error($validator->errors()->all());
        }

        try {
            return response()->json(['price' => $lifecycle->price($input)->toArray()]);
        } catch (RentalRefused|PricingRefused $e) {
            return response()->error($e->getMessage());
        }
    }

    /** Book the vehicle, number the rental and fix its rates. Guarded by "confirm rental". */
    public function confirm(Request $request, string $id)
    {
        return $this->step($request, $id, fn (RentalLifecycle $lifecycle, Rental $rental) => $lifecycle->confirm($rental));
    }

    /** Cancel a quote or a reservation. Guarded by "cancel rental". */
    public function cancel(Request $request, string $id)
    {
        return $this->step($request, $id, fn (RentalLifecycle $lifecycle, Rental $rental) => $lifecycle->cancel($rental, $this->reason($request)));
    }

    /**
     * The renter did not come. Checked here against "no-show rental": the route guard would look
     * for "noShow rental", which no role holds.
     */
    #[SkipAuthorizationCheck]
    public function noShow(Request $request, string $id)
    {
        if ($refused = $this->refuseUnless('no-show')) {
            return $refused;
        }

        return $this->step($request, $id, fn (RentalLifecycle $lifecycle, Rental $rental) => $lifecycle->noShow($rental, $this->reason($request)));
    }

    /** Hand the vehicle over: readings, checklist, photos, damage, signatures and the agreement. */
    #[SkipAuthorizationCheck]
    public function checkOut(Request $request, string $id)
    {
        if ($refused = $this->refuseUnless('check-out')) {
            return $refused;
        }

        return $this->handover($request, $id, fn (RentalHandovers $handovers, Rental $rental, array $input) => $handovers->checkOut($rental, $input, $this->evidence($request)));
    }

    /** Take the vehicle back: readings, new damage and the charges they add. */
    #[SkipAuthorizationCheck]
    public function checkIn(Request $request, string $id)
    {
        if ($refused = $this->refuseUnless('check-in')) {
            return $refused;
        }

        return $this->handover($request, $id, fn (RentalHandovers $handovers, Rental $rental, array $input) => $handovers->checkIn($rental, $input, $this->evidence($request)));
    }

    /** The charges a check-in with these readings would add, for review before it is saved. */
    #[SkipAuthorizationCheck]
    public function checkInPreview(Request $request, string $id)
    {
        if ($refused = $this->refuseUnless('check-in')) {
            return $refused;
        }

        $rental = $this->findRental($request, $id);
        if (!$rental) {
            return response()->error('Rental not found.', 404);
        }

        $input     = (array) $request->all();
        $validator = Validator::make($input, Arr::only(static::handoverRules(), ['odometer', 'fuel_eighths', 'damages', 'damages.*.area', 'damages.*.estimated_cost', 'damages.*.chargeable']), static::handoverMessages());
        if ($validator->fails()) {
            return response()->error($validator->errors()->all());
        }

        try {
            $lines = app(RentalHandovers::class)->previewCheckIn($rental, $input);
        } catch (RentalRefused $e) {
            return response()->error($e->getMessage(), 409);
        }

        return response()->json([
            'lines'    => array_map(fn (PriceLine $line) => $line->toArray(), $lines),
            'subtotal' => array_sum(array_map(fn (PriceLine $line) => $line->amount, $lines)),
            'tax'      => array_sum(array_map(fn (PriceLine $line) => $line->tax, $lines)),
            'currency' => $rental->currency,
        ]);
    }

    /**
     * The rental's handovers with links to their photos and signatures, the signed agreement,
     * and the damage already known on the vehicle from earlier rentals.
     */
    public function handovers(Request $request, string $id, RentalFiles $files)
    {
        $rental = $this->findRental($request, $id);
        if (!$rental) {
            return response()->error('Rental not found.', 404);
        }

        $photo  = fn (File $file) => ['uuid' => $file->uuid, 'name' => $file->original_filename, 'url' => $files->link($file)];
        $damage = fn (RentalDamage $damage) => [
            'uuid'           => $damage->uuid,
            'area'           => $damage->area,
            'description'    => $damage->description,
            'severity'       => $damage->severity,
            'pre_existing'   => $damage->pre_existing,
            'estimated_cost' => $damage->estimated_cost,
            'chargeable'     => $damage->chargeable,
            'created_at'     => $damage->created_at?->toIso8601ZuluString(),
            'photos'         => $damage->photos()->get()->map($photo)->values()->all(),
        ];
        $signature = fn (?string $uuid) => $uuid && ($file = File::query()->where('uuid', $uuid)->first()) ? $files->link($file) : null;
        $people    = User::query()->whereIn('uuid', $rental->handovers()->pluck('performed_by_uuid')->filter()->all())->pluck('name', 'uuid');

        $handovers = $rental->handovers()->orderBy('performed_at')->get()->map(fn (RentalHandover $handover) => [
            'uuid'          => $handover->uuid,
            'kind'          => $handover->kind,
            'performed_at'  => $handover->performed_at?->toIso8601ZuluString(),
            'performed_by'  => $people[$handover->performed_by_uuid] ?? null,
            'odometer'      => $handover->odometer,
            'fuel_eighths'  => $handover->fuel_level === null ? null : (int) round($handover->fuel_level / ReturnCharges::EIGHTH),
            'checklist'     => $handover->checklist ?? [],
            'notes'         => $handover->notes,
            'signer_name'   => $handover->signer_name,
            'signed_at'     => $handover->signed_at?->toIso8601ZuluString(),
            'signatures'    => ['customer' => $signature($handover->customer_signature_file_uuid), 'staff' => $signature($handover->staff_signature_file_uuid)],
            'document_hash' => $handover->signature_evidence['document_hash'] ?? null,
            'photos'        => $handover->photos()->get()->map($photo)->values()->all(),
            'damages'       => $handover->damages()->orderBy('created_at')->get()->map($damage)->values()->all(),
        ])->values()->all();

        $known = RentalDamage::query()
            ->where('company_uuid', $rental->company_uuid)
            ->where('vehicle_uuid', $rental->vehicle_uuid)
            ->where(fn ($query) => $query->whereNull('rental_uuid')->orWhere('rental_uuid', '!=', $rental->uuid))
            ->latest()
            ->limit(20)
            ->get()
            ->map($damage)
            ->values()
            ->all();

        $agreement = $rental->agreement;

        return response()->json([
            'handovers'    => $handovers,
            'known_damage' => $known,
            'agreement'    => $agreement ? ['uuid' => $agreement->uuid, 'name' => $agreement->original_filename, 'size' => $agreement->file_size, 'url' => $files->link($agreement)] : null,
            'vehicle'      => ['odometer' => $rental->vehicle?->getRawOriginal('odometer')],
        ]);
    }

    /** A photo taken during a handover, kept against the rental until the handover is saved. */
    #[SkipAuthorizationCheck]
    public function uploadPhoto(Request $request, string $id, RentalFiles $files)
    {
        if ($refused = $this->refuseUnless('check-out', 'check-in')) {
            return $refused;
        }

        $rental = $this->findRental($request, $id);
        if (!$rental) {
            return response()->error('Rental not found.', 404);
        }

        if (!in_array($rental->status, [Rental::STATUS_RESERVED, Rental::STATUS_ACTIVE], true)) {
            return response()->error('Photos are taken at check-out and check-in.', 409);
        }

        $validator = Validator::make($request->all(), ['file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,heic,heif', 'max:15360']], [
            'file.required' => 'Choose a photo to upload.',
            'file.file'     => 'Choose a photo to upload.',
            'file.mimes'    => 'Upload a photo: JPG, PNG, WebP or HEIC.',
            'file.max'      => 'A photo can be up to 15 MB.',
        ]);
        if ($validator->fails()) {
            return response()->error($validator->errors()->all());
        }

        $file = $files->storeUpload($rental, $request->file('file'), RentalHandover::PHOTO_TYPE);

        return response()->json(['photo' => ['uuid' => $file->uuid, 'name' => $file->original_filename, 'url' => $files->link($file)]]);
    }

    /** Remove a photo that has not been saved with a handover yet. */
    #[SkipAuthorizationCheck]
    public function deletePhoto(Request $request, string $id, string $file, RentalFiles $files)
    {
        if ($refused = $this->refuseUnless('check-out', 'check-in')) {
            return $refused;
        }

        $rental = $this->findRental($request, $id);
        if (!$rental) {
            return response()->error('Rental not found.', 404);
        }

        $photo = File::query()->where('uuid', $file)->where('subject_uuid', $rental->uuid)->where('subject_type', Rental::class)->where('type', RentalHandover::PHOTO_TYPE)->first();
        if (!$photo) {
            return response()->error('Photo not found. Photos saved with a handover are kept.', 404);
        }

        $files->delete($photo);

        return response()->json(['deleted' => true]);
    }

    /** A handover photo, signature or agreement, for a link the console was handed. */
    #[SkipAuthorizationCheck]
    public function downloadFile(Request $request, string $file)
    {
        $stored = File::query()->where('uuid', $file)->whereIn('type', [RentalHandover::PHOTO_TYPE, RentalHandover::SIGNATURE_TYPE, RentalFiles::AGREEMENT_TYPE])->first();
        if (!$stored) {
            return response()->error('File not found.', 404);
        }

        return app('filesystem')->disk($stored->disk)->response($stored->path, $stored->original_filename, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * The desk's day: pick-ups due up to the end of the day (late ones included), returns due
     * later today, overdue returns, and how many vehicles are out. The console sends the bounds
     * of its own day.
     */
    public function today(Request $request)
    {
        $end   = $this->dayBound($request->input('end')) ?? now()->endOfDay();
        $start = $this->dayBound($request->input('start')) ?? $end->copy()->subDay();
        $now   = now();
        $base  = fn () => $this->model->applyDirectivesToQuery($request, Rental::query()->where('company_uuid', session('company')));

        return response()->json([
            'pickups'  => TodayList::of($base()->where('status', Rental::STATUS_RESERVED)->where('pickup_at', '<', $end)->orderBy('pickup_at')->limit(50)->get()),
            'returns'  => TodayList::of($base()->where('status', Rental::STATUS_ACTIVE)->where('return_due_at', '>=', $now)->where('return_due_at', '<', $end)->orderBy('return_due_at')->limit(50)->get()),
            'overdue'  => TodayList::of($base()->where('status', Rental::STATUS_ACTIVE)->where('return_due_at', '<', $now)->orderBy('return_due_at')->limit(50)->get()),
            'out'      => $base()->where('status', Rental::STATUS_ACTIVE)->count(),
            'returned' => $base()->where('status', Rental::STATUS_RETURNED)->count(),
            'start'    => $start->toIso8601ZuluString(),
            'end'      => $end->toIso8601ZuluString(),
        ]);
    }

    /** Move an active rental's return time. Guarded by "extend rental". */
    public function extend(Request $request, string $id)
    {
        $validator = Validator::make((array) $request->all(), ['return_due_at' => ['required', 'date']], [
            'return_due_at.required' => 'Choose the new return time.',
            'return_due_at.date'     => 'Choose the new return time.',
        ]);
        if ($validator->fails()) {
            return response()->error($validator->errors()->all());
        }

        return $this->step($request, $id, fn (RentalLifecycle $lifecycle, Rental $rental) => $lifecycle->extend($rental, $request->input('return_due_at')));
    }

    /** Invoice the charges so far, before the rental closes. Guarded by "invoice rental". */
    public function invoice(Request $request, string $id)
    {
        return $this->bill($request, $id, fn (RentalClosing $closing, Rental $rental) => $closing->invoice($rental));
    }

    /** Close a returned rental: decide the deposit, bill what is left and lock it. Guarded by "close rental". */
    public function close(Request $request, string $id)
    {
        $validator = Validator::make((array) $request->all(), ['deposit' => ['nullable', 'in:' . implode(',', RentalClosing::DEPOSIT_DECISIONS)]], [
            'deposit.in' => 'Choose what happens to the deposit: refund it, put it towards the invoice, or keep holding it.',
        ]);
        if ($validator->fails()) {
            return response()->error($validator->errors()->all());
        }

        return $this->bill($request, $id, fn (RentalClosing $closing, Rental $rental) => $closing->close($rental, $request->input('deposit')));
    }

    /** The deposit came in. Checked against "update rental". */
    #[SkipAuthorizationCheck]
    public function receiveDeposit(Request $request, string $id)
    {
        if ($refused = $this->refuseUnless('update')) {
            return $refused;
        }

        $validator = Validator::make((array) $request->all(), [
            'method'      => ['required', 'in:' . implode(',', Rental::DEPOSIT_METHODS)],
            'received_at' => ['nullable', 'date', 'before_or_equal:now'],
        ], [
            'method.required'             => 'Choose how the deposit was paid.',
            'method.in'                   => 'Choose how the deposit was paid: cash, card, bank transfer or other.',
            'received_at.date'            => 'Enter the date the deposit came in.',
            'received_at.before_or_equal' => 'The deposit cannot have come in later than now.',
        ]);
        if ($validator->fails()) {
            return response()->error($validator->errors()->all());
        }

        return $this->money($request, $id, fn (Rental $rental) => app(RentalDeposits::class)->receive($rental, $request->input('method'), $this->dayBound($request->input('received_at'))));
    }

    /** What is still held of the deposit went back to the customer. Checked against "update rental". */
    #[SkipAuthorizationCheck]
    public function refundDeposit(Request $request, string $id)
    {
        if ($refused = $this->refuseUnless('update')) {
            return $refused;
        }

        return $this->money($request, $id, fn (Rental $rental) => app(RentalDeposits::class)->refund($rental));
    }

    /** Add a line by hand. Checked against "create rental-charge". */
    #[SkipAuthorizationCheck]
    public function addCharge(Request $request, string $id)
    {
        if ($refused = $this->refuseUnlessAllowed('rentals create rental-charge', 'add charges')) {
            return $refused;
        }

        $validator = Validator::make((array) $request->all(), static::chargeRules(true), static::chargeMessages());
        if ($validator->fails()) {
            return response()->error($validator->errors()->all());
        }

        return $this->money($request, $id, function (Rental $rental) use ($request) {
            app(RentalCharges::class)->add($rental, (array) $request->only(['type', 'description', 'quantity', 'unit_price', 'tax_rate']));

            return $rental;
        });
    }

    /** Change a line added by hand. Checked against "update rental-charge". */
    #[SkipAuthorizationCheck]
    public function updateCharge(Request $request, string $id, string $charge)
    {
        if ($refused = $this->refuseUnlessAllowed('rentals update rental-charge', 'change charges')) {
            return $refused;
        }

        $validator = Validator::make((array) $request->all(), static::chargeRules(false), static::chargeMessages());
        if ($validator->fails()) {
            return response()->error($validator->errors()->all());
        }

        return $this->onCharge($request, $id, $charge, function (Rental $rental, RentalCharge $line) use ($request) {
            app(RentalCharges::class)->update($rental, $line, array_filter((array) $request->only(['type', 'description', 'quantity', 'unit_price', 'tax_rate']), fn ($value) => $value !== null));
        });
    }

    /** Remove a line added by hand. Checked against "delete rental-charge". */
    #[SkipAuthorizationCheck]
    public function deleteCharge(Request $request, string $id, string $charge)
    {
        if ($refused = $this->refuseUnlessAllowed('rentals delete rental-charge', 'remove charges')) {
            return $refused;
        }

        return $this->onCharge($request, $id, $charge, fn (Rental $rental, RentalCharge $line) => app(RentalCharges::class)->remove($rental, $line));
    }

    /** Take a line off the bill, or put it back with waived: false. Checked against "waive rental-charge". */
    #[SkipAuthorizationCheck]
    public function waiveCharge(Request $request, string $id, string $charge)
    {
        if ($refused = $this->refuseUnlessAllowed('rentals waive rental-charge', 'waive charges')) {
            return $refused;
        }

        $waived = $request->boolean('waived', true);
        $reason = $this->reason($request);

        return $this->onCharge($request, $id, $charge, fn (Rental $rental, RentalCharge $line) => app(RentalCharges::class)->waive($rental, $line, $waived, $reason));
    }

    /** A short-lived link to the charges statement of a rental closed without Ledger. Checked against "view rental". */
    #[SkipAuthorizationCheck]
    public function statement(Request $request, string $id, RentalFiles $files)
    {
        if ($refused = $this->refuseUnless('view')) {
            return $refused;
        }

        $rental = $this->findRental($request, $id);
        $file   = $rental?->statement_file_uuid ? File::query()->where('uuid', $rental->statement_file_uuid)->where('company_uuid', $rental->company_uuid)->first() : null;
        if (!$file) {
            return response()->error('This rental has no statement.', 404);
        }

        return response()->json(['url' => $files->link($file), 'filename' => $file->original_filename]);
    }

    /** @return array<string, array<int, string>> */
    public static function chargeRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'type'        => [$required, 'in:' . implode(',', RentalCharge::MANUAL_TYPES)],
            'description' => ['nullable', 'string', 'max:191'],
            'quantity'    => ['nullable', 'numeric', 'min:0.001', 'max:100000'],
            'unit_price'  => [$required, 'integer', 'min:0', 'max:10000000000'],
            'tax_rate'    => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    public static function chargeMessages(): array
    {
        return [
            'type.required'       => 'Choose what the charge is for.',
            'type.in'             => 'Choose what the charge is for: an extra, damage, cleaning, a fine, a toll or a discount.',
            'description.max'     => 'Keep the description under 191 characters.',
            'quantity.numeric'    => 'Enter the quantity as a number.',
            'quantity.min'        => 'The quantity must be more than zero.',
            'quantity.max'        => 'The quantity is too large.',
            'unit_price.required' => 'Enter the price.',
            'unit_price.integer'  => 'Enter the price as an amount.',
            'unit_price.min'      => 'Enter the price without a minus sign. Choose Discount to take money off.',
            'unit_price.max'      => 'The price is too large.',
            'tax_rate.numeric'    => 'Enter the tax rate as a percentage, e.g. 7.',
            'tax_rate.min'        => 'The tax rate cannot be negative.',
            'tax_rate.max'        => 'The tax rate cannot be more than 100%.',
        ];
    }

    public static function handoverRules(): array
    {
        return [
            'odometer'                 => ['required', 'integer', 'min:0', 'max:100000000'],
            'fuel_eighths'             => ['required', 'integer', 'min:0', 'max:8'],
            'checklist'                => ['sometimes', 'array'],
            'notes'                    => ['nullable', 'string', 'max:5000'],
            'photo_uuids'              => ['sometimes', 'array', 'max:40'],
            'photo_uuids.*'            => ['string'],
            'damages'                  => ['sometimes', 'array', 'max:30'],
            'damages.*.area'           => ['required', 'string', 'max:191'],
            'damages.*.description'    => ['nullable', 'string', 'max:2000'],
            'damages.*.severity'       => ['nullable', 'in:' . implode(',', RentalDamage::SEVERITIES)],
            'damages.*.estimated_cost' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'damages.*.chargeable'     => ['sometimes', 'boolean'],
            'damages.*.photo_uuids'    => ['sometimes', 'array', 'max:20'],
            'damages.*.photo_uuids.*'  => ['string'],
            'signer_name'              => ['nullable', 'string', 'max:191'],
            'customer_signature'       => ['nullable', 'string', 'max:2000000'],
            'staff_signature'          => ['nullable', 'string', 'max:2000000'],
            'licence_checked'          => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public static function handoverMessages(): array
    {
        return [
            'odometer.required'          => 'Enter the odometer reading.',
            'odometer.*'                 => 'Enter the odometer reading as a whole number.',
            'fuel_eighths.required'      => 'Choose the fuel level.',
            'fuel_eighths.*'             => 'Choose the fuel level, from empty to full.',
            'damages.max'                => 'Record at most 30 damages in one handover.',
            'damages.*.area.required'    => 'Say where each damage is, e.g. front bumper.',
            'damages.*.area.*'           => 'Keep each damage\'s place short.',
            'damages.*.severity.in'      => 'Choose minor, moderate or major for the damage.',
            'damages.*.estimated_cost.*' => 'Enter the estimated cost as an amount, or leave it empty.',
            'photo_uuids.max'            => 'Add at most 40 photos to one handover.',
            'notes.max'                  => 'Keep the notes under 5,000 characters.',
        ];
    }

    protected function handover(Request $request, string $id, \Closure $run)
    {
        $rental = $this->findRental($request, $id);
        if (!$rental) {
            return response()->error('Rental not found.', 404);
        }

        $input     = (array) $request->all();
        $validator = Validator::make($input, static::handoverRules(), static::handoverMessages());
        if ($validator->fails()) {
            return response()->error($validator->errors()->all());
        }

        try {
            $rental = $run(app(RentalHandovers::class), $rental, $input);
        } catch (RentalRefused|PricingRefused $e) {
            return response()->error($e->getMessage(), 409);
        }

        return $this->respond($rental);
    }

    /** @return array{ip: ?string, user_agent: ?string} */
    protected function evidence(Request $request): array
    {
        return ['ip' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 500)];
    }

    /** A 403 response unless the user may take one of these steps on rentals. */
    protected function refuseUnless(string ...$actions)
    {
        $permissions = array_map(fn (string $action) => sprintf('rentals %s rental', $action), $actions);
        if (app(Permissions::class)->allowsAny(...$permissions)) {
            return null;
        }

        return response()->error(sprintf('You do not have permission to %s rentals.', str_replace('-', ' ', $actions[0])), 403);
    }

    protected function dayBound(mixed $value): ?\Illuminate\Support\Carbon
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return \Illuminate\Support\Carbon::parse($value)->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function reason(Request $request): ?string
    {
        $reason = trim((string) $request->input('reason', ''));

        return $reason === '' ? null : mb_substr($reason, 0, 2000);
    }

    /** Validate the rental in the request and hand it to the lifecycle service. */
    protected function attempt(Request $request, \Closure $change)
    {
        try {
            $this->validateRequest($request);
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        }

        try {
            $rental = $change(app(RentalLifecycle::class), (array) $this->model->getApiPayloadFromRequest($request));
        } catch (BookingRefused $e) {
            return response()->error($e->getMessage(), $e->conflict ? 409 : 400);
        } catch (RentalRefused|PricingRefused $e) {
            return response()->error($e->getMessage());
        }

        return $this->respond($rental);
    }

    protected function step(Request $request, string $id, \Closure $step)
    {
        $rental = $this->findRental($request, $id);
        if (!$rental) {
            return response()->error('Rental not found.', 404);
        }

        try {
            $rental = $step(app(RentalLifecycle::class), $rental);
        } catch (BookingRefused $e) {
            return response()->error($e->getMessage(), $e->conflict ? 409 : 400);
        } catch (RentalRefused|PricingRefused $e) {
            return response()->error($e->getMessage(), 409);
        }

        return $this->respond($rental);
    }

    /** Run an invoicing step from RentalClosing; refusals are conflicts. */
    protected function bill(Request $request, string $id, \Closure $step)
    {
        $rental = $this->findRental($request, $id);
        if (!$rental) {
            return response()->error('Rental not found.', 404);
        }

        try {
            $rental = $step(app(RentalClosing::class), $rental);
        } catch (RentalRefused $e) {
            return response()->error($e->getMessage(), 409);
        }

        return $this->respond($rental);
    }

    /** Run a change to the rental's charges or deposit and answer with the rental. */
    protected function money(Request $request, string $id, \Closure $change)
    {
        $rental = $this->findRental($request, $id);
        if (!$rental) {
            return response()->error('Rental not found.', 404);
        }

        try {
            $change($rental);
        } catch (RentalRefused $e) {
            return response()->error($e->getMessage(), 409);
        }

        return $this->respond($rental->fresh());
    }

    /** Find one of the rental's lines and change it. */
    protected function onCharge(Request $request, string $id, string $charge, \Closure $change)
    {
        $rental = $this->findRental($request, $id);
        if (!$rental) {
            return response()->error('Rental not found.', 404);
        }

        $line = RentalCharge::query()->where('rental_uuid', $rental->uuid)->where(fn ($query) => $query->where('uuid', $charge)->orWhere('public_id', $charge))->first();
        if (!$line) {
            return response()->error('Charge not found.', 404);
        }

        try {
            $change($rental, $line);
        } catch (RentalRefused $e) {
            return response()->error($e->getMessage(), 409);
        }

        return $this->respond($rental->fresh());
    }

    /** A 403 response unless the user holds this permission. */
    protected function refuseUnlessAllowed(string $permission, string $doing)
    {
        if (app(Permissions::class)->allows($permission)) {
            return null;
        }

        return response()->error(sprintf('You do not have permission to %s.', $doing), 403);
    }

    /** A rental of the caller's company, by uuid (console) or public id, within the caller's directives. */
    protected function findRental(Request $request, string $id): ?Rental
    {
        $builder = Rental::query()
            ->where('company_uuid', session('company'))
            ->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id));

        return $this->model->applyDirectivesToQuery($request, $builder)->first();
    }

    protected function respond(Rental $rental)
    {
        if (Http::isInternalRequest()) {
            $this->resource::wrap($this->resourceSingularlName);
        }

        return new $this->resource($rental);
    }
}
