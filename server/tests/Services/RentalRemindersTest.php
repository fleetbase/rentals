<?php

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\Models\Setting;
use Fleetbase\Rentals\Events\RentalConfirmed;
use Fleetbase\Rentals\Listeners\SendRentalConfirmation;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Models\RentalReminder;
use Fleetbase\Rentals\Models\RentalRenterProfile;
use Fleetbase\Rentals\Notifications\RentalBookingConfirmed;
use Fleetbase\Rentals\Notifications\RentalDepositRefundDue;
use Fleetbase\Rentals\Notifications\RentalLicenceExpiring;
use Fleetbase\Rentals\Notifications\RentalPickupDue;
use Fleetbase\Rentals\Notifications\RentalReturnDue;
use Fleetbase\Rentals\Notifications\RentalReturnOverdue;
use Fleetbase\Rentals\Notifications\RentalReturnReminder;
use Fleetbase\Rentals\Services\RentalReminders;
use Fleetbase\Rentals\Support\RentalSettings;
use Fleetbase\Rentals\Support\StaffNotifier;
use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Fleetbase\TestSupport\LoggerManager;
use Illuminate\Container\Container;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;

/** Staff notices, recorded instead of looked up in the notification settings. */
class RecordingStaffNotifier extends StaffNotifier
{
    public array $sent = [];

    public bool $fail = false;

    public function notify(string $notice, Rental $rental): void
    {
        if ($this->fail) {
            throw new RuntimeException('Registry down');
        }
        $this->sent[] = [class_basename($notice), $rental->number];
    }
}

/** Customer emails, recorded instead of sent. */
class ReminderMailRecorder implements Dispatcher
{
    public array $sent = [];

    public function send($notifiables, $notification)
    {
        $this->sent[] = [$notifiables, $notification];
    }

    public function sendNow($notifiables, $notification, ?array $channels = null)
    {
        $this->send($notifiables, $notification);
    }
}

function remindRental(array $attributes = []): Rental
{
    static $count = 0;
    $count++;

    return Rental::create(array_merge([
        'company_uuid'  => TestDatabase::COMPANY,
        'number'        => sprintf('RN-%05d', $count),
        'status'        => Rental::STATUS_ACTIVE,
        'customer_uuid' => test()->customer,
        'customer_type' => Contact::class,
        'vehicle_uuid'  => test()->vehicle,
        'pickup_at'     => '2027-03-01T09:00:00Z',
        'return_due_at' => '2027-03-04T09:00:00Z',
        'currency'      => 'USD',
    ], $attributes));
}

function reminders(?string $at = null): array
{
    return app(RentalReminders::class)->run($at ? Carbon::parse($at) : null);
}

beforeEach(function () {
    TestDatabase::boot();
    TestDatabase::company();
    Carbon::setTestNow('2027-03-04T07:00:00Z');
    Container::getInstance()->make('config')->set('mail.from.address', 'desk@lovelace.test');

    $this->staff = new RecordingStaffNotifier();
    app()->instance(StaffNotifier::class, $this->staff);
    Container::getInstance()->forgetInstance(RentalReminders::class);

    $this->mail = new ReminderMailRecorder();
    Container::getInstance()->instance(Dispatcher::class, $this->mail);
    Illuminate\Support\Facades\Notification::clearResolvedInstances();

    $this->vehicle          = TestDatabase::vehicle(['name' => 'Corolla', 'plate_number' => 'SGX 1234']);
    $this->customer         = TestDatabase::contact(['name' => 'Grace Hopper', 'email' => 'grace@example.test']);
    LoggerManager::$records = [];
});

afterEach(function () {
    Carbon::setTestNow();
    Container::getInstance()->forgetInstance(Dispatcher::class);
    Container::getInstance()->forgetInstance(StaffNotifier::class);
    Illuminate\Support\Facades\Notification::clearResolvedInstances();
});

test('an empty table sends nothing and runs four small queries', function () {
    $queries = 0;
    Capsule::connection('testing')->listen(function () use (&$queries) {
        $queries++;
    });

    expect(reminders())->toBe(['pickup_due' => 0, 'return_due' => 0, 'return_overdue' => 0, 'deposit_refund_due' => 0])
        ->and($this->staff->sent)->toBe([])
        ->and($queries)->toBe(4);
});

test('a return coming up reminds staff and the customer once, and a moved return is reminded again', function () {
    $rental = remindRental(['return_due_at' => '2027-03-04T09:00:00Z']);

    expect(reminders())->toMatchArray(['return_due' => 1])
        ->and($this->staff->sent)->toBe([['RentalReturnDue', $rental->number]])
        ->and($this->mail->sent)->toHaveCount(1)
        ->and($this->mail->sent[0][0])->toBeInstanceOf(AnonymousNotifiable::class)
        ->and($this->mail->sent[0][0]->routes['mail'])->toBe('grace@example.test')
        ->and($this->mail->sent[0][1])->toBeInstanceOf(RentalReturnReminder::class);

    expect(reminders())->toMatchArray(['return_due' => 0])->and($this->staff->sent)->toHaveCount(1);

    $rental->update(['return_due_at' => '2027-03-04T09:30:00Z']);
    expect(reminders())->toMatchArray(['return_due' => 1])
        ->and(RentalReminder::query()->where('rental_uuid', $rental->uuid)->count())->toBe(2);
});

test('a return further off than the setting waits; 0 hours sends none', function () {
    remindRental(['return_due_at' => '2027-03-04T12:00:00Z']);
    expect(reminders())->toMatchArray(['return_due' => 0]);

    RentalSettings::save(['return_reminder_hours' => 6]);
    expect(reminders())->toMatchArray(['return_due' => 1]);

    remindRental(['return_due_at' => '2027-03-04T08:00:00Z']);
    RentalSettings::save(['return_reminder_hours' => 0]);
    expect(reminders())->toMatchArray(['return_due' => 0]);
});

test('without customer emails only staff are reminded', function () {
    RentalSettings::save(['email_customers' => false]);
    remindRental();

    expect(reminders())->toMatchArray(['return_due' => 1])->and($this->mail->sent)->toBe([]);
});

test('a reserved rental is reminded before its pick-up', function () {
    $soon  = remindRental(['status' => Rental::STATUS_RESERVED, 'pickup_at' => '2027-03-05T06:00:00Z', 'return_due_at' => '2027-03-07T06:00:00Z']);
    $later = remindRental(['status' => Rental::STATUS_RESERVED, 'pickup_at' => '2027-03-06T09:00:00Z', 'return_due_at' => '2027-03-08T06:00:00Z']);
    remindRental(['status' => Rental::STATUS_QUOTE, 'pickup_at' => '2027-03-04T10:00:00Z', 'return_due_at' => '2027-03-05T06:00:00Z']);

    expect(reminders())->toMatchArray(['pickup_due' => 1])
        ->and($this->staff->sent)->toBe([['RentalPickupDue', $soon->number]])
        ->and($this->mail->sent)->toBe([]);

    expect(reminders('2027-03-05T10:00:00Z'))->toMatchArray(['pickup_due' => 1])
        ->and($this->staff->sent[1])->toBe(['RentalPickupDue', $later->number]);
});

test('an overdue return is reported once the grace period has passed', function () {
    $late = remindRental(['return_due_at' => '2027-03-04T06:45:00Z']);
    expect(reminders())->toMatchArray(['return_overdue' => 0]);

    expect(reminders('2027-03-04T07:16:00Z'))->toMatchArray(['return_overdue' => 1])
        ->and($this->staff->sent)->toBe([['RentalReturnOverdue', $late->number]]);

    expect(reminders('2027-03-04T09:00:00Z'))->toMatchArray(['return_overdue' => 0]);
    remindRental(['status' => Rental::STATUS_RETURNED, 'return_due_at' => '2027-03-01T06:45:00Z']);
    expect(reminders('2027-03-04T09:00:00Z'))->toMatchArray(['return_overdue' => 0]);
});

test('a deposit still held past its refund date is reported once', function () {
    $held = remindRental([
        'status'                => Rental::STATUS_CLOSED,
        'deposit_amount'        => 20000,
        'deposit_status'        => Rental::DEPOSIT_HELD,
        'deposit_refund_due_at' => '2027-03-03T00:00:00Z',
    ]);
    remindRental(['status' => Rental::STATUS_CLOSED, 'deposit_amount' => 20000, 'deposit_status' => Rental::DEPOSIT_HELD, 'deposit_refund_due_at' => '2027-03-09T00:00:00Z']);
    remindRental(['status' => Rental::STATUS_CLOSED, 'deposit_amount' => 20000, 'deposit_applied' => 20000, 'deposit_status' => Rental::DEPOSIT_HELD, 'deposit_refund_due_at' => '2027-03-01T00:00:00Z']);
    remindRental(['status' => Rental::STATUS_CLOSED, 'deposit_amount' => 20000, 'deposit_status' => Rental::DEPOSIT_REFUNDED, 'deposit_refund_due_at' => '2027-03-01T00:00:00Z']);

    expect(reminders())->toMatchArray(['deposit_refund_due' => 1])
        ->and($this->staff->sent)->toBe([['RentalDepositRefundDue', $held->number]])
        ->and(reminders())->toMatchArray(['deposit_refund_due' => 0]);

    $notice = new RentalDepositRefundDue($held->fresh());
    expect($notice->title())->toBe('Deposit to refund: ' . $held->number)
        ->and($notice->sentence())->toContain('$200.00 of the deposit')
        ->and($notice->sentence())->toContain('Grace Hopper');
});

test('each company uses its own timing, and another company is untouched', function () {
    Setting::configure('company.company-other.' . RentalSettings::KEY, ['return_reminder_hours' => 1]);
    remindRental(['company_uuid' => 'company-other', 'return_due_at' => '2027-03-04T09:00:00Z']);
    $ours = remindRental(['return_due_at' => '2027-03-04T09:00:00Z']);

    expect(reminders())->toMatchArray(['return_due' => 1])
        ->and($this->staff->sent)->toBe([['RentalReturnDue', $ours->number]]);
});

test('a failed notice is logged and not sent again', function () {
    $this->staff->fail = true;
    remindRental();

    expect(reminders())->toMatchArray(['return_due' => 1])
        ->and(collect(LoggerManager::$records)->pluck('message'))->toContain('Rentals: a reminder could not be sent to staff.');

    $this->staff->fail = false;
    expect(reminders())->toMatchArray(['return_due' => 0])->and($this->staff->sent)->toBe([]);
});

test('staff notices read the rental in the company time zone and link to it', function () {
    $rental = remindRental();
    $notice = new RentalReturnDue($rental->fresh());

    expect($notice->title())->toBe('Return due: ' . $rental->number . ', Corolla (SGX 1234)')
        ->and($notice->sentence())->toBe('Corolla (SGX 1234) is due back from Grace Hopper on Thu 4 Mar 2027, 17:00 (Asia/Singapore) (rental ' . $rental->number . ').')
        ->and($notice->toArray(null))->toMatchArray(['event' => 'rental.return_due', 'rental_uuid' => $rental->uuid])
        ->and($notice->via(null))->toBe(['database', 'mail'])
        ->and($notice->toMail(null)->actionUrl)->toContain('rentals/rentals/' . $rental->uuid);

    foreach ([RentalPickupDue::class, RentalReturnOverdue::class, RentalLicenceExpiring::class] as $class) {
        $other = new $class($rental->fresh());
        expect($other->title())->toContain($rental->number)->and($other->sentence())->not->toBe('')->and($other->event())->toStartWith('rental.');
    }

    $mail = (new RentalReturnReminder($rental->fresh()))->toMail(null);
    expect($mail->subject)->toBe('Corolla (SGX 1234) is due back Thu 4 Mar 2027, 17:00')
        ->and($mail->from)->toBe(['desk@lovelace.test', 'Lovelace Car Hire']);
});

test('confirming emails the booking to the customer and warns staff about a licence ending first', function () {
    RentalSettings::save(['agreement_terms' => "1. No smoking.\n\n2. Return it clean."]);
    $profile = RentalRenterProfile::create(['company_uuid' => TestDatabase::COMPANY, 'contact_uuid' => $this->customer, 'licence_number' => 'S1', 'licence_expires_at' => '2027-03-02']);
    $rental  = remindRental(['status' => Rental::STATUS_RESERVED, 'renter_profile_uuid' => $profile->uuid, 'estimated_total' => 15000, 'deposit_amount' => 20000]);

    app(SendRentalConfirmation::class)->handle(new RentalConfirmed($rental->fresh()));

    expect($this->mail->sent)->toHaveCount(1)
        ->and($this->mail->sent[0][1])->toBeInstanceOf(RentalBookingConfirmed::class)
        ->and($this->staff->sent)->toBe([['RentalLicenceExpiring', $rental->number]]);

    $mail  = $this->mail->sent[0][1]->toMail(null);
    $lines = implode("\n", $mail->introLines);
    expect($mail->subject)->toBe("Your rental {$rental->number} with Lovelace Car Hire is confirmed")
        ->and($lines)->toContain('Vehicle: Corolla (SGX 1234)')
        ->and($lines)->toContain('Pick-up: Mon 1 Mar 2027, 17:00 (Asia/Singapore)')
        ->and($lines)->toContain('Estimated price: $150.00')
        ->and($lines)->toContain('Deposit: $200.00')
        ->and($lines)->toContain('2. Return it clean.');

    $notice = new RentalLicenceExpiring($rental->fresh());
    expect($notice->sentence())->toStartWith("The renter's driving licence runs out on 2 Mar 2027");
});

test('confirming without customer emails, or without an address, sends no email', function () {
    RentalSettings::save(['email_customers' => false]);
    app(SendRentalConfirmation::class)->handle(new RentalConfirmed(remindRental(['status' => Rental::STATUS_RESERVED])));
    expect($this->mail->sent)->toBe([])->and($this->staff->sent)->toBe([]);

    RentalSettings::save(['email_customers' => true]);
    $nobody = TestDatabase::contact(['email' => null]);
    app(SendRentalConfirmation::class)->handle(new RentalConfirmed(remindRental(['status' => Rental::STATUS_RESERVED, 'customer_uuid' => $nobody])));
    expect($this->mail->sent)->toBe([]);
});
