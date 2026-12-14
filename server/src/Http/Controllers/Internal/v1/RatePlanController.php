<?php

namespace Fleetbase\Rentals\Http\Controllers\Internal\v1;

use Fleetbase\Rentals\Http\Controllers\RentalsResourceController;
use Fleetbase\Rentals\Http\Requests\Internal\RentalRatePlanRequest;
use Fleetbase\Rentals\Http\Requests\Internal\UpdateRentalRatePlanRequest;

class RatePlanController extends RentalsResourceController
{
    public $resource = 'rental_rate_plan';

    public $createRequest = RentalRatePlanRequest::class;

    public $updateRequest = UpdateRentalRatePlanRequest::class;
}
