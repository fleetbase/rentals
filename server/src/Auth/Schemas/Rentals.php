<?php

namespace Fleetbase\Rentals\Auth\Schemas;

class Rentals
{
    /**
     * The permission schema Name.
     */
    public string $name = 'rentals';

    /**
     * The permission schema Policy Name.
     */
    public string $policyName = 'Rentals';

    /**
     * Guards these permissions should apply to.
     */
    public array $guards = ['sanctum'];

    /**
     * The permission schema resources.
     *
     * Every resource gets the standard actions (create, update, delete, view, list, see).
     * 'actions' adds to them and 'remove_actions' takes away the ones that do not apply.
     */
    public array $resources = [
        [
            'name'    => 'rental',
            'actions' => ['confirm', 'cancel', 'no-show', 'check-out', 'check-in', 'extend', 'close', 'invoice', 'export'],
        ],
        [
            // Named after the Ember model, as the console's permission checks derive it from there.
            'name'    => 'rental-booking',
            'actions' => ['block'],
        ],
        [
            'name'    => 'rental-rate-plan',
            'actions' => [],
        ],
        [
            'name'    => 'rental-vehicle',
            'actions' => [],
        ],
        [
            // Resources are named after their Ember models, as the console derives its permission checks from those.
            'name'    => 'rental-charge',
            'actions' => ['waive'],
        ],
        [
            'name'    => 'rental-damage',
            'actions' => [],
        ],
        [
            // Licence and identity details. The documents themselves sit behind their own action.
            'name'    => 'rental-renter-profile',
            'actions' => ['view-documents', 'purge'],
        ],
        [
            'name'           => 'report',
            'actions'        => ['export'],
            'remove_actions' => ['create', 'update', 'delete'],
        ],
        [
            'name'           => 'settings',
            'actions'        => [],
            'remove_actions' => ['create', 'delete', 'list'],
        ],
    ];

    /**
     * Policies provided by this schema.
     *
     * Permission strings are "{action} {resource}"; "* {resource}" is every action on it.
     */
    public array $policies = [
        [
            'name'        => 'RentalManager',
            'description' => 'Policy for everything in Vehicle Rentals, including rate plans, settings, waiving charges and purging documents.',
            'permissions' => [
                'see extension',
                '* rental',
                '* rental-booking',
                '* rental-rate-plan',
                '* rental-vehicle',
                '* rental-charge',
                '* rental-damage',
                '* rental-renter-profile',
                '* report',
                '* settings',
            ],
        ],
        [
            'name'        => 'RentalAgent',
            'description' => 'Policy for the rental desk: quote, confirm, check out, check in, add charges and view documents. No rate plans, settings, deletes or waivers.',
            'permissions' => [
                'see extension',
                'see rental',
                'list rental',
                'view rental',
                'create rental',
                'update rental',
                'confirm rental',
                'cancel rental',
                'no-show rental',
                'check-out rental',
                'check-in rental',
                'extend rental',
                'close rental',
                'invoice rental',
                'see rental-booking',
                'list rental-booking',
                'view rental-booking',
                'create rental-booking',
                'update rental-booking',
                'block rental-booking',
                'see rental-rate-plan',
                'list rental-rate-plan',
                'view rental-rate-plan',
                'see rental-vehicle',
                'list rental-vehicle',
                'view rental-vehicle',
                'see rental-charge',
                'list rental-charge',
                'view rental-charge',
                'create rental-charge',
                'update rental-charge',
                'see rental-damage',
                'list rental-damage',
                'view rental-damage',
                'create rental-damage',
                'update rental-damage',
                'see rental-renter-profile',
                'list rental-renter-profile',
                'view rental-renter-profile',
                'create rental-renter-profile',
                'update rental-renter-profile',
                'view-documents rental-renter-profile',
                'see report',
                'list report',
                'view report',
            ],
        ],
        [
            'name'        => 'RentalViewer',
            'description' => 'Policy for read-only access to Vehicle Rentals, without identity documents.',
            'permissions' => [
                'see extension',
                'see rental',
                'list rental',
                'view rental',
                'see rental-booking',
                'list rental-booking',
                'view rental-booking',
                'see rental-rate-plan',
                'list rental-rate-plan',
                'view rental-rate-plan',
                'see rental-vehicle',
                'list rental-vehicle',
                'view rental-vehicle',
                'see rental-charge',
                'list rental-charge',
                'view rental-charge',
                'see rental-damage',
                'list rental-damage',
                'view rental-damage',
                'see rental-renter-profile',
                'list rental-renter-profile',
                'view rental-renter-profile',
                'see report',
                'list report',
                'view report',
            ],
        ],
    ];

    /**
     * Roles provided by this schema.
     */
    public array $roles = [
        [
            'name'        => 'Rental Manager',
            'description' => 'Runs the rental business: everything in Vehicle Rentals, including rate plans and settings.',
            'policies'    => [
                'RentalManager',
            ],
        ],
        [
            'name'        => 'Rental Agent',
            'description' => 'Works the rental desk: bookings, check-out, check-in and charges.',
            'policies'    => [
                'RentalAgent',
            ],
        ],
        [
            'name'        => 'Rental Viewer',
            'description' => 'Read-only access to rentals, without identity documents.',
            'policies'    => [
                'RentalViewer',
            ],
        ],
    ];
}
