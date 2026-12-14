<?php

namespace Fleetbase\Rentals\Models;

use Fleetbase\Models\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A reminder that has been sent: which rental, which kind and for which due time.
 */
class RentalReminder extends Model
{
    public const PICKUP_DUE         = 'pickup_due';
    public const RETURN_DUE         = 'return_due';
    public const RETURN_OVERDUE     = 'return_overdue';
    public const DEPOSIT_REFUND_DUE = 'deposit_refund_due';

    public const KINDS = [self::PICKUP_DUE, self::RETURN_DUE, self::RETURN_OVERDUE, self::DEPOSIT_REFUND_DUE];

    protected $table = 'rental_reminders';

    protected $fillable = ['uuid', 'company_uuid', 'rental_uuid', 'kind', 'due_at', 'sent_at'];

    protected $casts = [
        'due_at'  => 'datetime',
        'sent_at' => 'datetime',
    ];

    /**
     * Claim a reminder: true when this call recorded it, false when it was already sent. The
     * unique key decides, so two runs at once cannot both send it.
     */
    public static function claim(Rental $rental, string $kind, ?Carbon $dueAt, Carbon $now): bool
    {
        $at = $now->copy()->utc()->format('Y-m-d H:i:s');

        return static::query()->insertOrIgnore([
            'uuid'         => (string) Str::uuid(),
            'company_uuid' => $rental->company_uuid,
            'rental_uuid'  => $rental->uuid,
            'kind'         => $kind,
            'due_at'       => $dueAt?->copy()->utc()->format('Y-m-d H:i:s'),
            'sent_at'      => $at,
            'created_at'   => $at,
            'updated_at'   => $at,
        ]) === 1;
    }
}
