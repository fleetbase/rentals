<?php

namespace Fleetbase\Rentals\Http\Controllers\Internal\v1;

use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\Rentals\Http\Controllers\RentalsResourceController;
use Fleetbase\Rentals\Http\Requests\Internal\RentalVehicleRequest;
use Fleetbase\Rentals\Http\Requests\Internal\UpdateRentalVehicleRequest;
use Fleetbase\Rentals\Models\RentalBooking;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Services\BookingService;
use Fleetbase\Support\Http;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

class RentalVehicleController extends RentalsResourceController
{
    public $resource = 'rental_vehicle';

    public $createRequest = RentalVehicleRequest::class;

    public $updateRequest = UpdateRentalVehicleRequest::class;

    /** What a create or update may set. */
    protected const EDITABLE = ['class', 'rate_plan_uuid', 'active', 'notes'];

    /**
     * Add a Fleet-Ops vehicle to the rental fleet.
     *
     * A vehicle is in the fleet at most once. A vehicle that was removed comes back on
     * its old row, so the row a booking locks stays the same one.
     */
    public function createRecord(Request $request)
    {
        $input    = $this->model->getApiPayloadFromRequest($request);
        $existing = RentalVehicle::withTrashed()
            ->where('company_uuid', session('company'))
            ->where('vehicle_uuid', data_get($input, 'vehicle_uuid'))
            ->first();

        if (!$existing) {
            return parent::createRecord($request);
        }

        if (!$existing->trashed()) {
            return response()->error('This vehicle is already in the rental fleet.');
        }

        try {
            $this->validateRequest($request);
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        }

        $existing->restore();
        $existing->fill(array_merge(['active' => true, 'class' => null, 'rate_plan_uuid' => null, 'notes' => null], Arr::only($input, static::EDITABLE)));
        $existing->save();

        $this->resource::wrap($this->resourceSingularlName);

        return new $this->resource($existing->load(['vehicle', 'ratePlan']));
    }

    /**
     * Change a rental fleet vehicle. Which Fleet-Ops vehicle it is cannot change.
     */
    public function updateRecord(Request $request, string $id)
    {
        unset($request['vehicle_uuid']);
        if (is_array($request->input('rental_vehicle'))) {
            $request->merge(['rental_vehicle' => Arr::except($request->input('rental_vehicle'), ['vehicle_uuid'])]);
        }

        return parent::updateRecord($request, $id);
    }

    /**
     * The rental fleet for a period: every vehicle, each marked available or not, with the
     * booking in the way. A rental being changed can leave its own booking out.
     */
    public function available(Request $request, BookingService $bookings)
    {
        $validator = Validator::make($request->all(), [
            'starts_at'     => ['required', 'date'],
            'ends_at'       => ['required', 'date', 'after:starts_at'],
            'except_rental' => ['nullable', 'string', 'max:64'],
        ], ['ends_at.after' => 'The return must be after the pick-up.']);
        if ($validator->fails()) {
            return response()->error($validator->errors()->all());
        }

        $start  = Carbon::parse($request->input('starts_at'))->utc();
        $end    = Carbon::parse($request->input('ends_at'))->utc();
        $except = $request->filled('except_rental')
            ? RentalBooking::query()->where('company_uuid', session('company'))->where('rental_uuid', $request->input('except_rental'))->holding()->value('uuid')
            : null;

        $vehicles = RentalVehicle::query()->where('company_uuid', session('company'))->with(['vehicle', 'ratePlan'])->get();
        $rows     = $vehicles->map(function (RentalVehicle $vehicle) use ($bookings, $start, $end, $except) {
            $conflict = $vehicle->active ? $bookings->conflictFor($vehicle->vehicle_uuid, $start, $end, $except) : null;
            $row      = (new $this->resource($vehicle))->toArray(request());

            return array_merge($row, [
                'available' => (bool) $vehicle->active && !$conflict,
                'conflict'  => $vehicle->active ? $conflict?->reference() : null,
            ]);
        });

        $key = Http::isInternalRequest() ? 'rental_vehicles' : 'data';

        return response()->json([$key => $rows->sortByDesc('available')->values()->all()]);
    }
}
