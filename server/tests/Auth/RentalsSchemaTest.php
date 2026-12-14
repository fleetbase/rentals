<?php

use Fleetbase\Rentals\Auth\Schemas\Rentals;

/**
 * The actions core gives every resource (Fleetbase\Console\Commands\CreatePermissions).
 */
const RENTALS_STANDARD_ACTIONS = ['create', 'update', 'delete', 'view', 'list', 'see'];

/**
 * Every "{action} {resource}" the schema defines, as the permission seeder would create them.
 *
 * @return array<int, string>
 */
function rentalsSchemaPermissions(Rentals $schema): array
{
    $permissions = ['see extension'];

    foreach ($schema->resources as $resource) {
        $actions = array_diff(array_merge(RENTALS_STANDARD_ACTIONS, $resource['actions']), $resource['remove_actions'] ?? []);

        $permissions[] = '* ' . $resource['name'];
        foreach ($actions as $action) {
            $permissions[] = $action . ' ' . $resource['name'];
        }
    }

    return $permissions;
}

test('the schema is named for the rentals service and guarded by sanctum', function () {
    $schema = new Rentals();

    expect($schema->name)->toBe('rentals')
        ->and($schema->policyName)->toBe('Rentals')
        ->and($schema->guards)->toBe(['sanctum']);
});

test('the schema defines the resources and extra actions the plan names', function () {
    $resources = collect((new Rentals())->resources)->keyBy('name');

    expect($resources->keys()->all())->toBe(['rental', 'rental-booking', 'rental-rate-plan', 'rental-vehicle', 'rental-charge', 'rental-damage', 'rental-renter-profile', 'report', 'settings'])
        ->and($resources['rental']['actions'])->toBe(['confirm', 'cancel', 'no-show', 'check-out', 'check-in', 'extend', 'close', 'invoice', 'export'])
        ->and($resources['rental-booking']['actions'])->toBe(['block'])
        ->and($resources['rental-charge']['actions'])->toBe(['waive'])
        ->and($resources['rental-renter-profile']['actions'])->toBe(['view-documents', 'purge'])
        ->and($resources['report']['actions'])->toBe(['export'])
        ->and($resources['report']['remove_actions'])->toBe(['create', 'update', 'delete'])
        ->and($resources['settings']['remove_actions'])->toBe(['create', 'delete', 'list']);
});

test('every policy permission is one the schema defines', function () {
    $schema  = new Rentals();
    $defined = rentalsSchemaPermissions($schema);

    foreach ($schema->policies as $policy) {
        expect($policy['permissions'])->not->toBeEmpty()
            ->and(array_diff($policy['permissions'], $defined))->toBe([])
            ->and($policy['permissions'])->toContain('see extension');
    }
});

test('every role is built from policies the schema defines', function () {
    $schema   = new Rentals();
    $policies = array_column($schema->policies, 'name');

    expect(array_column($schema->roles, 'name'))->toBe(['Rental Manager', 'Rental Agent', 'Rental Viewer']);

    foreach ($schema->roles as $role) {
        expect(array_diff($role['policies'], $policies))->toBe([]);
    }
});

test('the manager policy holds every action on every resource', function () {
    $schema  = new Rentals();
    $manager = collect($schema->policies)->firstWhere('name', 'RentalManager');

    foreach ($schema->resources as $resource) {
        expect($manager['permissions'])->toContain('* ' . $resource['name']);
    }
});

test('the agent policy cannot delete, waive, purge, export or touch rate plans and settings', function () {
    $agent = collect((new Rentals())->policies)->firstWhere('name', 'RentalAgent')['permissions'];

    foreach ($agent as $permission) {
        [$action, $resource] = explode(' ', $permission);

        expect($action)->not->toBeIn(['*', 'delete', 'waive', 'purge', 'export'])
            ->and($resource)->not->toBe('settings');
    }

    expect($agent)->toContain('confirm rental', 'cancel rental', 'no-show rental', 'check-out rental', 'check-in rental', 'create rental-charge', 'view-documents rental-renter-profile')
        ->and($agent)->not->toContain('create rental-rate-plan', 'update rental-rate-plan');
});

test('the viewer policy only sees, lists and views, and never identity documents', function () {
    $viewer = collect((new Rentals())->policies)->firstWhere('name', 'RentalViewer')['permissions'];

    foreach ($viewer as $permission) {
        expect(explode(' ', $permission)[0])->toBeIn(['see', 'list', 'view']);
    }

    expect($viewer)->not->toContain('view-documents rental-renter-profile');
});
