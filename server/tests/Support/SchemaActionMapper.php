<?php

namespace Fleetbase\Rentals\Tests\Support;

use Fleetbase\Rentals\Auth\Schemas\Rentals;
use Fleetbase\Support\ActionMapper;
use Fleetbase\Support\Utils;

/**
 * Core's action mapper, reading the Rentals schema directly. Core finds schemas by scanning the
 * installed Composer packages of a Laravel app, which the tests do not have.
 */
class SchemaActionMapper extends ActionMapper
{
    public static function getActionViaSchemaResource(string $resource, string $method): ?string
    {
        foreach ((new Rentals())->resources as $entry) {
            if ($entry['name'] === $resource && array_intersect([$method, Utils::slugify($method)], $entry['actions'])) {
                return in_array($method, $entry['actions'], true) ? $method : Utils::slugify($method);
            }
        }

        return null;
    }
}
