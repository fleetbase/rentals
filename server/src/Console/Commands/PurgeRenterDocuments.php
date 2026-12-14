<?php

namespace Fleetbase\Rentals\Console\Commands;

use Fleetbase\Rentals\Services\RentalRetention;
use Illuminate\Console\Command;

/** Remove renter document scans and identity details kept past the retention period. */
class PurgeRenterDocuments extends Command
{
    protected $signature = 'rentals:purge-documents';

    protected $description = 'Remove renter licence and identity details kept past the retention period';

    public function handle(RentalRetention $retention): int
    {
        $result = $retention->purge();
        $this->info(sprintf('Purged %d renter profile(s) and %d document(s); %d failed.', $result['profiles'], $result['documents'], $result['failed']));

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
