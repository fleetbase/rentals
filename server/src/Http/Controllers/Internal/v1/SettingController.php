<?php

namespace Fleetbase\Rentals\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Rentals\Support\RentalSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Reads and saves the company's Vehicle Rentals settings.
 *
 * The authorization guard asks a controller for its service and resource, so this
 * controller names them: reading needs "rentals view settings", saving "rentals update
 * settings".
 */
class SettingController extends Controller
{
    public function getService(): string
    {
        return 'rentals';
    }

    public function getResourceSingularName(): string
    {
        return 'settings';
    }

    public function getPermissionResourceName(): string
    {
        return 'settings';
    }

    public function show(): JsonResponse
    {
        return response()->json(['settings' => RentalSettings::get()]);
    }

    public function update(Request $request): JsonResponse
    {
        $input     = (array) ($request->input('settings') ?? $request->all());
        $validator = Validator::make($input, RentalSettings::rules());

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()->all()], 422);
        }

        return response()->json(['settings' => RentalSettings::save($validator->validated())]);
    }
}
