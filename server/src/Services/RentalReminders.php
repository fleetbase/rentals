<?php

namespace Fleetbase\Rentals\Services;

use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalReminder;
use Fleetbase\Rentals\Notifications\RentalDepositRefundDue;
use Fleetbase\Rentals\Notifications\RentalPickupDue;
use Fleetbase\Rentals\Notifications\RentalReturnDue;
use Fleetbase\Rentals\Notifications\RentalReturnOverdue;
use Fleetbase\Rentals\Notifications\RentalReturnReminder;
use Fleetbase\Rentals\Support\RentalSettings;
use Fleetbase\Rentals\Support\StaffNotifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Sends the reminders that are due, for every company: pick-up coming up, return coming up,
 * return overdue, and a deposit still held past its refund date. Each reminder is sent once per
 * rental and due time (see RentalReminder::claim), so running this again sends nothing new, and
 * a moved return time is reminded again. Run by rentals:remind every 15 minutes.
 *
 * Timing comes from each company's settings. The queries read only rentals near their times,
 * through the indexed status and time columns, so an empty table costs four small queries.
 */
class RentalReminders
{
    /** How far ahead any company may set a reminder, which bounds the look-ahead queries. */
    public const MAX_HOURS = 72;

    /** A pick-up missed by more than this is left to the Today screen. */
    public const PICKUP_LOOKBACK_HOURS = 12;

    /** @var array<string, array<string, mixed>> settings per company, read once per run */
    protected array $settings = [];

    public function __construct(protected StaffNotifier $staff)
    {
    }

    /**
     * @return array<string, int> how many of each kind were sent
     */
    public function run(?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $this->settings = [];
        $sent           = array_fill_keys(RentalReminder::KINDS, 0);

        // Pick-ups coming up, or just missed.
        $this->each(
            Rental::query()->where('status', Rental::STATUS_RESERVED)->whereBetween('pickup_at', [$now->copy()->subHours(static::PICKUP_LOOKBACK_HOURS), $now->copy()->addHours(static::MAX_HOURS)]),
            function (Rental $rental, array $settings) use ($now, &$sent) {
                $hours = $settings['pickup_reminder_hours'];
                if ($hours > 0 && $rental->pickup_at->lessThanOrEqualTo($now->copy()->addHours($hours))) {
                    $sent[RentalReminder::PICKUP_DUE] += $this->send($rental, RentalReminder::PICKUP_DUE, $rental->pickup_at, $now, RentalPickupDue::class);
                }
            }
        );

        // Returns coming up. A return already past is overdue instead.
        $this->each(
            Rental::query()->where('status', Rental::STATUS_ACTIVE)->whereBetween('return_due_at', [$now, $now->copy()->addHours(static::MAX_HOURS)]),
            function (Rental $rental, array $settings) use ($now, &$sent) {
                $hours = $settings['return_reminder_hours'];
                if ($hours > 0 && $rental->return_due_at->lessThanOrEqualTo($now->copy()->addHours($hours))) {
                    $sent[RentalReminder::RETURN_DUE] += $this->send($rental, RentalReminder::RETURN_DUE, $rental->return_due_at, $now, RentalReturnDue::class, $settings['email_customers'] ? RentalReturnReminder::class : null);
                }
            }
        );

        // Returns overdue, once the grace period has passed.
        $this->each(
            Rental::query()->where('status', Rental::STATUS_ACTIVE)->where('return_due_at', '<', $now),
            function (Rental $rental, array $settings) use ($now, &$sent) {
                if ($rental->return_due_at->copy()->addMinutes($settings['grace_minutes'])->lessThan($now)) {
                    $sent[RentalReminder::RETURN_OVERDUE] += $this->send($rental, RentalReminder::RETURN_OVERDUE, $rental->return_due_at, $now, RentalReturnOverdue::class);
                }
            }
        );

        // Deposits still held after their refund date.
        $this->each(
            Rental::query()->where('deposit_status', Rental::DEPOSIT_HELD)->where('deposit_refund_due_at', '<=', $now)->whereColumn('deposit_amount', '>', 'deposit_applied'),
            function (Rental $rental) use ($now, &$sent) {
                $sent[RentalReminder::DEPOSIT_REFUND_DUE] += $this->send($rental, RentalReminder::DEPOSIT_REFUND_DUE, $rental->deposit_refund_due_at, $now, RentalDepositRefundDue::class);
            }
        );

        return $sent;
    }

    /**
     * Walk the matching rentals in pages, with their company's settings.
     */
    protected function each(Builder $query, \Closure $callback): void
    {
        $query->with(['vehicle', 'customer'])->chunkById(200, function ($rentals) use ($callback) {
            foreach ($rentals as $rental) {
                $callback($rental, $this->settings[$rental->company_uuid] ??= RentalSettings::forCompany($rental->company_uuid));
            }
        });
    }

    /**
     * Claim the reminder and send it: the staff notice, and the customer email when there is one.
     * A failure is logged and not retried, so nobody gets the same reminder twice.
     *
     * @return int 1 when sent now, 0 when it had been sent already
     */
    protected function send(Rental $rental, string $kind, ?Carbon $dueAt, Carbon $now, string $notice, ?string $customerMail = null): int
    {
        if (!RentalReminder::claim($rental, $kind, $dueAt, $now)) {
            return 0;
        }

        try {
            $this->staff->notify($notice, $rental);
        } catch (\Throwable $e) {
            Log::warning('Rentals: a reminder could not be sent to staff.', ['rental' => $rental->uuid, 'kind' => $kind, 'error' => $e->getMessage()]);
        }

        $email = $rental->customer?->email;
        if ($customerMail && is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            try {
                Notification::route('mail', $email)->notify(new $customerMail($rental));
            } catch (\Throwable $e) {
                Log::warning('Rentals: a reminder email could not be sent to the customer.', ['rental' => $rental->uuid, 'kind' => $kind, 'error' => $e->getMessage()]);
            }
        }

        return 1;
    }
}
