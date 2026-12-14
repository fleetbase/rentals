<?php

namespace Fleetbase\Rentals\Http\Controllers\Internal\v1;

use Fleetbase\Attributes\SkipAuthorizationCheck;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Rentals\Services\RentalAnalytics;
use Fleetbase\Rentals\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * Rental analytics: the dashboard's figures, the five fixed reports, and the Rentals tab on a
 * Fleet-Ops vehicle. The dashboard and reports need "rentals view report"; the vehicle tab needs
 * "rentals list rental". Every figure is for the caller's company.
 */
class AnalyticsController extends Controller
{
    /** The longest period a report covers, so one request cannot scan years of rentals. */
    public const MAX_DAYS = 400;

    public function __construct(protected RentalAnalytics $analytics)
    {
    }

    #[SkipAuthorizationCheck]
    public function metrics(Request $request): JsonResponse
    {
        if ($refused = $this->refuseUnless('rentals view report', 'view rental analytics')) {
            return $refused;
        }
        if ($invalid = $this->invalidPeriod($request)) {
            return $invalid;
        }
        [$from, $to] = $this->period($request);
        $dayEnd      = $request->filled('day_end') ? Carbon::parse($request->input('day_end')) : null;

        return response()->json($this->analytics->metrics(session('company'), $from, $to, $this->filters($request), $dayEnd));
    }

    #[SkipAuthorizationCheck]
    public function report(Request $request, string $report): JsonResponse
    {
        if ($refused = $this->refuseUnless('rentals view report', 'view rental reports')) {
            return $refused;
        }
        if (!in_array($report, RentalAnalytics::REPORTS, true)) {
            return response()->error('Report not found.', 404);
        }
        if ($invalid = $this->invalidPeriod($request)) {
            return $invalid;
        }
        [$from, $to] = $this->period($request);

        return response()->json($this->analytics->report($report, session('company'), $from, $to, $this->filters($request)));
    }

    #[SkipAuthorizationCheck]
    public function vehicle(string $vehicle): JsonResponse
    {
        if ($refused = $this->refuseUnless('rentals list rental', 'view rentals')) {
            return $refused;
        }

        return response()->json($this->analytics->vehicleSummary(session('company'), $vehicle));
    }

    /** @return array{class: string|null, vehicle: string|null, customer: string|null, group: string|null} */
    protected function filters(Request $request): array
    {
        $value = fn (string $key) => is_string($request->input($key)) && $request->input($key) !== '' ? $request->input($key) : null;

        return ['class' => $value('class'), 'vehicle' => $value('vehicle'), 'customer' => $value('customer'), 'group' => $value('group')];
    }

    /** @return array{0: Carbon, 1: Carbon} the period asked for, the last 30 days by default */
    protected function period(Request $request): array
    {
        $to   = $request->filled('to') ? Carbon::parse($request->input('to')) : Carbon::now();
        $from = $request->filled('from') ? Carbon::parse($request->input('from')) : $to->copy()->subDays(30);

        return [$from, $to];
    }

    protected function invalidPeriod(Request $request): ?JsonResponse
    {
        $validator = Validator::make((array) $request->all(), [
            'from'    => ['nullable', 'date'],
            'to'      => ['nullable', 'date'],
            'day_end' => ['nullable', 'date'],
        ], [
            'from.date'    => 'Choose a valid start date.',
            'to.date'      => 'Choose a valid end date.',
            'day_end.date' => 'Send a valid end of day.',
        ]);
        if ($validator->fails()) {
            return response()->error($validator->errors()->all(), 422);
        }

        [$from, $to] = $this->period($request);
        if ($to->lessThanOrEqualTo($from)) {
            return response()->error('The end date must be after the start date.', 422);
        }
        if ($from->diffInDays($to, true) > static::MAX_DAYS) {
            return response()->error(sprintf('Choose a period of %d days or less.', static::MAX_DAYS), 422);
        }

        return null;
    }

    protected function refuseUnless(string $permission, string $doing): ?JsonResponse
    {
        if (app(Permissions::class)->allows($permission)) {
            return null;
        }

        return response()->error(sprintf('You do not have permission to %s.', $doing), 403);
    }
}
