<?php

use Fleetbase\Rentals\Exceptions\BookingRefused;
use Fleetbase\Rentals\Models\RentalBooking;
use Fleetbase\Rentals\Models\RentalVehicle;
use Fleetbase\Rentals\Services\BookingService;
use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Illuminate\Database\Eloquent\Builder;

/*
 * Several processes try to book the same free slot at the same moment, on a real MySQL
 * server (SQLite has no row locks). Exactly one may win.
 *
 * Runs only when RENTALS_TEST_MYSQL_HOST names a throwaway server, e.g.
 *   docker run -d --rm --name rentals-test-mysql -p 33084:3306 -e MYSQL_ROOT_PASSWORD=test -e MYSQL_DATABASE=rentals_test mysql:8.4
 *   RENTALS_TEST_MYSQL_HOST=127.0.0.1 RENTALS_TEST_MYSQL_PORT=33084 RENTALS_TEST_MYSQL_PASSWORD=test php scripts/pest-runner.php server/tests/Concurrency
 */

const RACERS = 6;

beforeEach(function () {
    if (!TestDatabase::mysqlConnection()) {
        $this->markTestSkipped('Set RENTALS_TEST_MYSQL_HOST to run the concurrency tests against MySQL.');
    }
    if (!function_exists('pcntl_fork')) {
        $this->markTestSkipped('The concurrency tests need the pcntl extension.');
    }

    TestDatabase::boot(TestDatabase::mysqlConnection());
    $this->vehicle = TestDatabase::vehicle();
    RentalVehicle::create(['company_uuid' => TestDatabase::COMPANY, 'vehicle_uuid' => $this->vehicle]);
});

/** A booking service that waits between its overlap check and its insert, so racers overlap. */
class SlowBookingService extends BookingService
{
    protected function beforeWrite(): void
    {
        usleep(300_000);
    }
}

/** The same, with the vehicle lock taken out: what the lock prevents. */
class UnlockedBookingService extends SlowBookingService
{
    protected function locking(Builder $query): Builder
    {
        return $query;
    }
}

/**
 * Fork $count processes that each call $attempt($index) at the same moment, each on its
 * own connection. Returns how each ended: 'booked', 'refused', or an error message.
 *
 * @return array<int, string>
 */
function race(int $count, Closure $attempt): array
{
    // No open connection may be inherited: children would share its socket.
    app('db')->disconnect('mysql');
    app('db')->disconnect('testing');

    $startAt  = microtime(true) + 1.0;
    $outcomes = [];
    $children = [];

    for ($i = 0; $i < $count; $i++) {
        $file = tempnam(sys_get_temp_dir(), 'rentals-race-');
        $pid  = pcntl_fork();

        if ($pid === 0) {
            // A fresh connection per process: a forked PDO socket cannot be shared.
            $manager = app('db');
            $manager->purge('mysql');
            $manager->purge('testing');
            time_sleep_until($startAt);

            try {
                $attempt($i);
                $outcome = 'booked';
            } catch (BookingRefused) {
                $outcome = 'refused';
            } catch (Throwable $e) {
                $outcome = get_class($e) . ': ' . $e->getMessage();
            }

            file_put_contents($file, $outcome);
            // Leave at once: no shutdown handlers or destructors from the test runner.
            posix_kill(posix_getpid(), SIGKILL);
        }

        $children[$pid] = $file;
    }

    foreach ($children as $pid => $file) {
        pcntl_waitpid($pid, $status);
        $outcomes[] = (string) file_get_contents($file);
        unlink($file);
    }

    app('db')->purge('mysql');
    app('db')->purge('testing');

    return $outcomes;
}

test('racers for one free slot get one booking and the rest are refused', function () {
    $vehicle = $this->vehicle;

    $outcomes = race(RACERS, fn () => (new SlowBookingService())->hold($vehicle, '2027-06-01 09:00', '2027-06-01 12:00'));

    sort($outcomes);
    expect($outcomes)->toBe(['booked', ...array_fill(0, RACERS - 1, 'refused')])
        ->and(RentalBooking::query()->where('vehicle_uuid', $vehicle)->holding()->count())->toBe(1);
});

test('racers moving bookings onto one slot leave only one there', function () {
    $vehicle = $this->vehicle;
    $service = new BookingService();
    $uuids   = [];
    for ($i = 0; $i < RACERS; $i++) {
        $uuids[] = $service->hold($vehicle, sprintf('2027-06-%02d 09:00', 10 + $i), sprintf('2027-06-%02d 12:00', 10 + $i))->uuid;
    }

    // Each racer moves its own booking onto the same slot.
    $outcomes = race(RACERS, function (int $index) use ($uuids, $vehicle) {
        $booking = RentalBooking::query()->where('uuid', $uuids[$index])->first();
        (new SlowBookingService())->move($booking, $vehicle, '2027-06-01 09:00', '2027-06-01 12:00');
    });

    $onSlot = RentalBooking::query()->where('vehicle_uuid', $vehicle)->holding()->where('starts_at', '<', '2027-06-01 12:00:00')->count();

    sort($outcomes);
    expect($outcomes)->toBe(['booked', ...array_fill(0, RACERS - 1, 'refused')])
        ->and($onSlot)->toBe(1);
});

test('without the vehicle lock the same race double-books, so the test above can fail', function () {
    $vehicle = $this->vehicle;

    $outcomes = race(RACERS, fn () => (new UnlockedBookingService())->hold($vehicle, '2027-06-01 09:00', '2027-06-01 12:00'));

    expect(array_count_values($outcomes)['booked'] ?? 0)->toBeGreaterThan(1)
        ->and(RentalBooking::query()->where('vehicle_uuid', $vehicle)->holding()->count())->toBeGreaterThan(1);
});

/** A number allocator that waits between reading the counter and advancing it. */
class SlowRentalNumbers extends Fleetbase\Rentals\Services\RentalNumbers
{
    protected function beforeWrite(): void
    {
        usleep(200_000);
    }
}

/** The same, without the counter's row lock. */
class UnlockedRentalNumbers extends SlowRentalNumbers
{
    protected function locking(Builder $query): Builder
    {
        return $query;
    }
}

/** Race $count allocators for the first numbers of a new company; return the numbers they got. */
function raceForNumbers(int $count, string $class): array
{
    $file = tempnam(sys_get_temp_dir(), 'rentals-numbers-');

    race($count, function () use ($class, $file) {
        $number = (new $class())->next(TestDatabase::COMPANY);
        file_put_contents($file, $number . "\n", FILE_APPEND | LOCK_EX);
    });

    $numbers = array_values(array_filter(explode("\n", (string) file_get_contents($file))));
    unlink($file);
    sort($numbers);

    return $numbers;
}

test('racing confirmations of a new company get distinct numbers in sequence', function () {
    expect(raceForNumbers(RACERS, SlowRentalNumbers::class))->toBe(array_map(fn (int $n) => sprintf('RN-%05d', $n), range(1, RACERS)));
});

test('without the counter lock the same race hands out a number twice', function () {
    (new Fleetbase\Rentals\Services\RentalNumbers())->ensureCounter(TestDatabase::COMPANY);

    $numbers = raceForNumbers(RACERS, UnlockedRentalNumbers::class);

    expect(count(array_unique($numbers)))->toBeLessThan(count($numbers));
});
