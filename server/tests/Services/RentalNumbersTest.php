<?php

use Fleetbase\Rentals\Models\RentalCounter;
use Fleetbase\Rentals\Services\RentalNumbers;
use Fleetbase\Rentals\Support\RentalSettings;
use Fleetbase\Rentals\Tests\Support\TestDatabase;

beforeEach(fn () => TestDatabase::boot());

test('numbers run in sequence per company, with the prefix setting', function () {
    $numbers = new RentalNumbers();

    expect($numbers->next())->toBe('RN-00001')
        ->and($numbers->next())->toBe('RN-00002')
        ->and($numbers->next('another-company'))->toBe('RN-00001');

    RentalSettings::save(['number_prefix' => '']);
    expect($numbers->next())->toBe('00003')
        ->and($numbers->format(123456))->toBe('123456')
        ->and(RentalCounter::query()->where('company_uuid', TestDatabase::COMPANY)->value('next_number'))->toBe(4);
});

test('the counter is created once', function () {
    $numbers = new RentalNumbers();
    $numbers->ensureCounter();
    $numbers->ensureCounter();

    expect(RentalCounter::query()->count())->toBe(1)
        ->and(RentalCounter::query()->value('next_number'))->toBe(1);
});
