<?php

namespace Fleetbase\Rentals\Http\Controllers\Internal\v1;

use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\Rentals\Exceptions\BookingRefused;
use Fleetbase\Rentals\Http\Controllers\RentalsResourceController;
use Fleetbase\Rentals\Http\Requests\Internal\BlockBookingRequest;
use Fleetbase\Rentals\Http\Requests\Internal\MoveBookingRequest;
use Fleetbase\Rentals\Models\RentalBooking;
use Fleetbase\Rentals\Services\BookingService;
use Fleetbase\Support\Http;
use Illuminate\Http\Request;

/**
 * Bookings for the availability calendar.
 *
 * Every write goes through the booking service, so nothing here can skip the overlap check.
 * A rental's own booking is made and changed by the rental (milestone 3); this controller
 * places, moves and removes blocks, and refuses to touch a rental's booking directly.
 */
class RentalBookingController extends RentalsResourceController
{
    public $resource = 'rental_booking';

    public $createRequest = BlockBookingRequest::class;

    public $updateRequest = MoveBookingRequest::class;

    /**
     * Bookings are not created directly: a rental makes its own, and a manual hold is a block.
     */
    public function createRecord(Request $request)
    {
        return response()->error('A booking is made by confirming a rental, or by placing a block.');
    }

    /**
     * Block a vehicle for a time: maintenance, a private hire, anything that is not a rental.
     * Guarded by the "block" action on rental-booking.
     */
    public function block(Request $request, BookingService $bookings)
    {
        try {
            $this->validateRequest($request);
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        }

        $input = $this->model->getApiPayloadFromRequest($request);

        try {
            $booking = $bookings->hold($input['vehicle_uuid'], $input['starts_at'], $input['ends_at'], RentalBooking::KIND_BLOCK, ['reason' => $input['reason'] ?? null]);
        } catch (BookingRefused $e) {
            return $this->refused($e);
        }

        return $this->respond($booking);
    }

    /**
     * Move or resize a block, or change its reason.
     */
    public function updateRecord(Request $request, string $id)
    {
        $booking = $this->findBooking($request, $id);
        if (!$booking) {
            return response()->error('Booking not found.', 404);
        }

        if (!$booking->isBlock()) {
            return response()->error('A rental\'s booking is changed from the rental.');
        }

        try {
            $this->validateRequest($request);
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        }

        $input = $this->model->getApiPayloadFromRequest($request);

        try {
            $booking = app(BookingService::class)->move($booking, $input['vehicle_uuid'] ?? null, $input['starts_at'], $input['ends_at']);
        } catch (BookingRefused $e) {
            return $this->refused($e);
        }

        if (array_key_exists('reason', $input)) {
            $booking->reason = $input['reason'];
            $booking->save();
        }

        return $this->respond($booking);
    }

    /**
     * Remove a block: the vehicle is freed and the block is kept as released.
     */
    public function deleteRecord($id, Request $request)
    {
        $booking = $this->findBooking($request, $id);
        if (!$booking) {
            return response()->error('Booking not found.', 404);
        }

        if (!$booking->isBlock()) {
            return response()->error('A rental\'s booking is released by cancelling or closing the rental.');
        }

        app(BookingService::class)->release($booking);
        $booking->delete();

        return $this->respond($booking);
    }

    /**
     * Not offered: removing bookings in bulk would skip the booking service, and could
     * remove a rental's booking from under it. Blocks are removed one at a time.
     */
    public function bulkDelete(Request $request)
    {
        return response()->error('Bookings cannot be removed in bulk. Remove blocks one at a time.');
    }

    /** A booking of the caller's company, by uuid (console) or public id, within the caller's directives. */
    protected function findBooking(Request $request, string $id): ?RentalBooking
    {
        $builder = RentalBooking::query()
            ->where('company_uuid', session('company'))
            ->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id));

        return $this->model->applyDirectivesToQuery($request, $builder)->first();
    }

    protected function refused(BookingRefused $e)
    {
        return response()->error($e->getMessage(), $e->conflict ? 409 : 400);
    }

    protected function respond(RentalBooking $booking)
    {
        if (Http::isInternalRequest()) {
            $this->resource::wrap($this->resourceSingularlName);
        }

        return new $this->resource($booking);
    }
}
