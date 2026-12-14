<?php

use Fleetbase\Models\Setting;
use Fleetbase\Rentals\Support\RentalSettings;
use Fleetbase\Rentals\Tests\Support\TestDatabase;

beforeEach(fn () => TestDatabase::boot());

test('a company without saved settings gets the defaults', function () {
    expect(RentalSettings::get())->toBe(RentalSettings::DEFAULTS)
        ->and(RentalSettings::value('grace_minutes'))->toBe(30)
        ->and(RentalSettings::value('unknown'))->toBeNull();
});

test('saving keeps earlier changes, types every value and tidies the checklist', function () {
    RentalSettings::save(['grace_minutes' => '15', 'default_currency' => 'mnt']);
    $settings = RentalSettings::save([
        'number_prefix'          => 'R-',
        'default_tax_rate'       => '10',
        'checklist_items'        => [' Fuel full ', '', 'Fuel full', 'Keys'],
        'sync_vehicle_status'    => 0,
        'external_contract_mode' => '1',
        'not_a_setting'          => 'ignored',
    ]);

    expect($settings)->toMatchArray([
        'number_prefix'          => 'R-',
        'grace_minutes'          => 15,
        'default_currency'       => 'MNT',
        'default_tax_rate'       => 10.0,
        'checklist_items'        => ['Fuel full', 'Keys'],
        'sync_vehicle_status'    => false,
        'external_contract_mode' => true,
    ])->and($settings)->not->toHaveKey('not_a_setting')
        ->and(RentalSettings::get())->toBe($settings);
});

test('settings are kept per company', function () {
    RentalSettings::save(['grace_minutes' => 5]);

    expect(Setting::where('key', 'company.' . TestDatabase::COMPANY . '.' . RentalSettings::KEY)->exists())->toBeTrue();

    session(['company' => 'another-company']);
    expect(RentalSettings::value('grace_minutes'))->toBe(30);
    session(['company' => TestDatabase::COMPANY]);
});

test('an empty currency means the company currency', function () {
    expect(RentalSettings::save(['default_currency' => ''])['default_currency'])->toBeNull();
});

test('saved values that are not settings are ignored when read', function () {
    Setting::configureCompany(RentalSettings::KEY, ['grace_minutes' => 45, 'stray' => true]);

    expect(RentalSettings::get())->not->toHaveKey('stray')->and(RentalSettings::value('grace_minutes'))->toBe(45);
});
