<?php

namespace Fleetbase\Rentals\Support;

use Fleetbase\Models\Permission;
use Fleetbase\Support\Auth;

/**
 * Explicit permission checks, for what the route guard cannot see or gets wrong: a document
 * behind "view-documents" inside a route guarded by "view", and hyphenated actions such as
 * "check-out", which the guard looks up under the method's name ("checkOut") instead.
 *
 * Mirrors the guard: administrators pass, a permission is granted by its name or a wildcard,
 * and a resource with no permission rows yet (schema not seeded) is not guarded.
 */
class Permissions
{
    /** @param string $permission `{service} {action} {resource}`, e.g. `rentals check-out rental` */
    public function allows(string $permission): bool
    {
        [$service, , $resource] = array_pad(explode(' ', $permission, 3), 3, '');
        if (!Permission::query()->where('name', 'like', $service . ' % ' . $resource)->exists()) {
            return true;
        }

        return !Auth::cannotUnlessAdmin($permission);
    }

    public function allowsAny(string ...$permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->allows($permission)) {
                return true;
            }
        }

        return false;
    }
}
