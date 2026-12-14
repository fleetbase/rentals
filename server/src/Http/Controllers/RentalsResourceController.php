<?php

namespace Fleetbase\Rentals\Http\Controllers;

use Fleetbase\Http\Controllers\FleetbaseController;

/**
 * Base for Rentals' console resources: models, resources, filters and requests resolve
 * from the Rentals namespace, and permissions from the `rentals` schema.
 */
class RentalsResourceController extends FleetbaseController
{
    public string $namespace = '\\Fleetbase\\Rentals';
}
