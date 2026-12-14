<?php

namespace Fleetbase\Rentals\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Rentals\Support\Integrations;
use Illuminate\Http\JsonResponse;

/**
 * Tells the console which optional extensions this instance has, so it can show
 * a rental closing with an invoice (Ledger) or with a statement of charges.
 */
class CapabilityController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Integrations::all());
    }
}
