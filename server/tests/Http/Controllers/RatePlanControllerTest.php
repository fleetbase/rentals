<?php

use Fleetbase\Rentals\Http\Controllers\Internal\v1\RatePlanController;
use Fleetbase\Rentals\Http\Requests\Internal\RentalRatePlanRequest;
use Fleetbase\Rentals\Models\RentalRatePlan;
use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Illuminate\Http\JsonResponse;

beforeEach(fn () => TestDatabase::boot());

function ratePlanResponse(mixed $response): array
{
    $request = request();

    return [$response instanceof JsonResponse ? $response->getStatusCode() : 200, $response instanceof JsonResponse ? $response->getData(true) : $response->toResponse($request)->getData(true)];
}

function createRatePlan(array $input): array
{
    $request = TestDatabase::request('POST', 'rentals/int/v1/rate-plans', ['rental_rate_plan' => $input]);

    return ratePlanResponse((new RatePlanController())->createRecord($request));
}

function updateRatePlan(string $id, array $input): array
{
    $request = TestDatabase::request('PUT', 'rentals/int/v1/rate-plans/' . $id, ['rental_rate_plan' => $input], ['id' => $id], RatePlanController::class . '@updateRecord');

    return ratePlanResponse((new RatePlanController())->updateRecord($request, $id));
}

test('the controller is guarded as the rentals rental-rate-plan resource', function () {
    $controller = new RatePlanController();

    expect($controller->getService())->toBe('rentals')
        ->and($controller->getPermissionResourceName())->toBe('rental-rate-plan')
        ->and($controller->getResourceSingularName())->toBe('rental_rate_plan');
});

test('a rate plan is created for the signed-in company', function () {
    [$status, $body] = createRatePlan(['name' => 'Economy', 'currency' => 'USD', 'daily_rate' => 4500, 'weekly_rate' => 27000, 'company_uuid' => 'someone-else']);

    expect($status)->toBe(200)
        ->and($body['rental_rate_plan'])->toMatchArray(['name' => 'Economy', 'currency' => 'USD', 'daily_rate' => 4500, 'weekly_rate' => 27000, 'status' => 'active'])
        ->and(RentalRatePlan::first()->company_uuid)->toBe(TestDatabase::COMPANY);
});

test('a rate plan without any price is refused once', function () {
    [$status, $body] = createRatePlan(['name' => 'Free', 'currency' => 'USD']);

    expect($status)->toBe(400)
        ->and($body['errors'])->toBe([RentalRatePlanRequest::NO_PRICE])
        ->and(RentalRatePlan::query()->count())->toBe(0);
});

test('a rate plan needs a name, a three-letter currency and sensible limits', function () {
    [, $body] = createRatePlan(['currency' => 'DOLLARS', 'daily_rate' => -1, 'tax_rate' => 120, 'distance_unit' => 'furlong', 'status' => 'gone']);

    expect($body['errors'])->toHaveCount(6);
});

test('an update may change one field and keeps the other prices', function () {
    [, $created] = createRatePlan(['name' => 'Economy', 'currency' => 'USD', 'daily_rate' => 4500, 'weekly_rate' => 27000]);
    $id          = $created['rental_rate_plan']['id'];

    [$status, $body] = updateRatePlan($id, ['daily_rate' => null, 'name' => 'Economy plus']);

    expect($status)->toBe(200)
        ->and($body['rental_rate_plan'])->toMatchArray(['name' => 'Economy plus', 'daily_rate' => null, 'weekly_rate' => 27000]);
});

test('an update that would leave the plan without a price is refused', function () {
    [, $created] = createRatePlan(['name' => 'Economy', 'currency' => 'USD', 'daily_rate' => 4500]);
    $id          = $created['rental_rate_plan']['id'];

    [$status, $body] = updateRatePlan($id, ['daily_rate' => null]);

    expect($status)->toBe(400)
        ->and($body['errors'])->toBe([RentalRatePlanRequest::NO_PRICE])
        ->and(RentalRatePlan::first()->daily_rate)->toBe(4500);
});
