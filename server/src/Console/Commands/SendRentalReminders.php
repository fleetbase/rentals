<?php

namespace Fleetbase\Rentals\Console\Commands;

use Fleetbase\Rentals\Services\RentalReminders;
use Illuminate\Console\Command;

/**
 * Sends the rental reminders that are due. Safe to run at any time: a reminder already sent is
 * not sent again. Scheduled every 15 minutes.
 */
class SendRentalReminders extends Command
{
    protected $signature = 'rentals:remind';

    protected $description = 'Send rental reminders that are due: pick-ups, returns, overdue returns and deposits to refund.';

    public function handle(RentalReminders $reminders): int
    {
        $sent = $reminders->run();
        $this->info(sprintf(
            'Reminders sent: %d pick-up, %d return, %d overdue, %d deposit.',
            $sent['pickup_due'],
            $sent['return_due'],
            $sent['return_overdue'],
            $sent['deposit_refund_due']
        ));

        return self::SUCCESS;
    }
}
