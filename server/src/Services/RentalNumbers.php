<?php

namespace Fleetbase\Rentals\Services;

use Fleetbase\Rentals\Models\RentalCounter;
use Fleetbase\Rentals\Support\RentalSettings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Allocates sequential rental numbers per company: the prefix setting, then the number
 * padded to five digits, e.g. RN-00042.
 *
 * The company's counter row is read and advanced under a row lock, so two confirmations at
 * the same moment get different numbers. Called inside the confirmation's transaction, the
 * lock is held until that commits: a confirmation that fails gives its number back.
 */
class RentalNumbers
{
    public const PAD = 5;

    public function next(?string $companyUuid = null): string
    {
        $companyUuid ??= session('company');
        $this->ensureCounter($companyUuid);

        return $this->connection()->transaction(function () use ($companyUuid) {
            $counter = $this->locking(RentalCounter::query()->where('company_uuid', $companyUuid))->firstOrFail();
            $number  = $counter->next_number;

            $this->beforeWrite();
            $counter->next_number = $number + 1;
            $counter->save();

            return $this->format($number);
        });
    }

    /**
     * Create the company's counter if it has none yet. Call this before opening a transaction
     * that will allocate a number: inside one, two first confirmations would both insert under
     * the same gap lock and one would fail with a deadlock.
     */
    public function ensureCounter(?string $companyUuid = null): void
    {
        $companyUuid ??= session('company');
        if (RentalCounter::query()->where('company_uuid', $companyUuid)->exists()) {
            return;
        }

        RentalCounter::query()->insertOrIgnore(['company_uuid' => $companyUuid, 'next_number' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function format(int $number): string
    {
        return RentalSettings::value('number_prefix') . str_pad((string) $number, static::PAD, '0', STR_PAD_LEFT);
    }

    /** Lock the rows the query reads. A hook so a test can show what happens without it. */
    protected function locking(Builder $query): Builder
    {
        return $query->lockForUpdate();
    }

    /** Called between reading the counter and advancing it. A hook so a test can widen the race. */
    protected function beforeWrite(): void
    {
    }

    protected function connection(): ConnectionInterface
    {
        return (new RentalCounter())->getConnection();
    }
}
