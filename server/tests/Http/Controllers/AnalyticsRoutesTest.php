<?php

use Fleetbase\Rentals\Contracts\InvoiceRaiser;
use Fleetbase\Rentals\Http\Controllers\Internal\v1\AnalyticsController;
use Fleetbase\Rentals\Invoicing\StatementOnly;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Services\RentalAnalytics;
use Fleetbase\Rentals\Support\Permissions;
use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Illuminate\Container\Container;
use Illuminate\Support\Carbon;

/** Refuses every permission and records which were asked for. */
class RefusingAnalyticsPermissions extends Permissions
{
    public array $asked = [];

    public function allows(string $permission): bool
    {
        $this->asked[] = $permission;

        return false;
    }
}

function analyticsCall(string $action, string $uri, array $input = [], ?string $argument = null): array
{
    $request    = TestDatabase::request('GET', 'rentals/int/v1/' . $uri, $input, [], AnalyticsController::class . '@' . $action);
    $controller = app(AnalyticsController::class);
    $response   = match ($action) {
        'metrics' => $controller->metrics($request),
        'report'  => $controller->report($request, $argument),
        'vehicle' => $controller->vehicle($argument),
    };

    return [$response->getStatusCode(), $response->getData(true)];
}

beforeEach(function () {
    TestDatabase::boot();
    TestDatabase::company();
    TestDatabase::user();
    Carbon::setTestNow('2027-05-01T08:00:00Z');
    app()->instance(InvoiceRaiser::class, app(StatementOnly::class));
    Container::getInstance()->forgetInstance(RentalAnalytics::class);
    Container::getInstance()->forgetInstance(AnalyticsController::class);

    $this->vehicle = TestDatabase::vehicle(['name' => 'Corolla']);
    RentalVehicle::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => $this->vehicle, 'class' => 'Compact']);
});

afterEach(function () {
    Carbon::setTestNow();
    Container::getInstance()->forgetInstance(Permissions::class);
    Container::getInstance()->forgetInstance(InvoiceRaiser::class);
});

test('the dashboard, a report and the vehicle tab answer for the caller\'s company', function () {
    [$status, $body] = analyticsCall('metrics', 'analytics/metrics', ['from' => '2027-04-01T00:00:00Z', 'to' => '2027-05-01T00:00:00Z']);
    expect($status)->toBe(200)->and($body)->toMatchArray(['vehicles' => 1, 'out' => 0, 'from' => '2027-04-01T00:00:00Z']);

    [$status, $body] = analyticsCall('report', 'analytics/reports/utilisation', ['from' => '2027-04-01T00:00:00Z', 'to' => '2027-05-01T00:00:00Z', 'class' => 'Compact'], 'utilisation');
    expect($status)->toBe(200)
        ->and($body['report'])->toBe('utilisation')
        ->and($body['ledger'])->toBeFalse()
        ->and($body['tables'][0]['rows'][0])->toMatchArray(['vehicle' => 'Corolla', 'available_days' => 30.0])
        ->and($body['tables'][0]['columns'][0])->toBe(['key' => 'vehicle', 'type' => 'text']);

    [$status, $body] = analyticsCall('vehicle', "analytics/vehicles/{$this->vehicle}", [], $this->vehicle);
    expect($status)->toBe(200)->and($body['rentable'])->toMatchArray(['class' => 'Compact']);
});

test('without dates the last 30 days are used', function () {
    [, $body] = analyticsCall('metrics', 'analytics/metrics');
    expect($body['from'])->toBe('2027-04-01T08:00:00Z')->and($body['to'])->toBe('2027-05-01T08:00:00Z');
});

test('a bad period and an unknown report are refused with a reason', function () {
    expect(analyticsCall('metrics', 'analytics/metrics', ['from' => 'soon']))->toBe([422, ['errors' => ['Choose a valid start date.']]])
        ->and(analyticsCall('metrics', 'analytics/metrics', ['from' => '2027-05-01', 'to' => '2027-04-01']))->toBe([422, ['errors' => ['The end date must be after the start date.']]])
        ->and(analyticsCall('report', 'analytics/reports/revenue', ['from' => '2025-01-01', 'to' => '2027-01-01'], 'revenue'))->toBe([422, ['errors' => ['Choose a period of 400 days or less.']]])
        ->and(analyticsCall('report', 'analytics/reports/salaries', [], 'salaries'))->toBe([404, ['errors' => ['Report not found.']]]);
});

test('analytics need the report permission, and the vehicle tab the rental list permission', function () {
    $permissions = new RefusingAnalyticsPermissions();
    app()->instance(Permissions::class, $permissions);

    expect(analyticsCall('metrics', 'analytics/metrics'))->toBe([403, ['errors' => ['You do not have permission to view rental analytics.']]])
        ->and(analyticsCall('report', 'analytics/reports/revenue', [], 'revenue')[0])->toBe(403)
        ->and(analyticsCall('vehicle', "analytics/vehicles/{$this->vehicle}", [], $this->vehicle))->toBe([403, ['errors' => ['You do not have permission to view rentals.']]])
        ->and($permissions->asked)->toBe(['rentals view report', 'rentals view report', 'rentals list rental']);
});
