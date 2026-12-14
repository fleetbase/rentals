<?php

namespace Fleetbase\Rentals\Services;

use Fleetbase\Rentals\Contracts\InvoiceRaiser;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalBooking;
use Fleetbase\Rentals\Models\RentalCharge;
use Fleetbase\Rentals\Models\RentalDamage;
use Fleetbase\Rentals\Models\RentalHandover;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Support\Integrations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The rental figures behind the Analytics dashboard, the five fixed reports and the Rentals tab
 * on a vehicle. Every query is limited to one company, and the figures come from the extension's
 * own tables, so they work with or without Ledger; invoiced, paid and outstanding amounts are
 * added when Ledger is installed.
 *
 * A report is a list of tables, each with column keys and types (the console names the columns),
 * rows of plain values and, where they add up, totals. Money is in minor units with its currency;
 * days are decimal days; utilisation is a percentage.
 *
 * Time on rent runs from the actual pick-up (the planned one before check-out) to the actual
 * return; a vehicle still out counts until now, or until its return time if that is later.
 * Blocked time is taken off the time available.
 */
class RentalAnalytics
{
    public const REPORTS = ['utilisation', 'revenue', 'hire-register', 'damage-and-charges', 'overdue-and-deposits'];

    public const REVENUE_GROUPS = ['type', 'vehicle', 'class', 'customer'];

    /** Rentals whose vehicle has been out. */
    protected const RENTED = [Rental::STATUS_ACTIVE, Rental::STATUS_RETURNED, Rental::STATUS_CLOSED];

    public function __construct(protected InvoiceRaiser $raiser)
    {
    }

    // ---------------------------------------------------------------------
    // Dashboard
    // ---------------------------------------------------------------------

    /**
     * The dashboard's figures for a period, with what is happening now.
     *
     * @param Carbon|null $dayEnd the end of the viewer's day, for returns due today
     */
    public function metrics(string $company, Carbon $from, Carbon $to, array $filters = [], ?Carbon $dayEnd = null): array
    {
        $now    = Carbon::now();
        $dayEnd ??= $now->copy()->endOfDay();

        $utilisation = $this->utilisationRows($company, $from, $to, $filters);
        $rented      = array_sum(array_column($utilisation, 'rented_seconds'));
        $available   = array_sum(array_column($utilisation, 'available_seconds'));

        $active  = $this->rentals($company, $filters)->where('status', Rental::STATUS_ACTIVE)->get(['uuid', 'return_due_at']);
        $revenue = $this->revenueByCurrency($this->closedIn($company, $from, $to, $filters)->pluck('uuid'));

        $returned = $this->rentals($company, $filters)
            ->whereIn('status', [Rental::STATUS_RETURNED, Rental::STATUS_CLOSED])
            ->whereNotNull('picked_up_at')
            ->whereBetween('returned_at', [$from, $to])
            ->get(['picked_up_at', 'returned_at']);
        $lengths = $returned->map(fn (Rental $rental) => $rental->picked_up_at->diffInSeconds($rental->returned_at) / 86400);

        $deposits = $this->heldDeposits($company, $filters);

        return [
            'from'         => $from->toIso8601ZuluString(),
            'to'           => $to->toIso8601ZuluString(),
            'utilisation'  => $available > 0 ? round($rented / $available * 100, 1) : null,
            'rented_days'  => round($rented / 86400, 1),
            'vehicles'     => count($utilisation),
            'idle'         => count(array_filter($utilisation, fn (array $row) => $row['rented_seconds'] <= 0)),
            'out'          => $active->count(),
            'returns_due'  => $active->filter(fn (Rental $rental) => $rental->return_due_at && $rental->return_due_at->between($now, $dayEnd))->count(),
            'overdue'      => $active->filter(fn (Rental $rental) => $rental->return_due_at && $rental->return_due_at->lessThan($now))->count(),
            'started'      => $this->rentals($company, $filters)->whereIn('status', static::RENTED)->whereBetween('picked_up_at', [$from, $to])->count(),
            'revenue'      => $revenue,
            'average_days' => $lengths->isEmpty() ? null : round($lengths->avg(), 1),
            'deposits'     => [
                'held'         => $deposits->count(),
                'refund_due'   => $deposits->filter(fn (Rental $rental) => $rental->deposit_refund_due_at && $rental->deposit_refund_due_at->lessThanOrEqualTo($now))->count(),
                'amounts'      => $this->sumByCurrency($deposits, fn (Rental $rental) => $rental->depositHeld()),
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // Reports
    // ---------------------------------------------------------------------

    /**
     * One of the fixed reports.
     *
     * @param array{class?: string|null, vehicle?: string|null, customer?: string|null, group?: string|null} $filters
     */
    public function report(string $report, string $company, Carbon $from, Carbon $to, array $filters = []): array
    {
        $tables = match ($report) {
            'utilisation'          => $this->utilisationReport($company, $from, $to, $filters),
            'revenue'              => $this->revenueReport($company, $from, $to, $filters),
            'hire-register'        => $this->hireRegister($company, $from, $to, $filters),
            'damage-and-charges'   => $this->damageAndCharges($company, $from, $to, $filters),
            'overdue-and-deposits' => $this->overdueAndDeposits($company, $filters),
            default                => throw new \InvalidArgumentException('Unknown report.'),
        };

        return [
            'report' => $report,
            'from'   => $from->toIso8601ZuluString(),
            'to'     => $to->toIso8601ZuluString(),
            'ledger' => Integrations::ledger(),
            'tables' => $tables,
        ];
    }

    /** Days on rent against days available, per vehicle and per class. */
    protected function utilisationReport(string $company, Carbon $from, Carbon $to, array $filters): array
    {
        $rows = $this->utilisationRows($company, $from, $to, $filters);
        usort($rows, fn (array $a, array $b) => [$b['utilisation'] ?? -1, $a['vehicle']] <=> [$a['utilisation'] ?? -1, $b['vehicle']]);

        $byVehicle = array_map(fn (array $row) => [
            'vehicle'        => $row['vehicle'],
            'plate'          => $row['plate'],
            'class'          => $row['class'],
            'rentals'        => $row['rentals'],
            'rented_days'    => $this->days($row['rented_seconds']),
            'blocked_days'   => $this->days($row['blocked_seconds']),
            'available_days' => $this->days($row['available_seconds']),
            'utilisation'    => $row['utilisation'],
            'vehicle_uuid'   => $row['vehicle_uuid'],
        ], $rows);

        $classes = [];
        foreach ($rows as $row) {
            $key                  = $row['class'] ?? '';
            $classes[$key] ??= ['class' => $row['class'], 'vehicles' => 0, 'idle' => 0, 'rented' => 0, 'available' => 0];
            $classes[$key]['vehicles']++;
            $classes[$key]['idle'] += $row['rented_seconds'] <= 0 ? 1 : 0;
            $classes[$key]['rented'] += $row['rented_seconds'];
            $classes[$key]['available'] += $row['available_seconds'];
        }
        ksort($classes);

        $byClass = array_values(array_map(fn (array $class) => [
            'class'          => $class['class'],
            'vehicles'       => $class['vehicles'],
            'idle'           => $class['idle'],
            'rented_days'    => $this->days($class['rented']),
            'available_days' => $this->days($class['available']),
            'utilisation'    => $this->percent($class['rented'], $class['available']),
        ], $classes));

        $rented    = array_sum(array_column($rows, 'rented_seconds'));
        $available = array_sum(array_column($rows, 'available_seconds'));

        return [
            [
                'id'      => 'by-vehicle',
                'columns' => $this->columns(['vehicle' => 'text', 'plate' => 'text', 'class' => 'text', 'rentals' => 'number', 'rented_days' => 'days', 'blocked_days' => 'days', 'available_days' => 'days', 'utilisation' => 'percent']),
                'rows'    => $byVehicle,
                'totals'  => $rows ? [
                    'rentals'        => array_sum(array_column($rows, 'rentals')),
                    'rented_days'    => $this->days($rented),
                    'blocked_days'   => $this->days(array_sum(array_column($rows, 'blocked_seconds'))),
                    'available_days' => $this->days($available),
                    'utilisation'    => $this->percent($rented, $available),
                ] : null,
            ],
            [
                'id'      => 'by-class',
                'columns' => $this->columns(['class' => 'text', 'vehicles' => 'number', 'idle' => 'number', 'rented_days' => 'days', 'available_days' => 'days', 'utilisation' => 'percent']),
                'rows'    => $byClass,
                'totals'  => null,
            ],
        ];
    }

    /**
     * Charges on rentals closed in the period, grouped by charge type, vehicle, class or customer;
     * with Ledger, what was invoiced, paid and is still owed on those rentals.
     */
    protected function revenueReport(string $company, Carbon $from, Carbon $to, array $filters): array
    {
        $group   = in_array($filters['group'] ?? null, static::REVENUE_GROUPS, true) ? $filters['group'] : 'type';
        $rentals = $this->closedIn($company, $from, $to, $filters)->with(['vehicle', 'customer'])->get()->keyBy('uuid');
        $classes = $this->classesFor($company, $rentals->pluck('vehicle_uuid')->filter()->unique()->all());
        $charges = $this->billableChargesOf($rentals->keys());

        $groups = [];
        foreach ($charges as $charge) {
            $rental        = $rentals->get($charge->rental_uuid);
            [$key, $label] = match ($group) {
                'vehicle'  => [$rental->vehicle_uuid, $this->vehicleName($rental)],
                'class'    => [$classes[$rental->vehicle_uuid] ?? '', $classes[$rental->vehicle_uuid] ?? null],
                'customer' => [$rental->customer_uuid, $rental->customer?->name],
                default    => [$charge->type, $charge->type],
            };
            $currency = $rental->currency ?? '';
            $id       = $key . '|' . $currency;

            $groups[$id] ??= ['group' => $label, 'currency' => $rental->currency, 'rentals' => [], 'lines' => 0, 'net' => 0, 'tax' => 0, 'gross' => 0];
            $groups[$id]['rentals'][$rental->uuid] = true;
            $groups[$id]['lines']++;
            $groups[$id]['net'] += (int) $charge->amount;
            $groups[$id]['tax'] += $charge->tax();
            $groups[$id]['gross'] += $charge->gross();
        }

        $rows = array_values(array_map(fn (array $row) => array_merge($row, ['rentals' => count($row['rentals'])]), $groups));
        usort($rows, fn (array $a, array $b) => [$a['currency'], $b['gross']] <=> [$b['currency'], $a['gross']]);

        $tables = [[
            'id'      => 'by-' . $group,
            'group'   => $group,
            'columns' => $this->columns(['group' => $group === 'type' ? 'charge-type' : 'text', 'rentals' => 'number', 'lines' => 'number', 'net' => 'money', 'tax' => 'money', 'gross' => 'money']),
            'rows'    => $rows,
            'totals'  => $this->moneyTotals($rows, ['net', 'tax', 'gross'], ['lines']),
        ]];

        if (Integrations::ledger()) {
            $tables[] = [
                'id'      => 'invoices',
                'columns' => $this->columns(['currency' => 'text', 'invoices' => 'number', 'invoiced' => 'money', 'paid' => 'money', 'outstanding' => 'money']),
                'rows'    => $this->invoiceTotals($rentals),
                'totals'  => null,
            ];
        }

        return $tables;
    }

    /** Who had which vehicle, from when to when, with both odometer readings: the look-up for fines and tolls. */
    protected function hireRegister(string $company, Carbon $from, Carbon $to, array $filters): array
    {
        $rentals = $this->rentals($company, $filters)
            ->whereIn('status', static::RENTED)
            ->whereNotNull('picked_up_at')
            ->where('picked_up_at', '<', $to)
            ->where(fn (Builder $query) => $query->whereNull('returned_at')->orWhere('returned_at', '>=', $from))
            ->with(['vehicle', 'customer', 'renterProfile.contact'])
            ->orderBy('picked_up_at')
            ->get();

        $readings = RentalHandover::query()
            ->whereIn('rental_uuid', $rentals->pluck('uuid'))
            ->get(['rental_uuid', 'kind', 'odometer'])
            ->groupBy('rental_uuid');

        $rows = $rentals->map(function (Rental $rental) use ($readings) {
            $handovers = $readings->get($rental->uuid, collect());

            return [
                'number'         => $rental->number,
                'vehicle'        => $this->vehicleName($rental),
                'plate'          => $rental->vehicle?->plate_number,
                'customer'       => $rental->customer?->name,
                'renter'         => $rental->renterProfile?->contact?->name,
                'licence'        => $rental->renterProfile?->licence_number,
                'picked_up_at'   => $rental->picked_up_at?->toIso8601ZuluString(),
                'returned_at'    => $rental->returned_at?->toIso8601ZuluString(),
                'odometer_out'   => $handovers->firstWhere('kind', 'check_out')?->odometer,
                'odometer_in'    => $handovers->firstWhere('kind', 'check_in')?->odometer,
                'status'         => $rental->status,
                'rental_uuid'    => $rental->uuid,
            ];
        })->values()->all();

        return [[
            'id'      => 'register',
            'columns' => $this->columns(['number' => 'text', 'vehicle' => 'text', 'plate' => 'text', 'customer' => 'text', 'renter' => 'text', 'licence' => 'text', 'picked_up_at' => 'datetime', 'returned_at' => 'datetime', 'odometer_out' => 'number', 'odometer_in' => 'number', 'status' => 'status']),
            'rows'    => $rows,
            'totals'  => null,
        ]];
    }

    /** Damage recorded in the period, and the charges other than the rental itself. */
    protected function damageAndCharges(string $company, Carbon $from, Carbon $to, array $filters): array
    {
        $rentalUuids = $this->rentals($company, $filters)->pluck('uuid');

        $damage = RentalDamage::query()
            ->where('company_uuid', $company)
            ->whereBetween('created_at', [$from, $to])
            ->where(function (Builder $query) use ($rentalUuids, $filters) {
                $query->whereIn('rental_uuid', $rentalUuids);
                if (empty($filters['customer'])) {
                    // Damage noted on a vehicle outside a rental still belongs to its vehicle.
                    $query->orWhere(fn (Builder $query) => $this->vehicleScope($query->whereNull('rental_uuid'), $filters));
                }
            })
            ->with(['rental.customer', 'rental.vehicle'])
            ->orderBy('created_at')
            ->get();
        $vehicles = $this->vehiclesFor($damage->pluck('vehicle_uuid')->unique()->all());

        $damageRows = $damage->map(fn (RentalDamage $item) => [
            'recorded_at'    => $item->created_at?->toIso8601ZuluString(),
            'vehicle'        => $vehicles[$item->vehicle_uuid]['name'] ?? null,
            'plate'          => $vehicles[$item->vehicle_uuid]['plate'] ?? null,
            'number'         => $item->rental?->number,
            'customer'       => $item->rental?->customer?->name,
            'area'           => $item->area,
            'description'    => $item->description,
            'severity'       => $item->severity,
            'pre_existing'   => (bool) $item->pre_existing,
            'chargeable'     => (bool) $item->chargeable,
            'estimated_cost' => $item->estimated_cost !== null ? (int) $item->estimated_cost : null,
            'currency'       => $item->rental?->currency,
            'rental_uuid'    => $item->rental_uuid,
        ])->values()->all();

        $charges = RentalCharge::query()
            ->where('company_uuid', $company)
            ->whereIn('rental_uuid', $rentalUuids)
            ->where('type', '!=', 'base')
            ->whereBetween('created_at', [$from, $to])
            ->with(['rental.customer', 'rental.vehicle'])
            ->orderBy('created_at')
            ->get();

        $chargeRows = $charges->map(fn (RentalCharge $charge) => [
            'added_at'    => $charge->created_at?->toIso8601ZuluString(),
            'number'      => $charge->rental?->number,
            'vehicle'     => $charge->rental ? $this->vehicleName($charge->rental) : null,
            'customer'    => $charge->rental?->customer?->name,
            'type'        => $charge->type,
            'description' => $charge->description,
            'amount'      => $charge->gross(),
            'currency'    => $charge->rental?->currency,
            'waived'      => $charge->isWaived(),
            'rental_uuid' => $charge->rental_uuid,
        ])->values()->all();

        return [
            [
                'id'      => 'damage',
                'columns' => $this->columns(['recorded_at' => 'datetime', 'vehicle' => 'text', 'plate' => 'text', 'number' => 'text', 'customer' => 'text', 'area' => 'text', 'description' => 'text', 'severity' => 'severity', 'pre_existing' => 'boolean', 'chargeable' => 'boolean', 'estimated_cost' => 'money']),
                'rows'    => $damageRows,
                'totals'  => null,
            ],
            [
                'id'      => 'charges',
                'columns' => $this->columns(['added_at' => 'datetime', 'number' => 'text', 'vehicle' => 'text', 'customer' => 'text', 'type' => 'charge-type', 'description' => 'text', 'amount' => 'money', 'waived' => 'boolean']),
                'rows'    => $chargeRows,
                'totals'  => $this->moneyTotals(array_values(array_filter($chargeRows, fn (array $row) => !$row['waived'])), ['amount']),
            ],
        ];
    }

    /** Returns past due now, and deposits still held. The date range does not apply: this is the position today. */
    protected function overdueAndDeposits(string $company, array $filters): array
    {
        $now = Carbon::now();

        $overdue = $this->rentals($company, $filters)
            ->where('status', Rental::STATUS_ACTIVE)
            ->where('return_due_at', '<', $now)
            ->with(['vehicle', 'customer'])
            ->orderBy('return_due_at')
            ->get()
            ->map(fn (Rental $rental) => [
                'number'      => $rental->number,
                'vehicle'     => $this->vehicleName($rental),
                'plate'       => $rental->vehicle?->plate_number,
                'customer'    => $rental->customer?->name,
                'phone'       => $rental->customer?->phone,
                'due_at'      => $rental->return_due_at?->toIso8601ZuluString(),
                'hours_late'  => round($rental->return_due_at->diffInSeconds($now) / 3600, 1),
                'rental_uuid' => $rental->uuid,
            ])->values()->all();

        $deposits = $this->heldDeposits($company, $filters)
            ->load('customer')
            ->sortBy(fn (Rental $rental) => $rental->deposit_refund_due_at?->getTimestamp() ?? PHP_INT_MAX)
            ->map(fn (Rental $rental) => [
                'number'        => $rental->number,
                'customer'      => $rental->customer?->name,
                'status'        => $rental->status,
                'held'          => $rental->depositHeld(),
                'currency'      => $rental->currency,
                'received_at'   => $rental->deposit_received_at?->toIso8601ZuluString(),
                'refund_due_at' => $rental->deposit_refund_due_at?->toIso8601ZuluString(),
                'refund_late'   => $rental->deposit_refund_due_at !== null && $rental->deposit_refund_due_at->lessThanOrEqualTo($now),
                'rental_uuid'   => $rental->uuid,
            ])->values()->all();

        return [
            [
                'id'      => 'overdue',
                'columns' => $this->columns(['number' => 'text', 'vehicle' => 'text', 'plate' => 'text', 'customer' => 'text', 'phone' => 'text', 'due_at' => 'datetime', 'hours_late' => 'hours']),
                'rows'    => $overdue,
                'totals'  => null,
            ],
            [
                'id'      => 'deposits',
                'columns' => $this->columns(['number' => 'text', 'customer' => 'text', 'status' => 'status', 'held' => 'money', 'received_at' => 'datetime', 'refund_due_at' => 'datetime', 'refund_late' => 'boolean']),
                'rows'    => $deposits,
                'totals'  => $this->moneyTotals($deposits, ['held']),
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // A vehicle's Rentals tab
    // ---------------------------------------------------------------------

    /** What the Rentals tab on a Fleet-Ops vehicle shows. */
    public function vehicleSummary(string $company, string $vehicleUuid): array
    {
        $now      = Carbon::now();
        $rentable = RentalVehicle::query()->where('company_uuid', $company)->where('vehicle_uuid', $vehicleUuid)->with('ratePlan')->first();
        $rentals  = Rental::query()->where('company_uuid', $company)->where('vehicle_uuid', $vehicleUuid);

        $current = (clone $rentals)->where('status', Rental::STATUS_ACTIVE)->with('customer')->first();
        $next    = (clone $rentals)->where('status', Rental::STATUS_RESERVED)->where('pickup_at', '>=', $now->copy()->subDay())->orderBy('pickup_at')->with('customer')->first();
        $recent  = (clone $rentals)->whereNotIn('status', [Rental::STATUS_QUOTE])->orderByDesc('pickup_at')->limit(10)->with('customer')->get();

        $from = $now->copy()->subDays(30);
        $util = $this->utilisationRows($company, $from, $now, ['vehicle' => $vehicleUuid], includeAll: true)[0] ?? null;

        $describe = fn (?Rental $rental) => $rental ? [
            'uuid'          => $rental->uuid,
            'number'        => $rental->number,
            'status'        => $rental->status,
            'customer'      => $rental->customer?->name,
            'pickup_at'     => ($rental->picked_up_at ?? $rental->pickup_at)?->toIso8601ZuluString(),
            'return_due_at' => $rental->return_due_at?->toIso8601ZuluString(),
            'returned_at'   => $rental->returned_at?->toIso8601ZuluString(),
            'total'         => (int) ($rental->total ?: $rental->estimated_total),
            'currency'      => $rental->currency,
        ] : null;

        return [
            'rentable' => $rentable ? [
                'uuid'      => $rentable->uuid,
                'class'     => $rentable->class,
                'active'    => (bool) $rentable->active,
                'rate_plan' => $rentable->ratePlan?->name,
            ] : null,
            'current'     => $describe($current),
            'next'        => $describe($next),
            'recent'      => $recent->map($describe)->values()->all(),
            'count'       => (clone $rentals)->whereIn('status', static::RENTED)->count(),
            'utilisation' => $util ? [
                'days'        => 30,
                'rented_days' => $this->days($util['rented_seconds']),
                'percent'     => $util['utilisation'],
            ] : null,
        ];
    }

    // ---------------------------------------------------------------------
    // Utilisation
    // ---------------------------------------------------------------------

    /**
     * Per rentable vehicle: seconds on rent, blocked and available in the period, and the share
     * of available time on rent. A vehicle taken out of the rental fleet still counts when it was
     * rented in the period.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function utilisationRows(string $company, Carbon $from, Carbon $to, array $filters, bool $includeAll = false): array
    {
        $now    = Carbon::now();
        $period = max(0, $from->diffInSeconds($to, false));

        $fleet = RentalVehicle::query()->where('company_uuid', $company)->with('vehicle');
        if (!empty($filters['class'])) {
            $fleet->where('class', $filters['class']);
        }
        if (!empty($filters['vehicle'])) {
            $fleet->where('vehicle_uuid', $filters['vehicle']);
        }
        $fleet = $fleet->get()->keyBy('vehicle_uuid');
        if ($fleet->isEmpty()) {
            return [];
        }

        $rentals = Rental::query()
            ->where('company_uuid', $company)
            ->whereIn('vehicle_uuid', $fleet->keys())
            ->whereIn('status', static::RENTED)
            ->when(!empty($filters['customer']), fn (Builder $query) => $query->where('customer_uuid', $filters['customer']))
            ->where(fn (Builder $query) => $query->where('picked_up_at', '<', $to)->orWhere(fn (Builder $query) => $query->whereNull('picked_up_at')->where('pickup_at', '<', $to)))
            ->where(fn (Builder $query) => $query->whereNull('returned_at')->orWhere('returned_at', '>', $from))
            ->get(['uuid', 'vehicle_uuid', 'status', 'pickup_at', 'picked_up_at', 'return_due_at', 'returned_at']);

        $blocks = RentalBooking::query()
            ->where('company_uuid', $company)
            ->whereIn('vehicle_uuid', $fleet->keys())
            ->where('kind', RentalBooking::KIND_BLOCK)
            ->whereIn('status', RentalBooking::HOLDING)
            ->where('starts_at', '<', $to)
            ->where('ends_at', '>', $from)
            ->get(['vehicle_uuid', 'starts_at', 'ends_at']);

        $rows = [];
        foreach ($fleet as $vehicleUuid => $entry) {
            $mine    = $rentals->where('vehicle_uuid', $vehicleUuid);
            $rented  = 0;
            foreach ($mine as $rental) {
                $start = $rental->picked_up_at ?? $rental->pickup_at;
                $end   = $rental->returned_at ?? ($rental->return_due_at && $rental->return_due_at->greaterThan($now) ? $rental->return_due_at : $now);
                $rented += $this->overlap($start, $end, $from, $to);
            }
            $blocked   = $blocks->where('vehicle_uuid', $vehicleUuid)->sum(fn (RentalBooking $block) => $this->overlap($block->starts_at, $block->ends_at, $from, $to));
            $available = max(0, $period - min($period, $blocked));

            if (!$includeAll && !$entry->active && $rented <= 0) {
                continue;
            }

            $rows[] = [
                'vehicle_uuid'      => $vehicleUuid,
                'vehicle'           => $entry->vehicle ? trim((string) ($entry->vehicle->display_name ?? $entry->vehicle->name)) : null,
                'plate'             => $entry->vehicle?->plate_number,
                'class'             => $entry->class,
                'rentals'           => $mine->count(),
                'rented_seconds'    => $rented,
                'blocked_seconds'   => min($period, $blocked),
                'available_seconds' => $available,
                'utilisation'       => $this->percent($rented, $available),
            ];
        }

        return $rows;
    }

    /** Seconds of [start, end) inside [from, to). */
    protected function overlap(?Carbon $start, ?Carbon $end, Carbon $from, Carbon $to): int
    {
        if (!$start || !$end) {
            return 0;
        }
        $start = $start->greaterThan($from) ? $start : $from;
        $end   = $end->lessThan($to) ? $end : $to;

        return max(0, (int) $start->diffInSeconds($end, false));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /** The company's rentals with the vehicle, class and customer filters applied. */
    protected function rentals(string $company, array $filters): Builder
    {
        $query = Rental::query()->where('company_uuid', $company);
        if (!empty($filters['customer'])) {
            $query->where('customer_uuid', $filters['customer']);
        }

        return $this->vehicleScope($query, $filters, $company);
    }

    protected function vehicleScope(Builder $query, array $filters, ?string $company = null): Builder
    {
        if (!empty($filters['vehicle'])) {
            $query->where('vehicle_uuid', $filters['vehicle']);
        }
        if (!empty($filters['class'])) {
            $query->whereIn('vehicle_uuid', RentalVehicle::query()
                ->when($company, fn (Builder $q) => $q->where('company_uuid', $company))
                ->where('class', $filters['class'])
                ->select('vehicle_uuid'));
        }

        return $query;
    }

    protected function closedIn(string $company, Carbon $from, Carbon $to, array $filters): Builder
    {
        return $this->rentals($company, $filters)->where('status', Rental::STATUS_CLOSED)->whereBetween('closed_at', [$from, $to]);
    }

    protected function heldDeposits(string $company, array $filters): Collection
    {
        return $this->rentals($company, $filters)
            ->where('deposit_status', Rental::DEPOSIT_HELD)
            ->whereColumn('deposit_amount', '>', 'deposit_applied')
            ->get();
    }

    /** @param Collection<int, string> $rentalUuids */
    protected function billableChargesOf(Collection $rentalUuids): Collection
    {
        return $rentalUuids->isEmpty() ? collect() : RentalCharge::query()->whereIn('rental_uuid', $rentalUuids)->whereNull('waived_at')->get();
    }

    /**
     * Gross billable charges per currency, largest first.
     *
     * @param Collection<int, string> $rentalUuids
     */
    protected function revenueByCurrency(Collection $rentalUuids): array
    {
        $currencies = Rental::query()->whereIn('uuid', $rentalUuids)->pluck('currency', 'uuid');
        $totals     = [];
        foreach ($this->billableChargesOf($rentalUuids) as $charge) {
            $currency          = $currencies[$charge->rental_uuid] ?? null;
            $totals[$currency] = ($totals[$currency] ?? 0) + $charge->gross();
        }
        arsort($totals);

        return array_map(fn ($currency, $amount) => ['currency' => $currency ?: null, 'amount' => $amount], array_keys($totals), array_values($totals));
    }

    protected function sumByCurrency(Collection $rentals, \Closure $amount): array
    {
        $totals = [];
        foreach ($rentals as $rental) {
            $totals[$rental->currency ?? ''] = ($totals[$rental->currency ?? ''] ?? 0) + $amount($rental);
        }
        arsort($totals);

        return array_map(fn ($currency, $value) => ['currency' => $currency ?: null, 'amount' => $value], array_keys($totals), array_values($totals));
    }

    /** Ledger's invoiced, paid and outstanding amounts for the rentals, per currency. */
    protected function invoiceTotals(Collection $rentals): array
    {
        $uuids = $rentals->flatMap(fn (Rental $rental) => $rental->invoiceUuids())->unique()->values()->all();
        if (!$uuids) {
            return [];
        }

        try {
            $summaries = $this->raiser->summaries($uuids);
        } catch (\Throwable) {
            return [];
        }

        $rows = [];
        foreach ($summaries as $invoice) {
            $currency                  = $invoice['currency'] ?? '';
            $rows[$currency] ??= ['currency' => $invoice['currency'] ?? null, 'invoices' => 0, 'invoiced' => 0, 'paid' => 0, 'outstanding' => 0];
            $rows[$currency]['invoices']++;
            $rows[$currency]['invoiced'] += (int) ($invoice['total'] ?? 0);
            $rows[$currency]['paid'] += (int) ($invoice['amount_paid'] ?? 0);
            $rows[$currency]['outstanding'] += (int) ($invoice['balance'] ?? 0);
        }

        return array_values($rows);
    }

    /** Totals of money columns, when the rows share one currency; plain counts always. */
    protected function moneyTotals(array $rows, array $money, array $counts = []): ?array
    {
        if (!$rows) {
            return null;
        }

        $totals = [];
        foreach ($counts as $key) {
            $totals[$key] = array_sum(array_column($rows, $key));
        }

        $currencies = array_unique(array_map(fn (array $row) => $row['currency'] ?? null, $rows));
        if (count($currencies) === 1) {
            $totals['currency'] = reset($currencies);
            foreach ($money as $key) {
                $totals[$key] = array_sum(array_map(fn (array $row) => (int) ($row[$key] ?? 0), $rows));
            }
        }

        return $totals ?: null;
    }

    /** @return array<string, string|null> class by Fleet-Ops vehicle uuid */
    protected function classesFor(string $company, array $vehicleUuids): array
    {
        return $vehicleUuids ? RentalVehicle::query()->where('company_uuid', $company)->whereIn('vehicle_uuid', $vehicleUuids)->pluck('class', 'vehicle_uuid')->all() : [];
    }

    /** @return array<string, array{name: string|null, plate: string|null}> */
    protected function vehiclesFor(array $vehicleUuids): array
    {
        if (!$vehicleUuids) {
            return [];
        }

        $class = \Fleetbase\FleetOps\Models\Vehicle::class;

        return $class::query()->whereIn('uuid', $vehicleUuids)->get()->mapWithKeys(fn ($vehicle) => [
            $vehicle->uuid => ['name' => trim((string) ($vehicle->display_name ?? $vehicle->name)), 'plate' => $vehicle->plate_number],
        ])->all();
    }

    protected function vehicleName(Rental $rental): ?string
    {
        $vehicle = $rental->vehicle;

        return $vehicle ? trim((string) ($vehicle->display_name ?? $vehicle->name)) : null;
    }

    /** @param array<string, string> $types column key => type */
    protected function columns(array $types): array
    {
        return array_map(fn (string $key, string $type) => ['key' => $key, 'type' => $type], array_keys($types), array_values($types));
    }

    protected function days(int|float $seconds): float
    {
        return round($seconds / 86400, 1);
    }

    protected function percent(int|float $part, int|float $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }
}
