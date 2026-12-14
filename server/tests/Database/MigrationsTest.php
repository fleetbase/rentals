<?php

use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Illuminate\Database\Capsule\Manager as Capsule;

const RENTALS_TABLES = [
    'rental_rate_plans',
    'rental_vehicles',
    'rental_renter_profiles',
    'rentals',
    'rental_bookings',
    'rental_handovers',
    'rental_damages',
    'rental_charges',
    'rental_counters',
];

test('the migrations create every rentals table and roll back cleanly', function () {
    $capsule = TestDatabase::boot();
    $schema  = $capsule->getConnection('testing')->getSchemaBuilder();

    foreach (RENTALS_TABLES as $table) {
        expect($schema->hasTable($table))->toBeTrue($table);
    }

    TestDatabase::rollback();

    foreach (RENTALS_TABLES as $table) {
        expect($schema->hasTable($table))->toBeFalse($table);
    }

    TestDatabase::migrate();
    expect($schema->hasTable('rentals'))->toBeTrue();
});

test('every table but the counter has the common columns', function () {
    $schema = TestDatabase::boot()->getConnection('testing')->getSchemaBuilder();

    foreach (array_diff(RENTALS_TABLES, ['rental_counters']) as $table) {
        expect($schema->hasColumns($table, ['uuid', 'public_id', 'company_uuid', 'created_by_uuid', 'meta', 'deleted_at', 'created_at', 'updated_at']))->toBeTrue($table);
    }

    expect($schema->getColumnListing('rental_counters'))->toEqualCanonicalizing(['id', 'company_uuid', 'next_number', 'created_at', 'updated_at']);
});

test('migration files carry the rentals marker in their names', function () {
    foreach (TestDatabase::migrations() as $file) {
        expect(basename($file))->toMatch('/^\d{4}_\d{2}_\d{2}_\d{6}_(create|add_[a-z_]+_to)_rental(s|_[a-z_]+)_table\.php$/');
    }
});

test('foreign keys only point at uuid columns of rentals tables', function () {
    $connection = TestDatabase::boot()->getConnection('testing');

    $keys = [];
    foreach (RENTALS_TABLES as $table) {
        foreach ($connection->select("PRAGMA foreign_key_list('{$table}')") as $key) {
            $keys[] = [$table, $key->from, $key->table, $key->to];
        }
    }

    expect($keys)->toEqualCanonicalizing([
        ['rental_vehicles', 'rate_plan_uuid', 'rental_rate_plans', 'uuid'],
        ['rentals', 'renter_profile_uuid', 'rental_renter_profiles', 'uuid'],
        ['rentals', 'rate_plan_uuid', 'rental_rate_plans', 'uuid'],
        ['rental_bookings', 'rental_uuid', 'rentals', 'uuid'],
        ['rental_handovers', 'rental_uuid', 'rentals', 'uuid'],
        ['rental_damages', 'rental_uuid', 'rentals', 'uuid'],
        ['rental_damages', 'handover_uuid', 'rental_handovers', 'uuid'],
        ['rental_charges', 'rental_uuid', 'rentals', 'uuid'],
    ]);
});

test('a vehicle is in a company\'s rental fleet at most once', function () {
    TestDatabase::boot();
    $row = ['uuid' => 'rv-1', 'company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => 'vehicle-1'];

    Capsule::table('rental_vehicles')->insert($row);
    Capsule::table('rental_vehicles')->insert(['uuid' => 'rv-other-company', 'company_uuid' => 'other', 'vehicle_uuid' => 'vehicle-1']);

    expect(fn () => Capsule::table('rental_vehicles')->insert(array_merge($row, ['uuid' => 'rv-2'])))->toThrow(Illuminate\Database\QueryException::class);
});
