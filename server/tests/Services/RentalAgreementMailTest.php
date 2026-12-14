<?php

use Fleetbase\Rentals\Events\RentalCheckedOut;
use Fleetbase\Rentals\Listeners\SendRentalAgreement;
use Fleetbase\Rentals\Models\Rental;
use Fleetbase\Rentals\Notifications\RentalAgreementSigned;
use Fleetbase\Rentals\Services\RentalFiles;
use Fleetbase\Rentals\Tests\Support\HandoverFixtures;
use Fleetbase\Rentals\Tests\Support\TestDatabase;
use Illuminate\Container\Container;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Notifications\AnonymousNotifiable;

/** Records what would be sent instead of sending it. */
class RecordingNotifications implements Dispatcher
{
    public array $sent = [];

    public bool $fail = false;

    public function send($notifiables, $notification)
    {
        if ($this->fail) {
            throw new RuntimeException('Mail server down');
        }

        $this->sent[] = [$notifiables, $notification];
    }

    public function sendNow($notifiables, $notification, ?array $channels = null)
    {
        $this->send($notifiables, $notification);
    }
}

beforeEach(function () {
    TestDatabase::boot();
    TestDatabase::company();
    HandoverFixtures::storage($this);
    Container::getInstance()->make('config')->set('mail.from.address', 'desk@lovelace.test');

    $this->mail = new RecordingNotifications();
    Container::getInstance()->instance(Dispatcher::class, $this->mail);
    Illuminate\Support\Facades\Notification::clearResolvedInstances();

    $this->vehicle  = TestDatabase::vehicle(['name' => 'Corolla']);
    $this->customer = TestDatabase::contact(['name' => 'Grace Hopper', 'email' => 'grace@example.test']);
    $this->rental   = Rental::create([
        'company_uuid'  => TestDatabase::COMPANY,
        'number'        => 'RN-00007',
        'status'        => Rental::STATUS_ACTIVE,
        'customer_uuid' => $this->customer,
        'customer_type' => Fleetbase\FleetOps\Models\Contact::class,
        'vehicle_uuid'  => $this->vehicle,
        'pickup_at'     => '2027-05-01T09:00:00Z',
        'return_due_at' => '2027-05-03T09:00:00Z',
        'currency'      => 'USD',
    ]);
    $file = app(RentalFiles::class)->storeBytes($this->rental, '%PDF-1.7 agreement', RentalFiles::AGREEMENT_TYPE, 'Rental agreement RN-00007.pdf', 'application/pdf');
    $this->rental->update(['agreement_file_uuid' => $file->uuid]);
});

afterEach(function () {
    Container::getInstance()->forgetInstance(Dispatcher::class);
    Illuminate\Support\Facades\Notification::clearResolvedInstances();
    HandoverFixtures::cleanUp($this);
});

test('the signed agreement is emailed to the customer with the PDF attached', function () {
    (new SendRentalAgreement())->handle(new RentalCheckedOut($this->rental->fresh()));

    expect($this->mail->sent)->toHaveCount(1);
    [$to, $notification] = $this->mail->sent[0];
    $message             = $notification->toMail($to);

    expect($to)->toBeInstanceOf(AnonymousNotifiable::class)
        ->and($to->routes)->toBe(['mail' => 'grace@example.test'])
        ->and($notification)->toBeInstanceOf(RentalAgreementSigned::class)
        ->and($notification->via($to))->toBe(['mail'])
        ->and($message->subject)->toBe('Your rental agreement RN-00007 from Lovelace Car Hire')
        ->and($message->from)->toBe(['desk@lovelace.test', 'Lovelace Car Hire'])
        ->and($message->greeting)->toBe('Hello Grace Hopper,')
        ->and($message->introLines)->toContain('Thank you for renting with Lovelace Car Hire. Your signed agreement for rental RN-00007 is attached.')
        ->and($message->introLines)->toContain('Vehicle: Corolla · Due back: Mon 3 May 2027, 17:00 (Asia/Singapore)')
        ->and($message->rawAttachments)->toHaveCount(1)
        ->and($message->rawAttachments[0]['data'])->toBe('%PDF-1.7 agreement')
        ->and($message->rawAttachments[0]['name'])->toBe('Rental agreement RN-00007.pdf')
        ->and($message->rawAttachments[0]['options'])->toBe(['mime' => 'application/pdf']);
});

test('no email is sent without an agreement or a valid customer address', function () {
    $listener = new SendRentalAgreement();

    $listener->handle(new RentalCheckedOut($this->rental->fresh()->fill(['agreement_file_uuid' => null])));
    Capsule::table('contacts')->where('uuid', $this->customer)->update(['email' => 'not-an-address']);
    $listener->handle(new RentalCheckedOut($this->rental->fresh()));

    expect($this->mail->sent)->toBe([]);
});

test('a mail failure is logged and does not undo the check-out', function () {
    $this->mail->fail                             = true;
    Fleetbase\TestSupport\LoggerManager::$records = [];

    (new SendRentalAgreement())->handle(new RentalCheckedOut($this->rental->fresh()));

    expect(Fleetbase\TestSupport\LoggerManager::$records)->toHaveCount(1)
        ->and(Fleetbase\TestSupport\LoggerManager::$records[0]['message'])->toBe('Rentals: the agreement email could not be sent.');
});

test('a rental without a vehicle or due date still gets a short email', function () {
    $rental = $this->rental->fresh();
    $rental->setRelation('vehicle', null);
    $rental->return_due_at = null;

    $message = (new RentalAgreementSigned($rental))->toMail(new AnonymousNotifiable());

    expect($message->introLines)->toBe([
        'Thank you for renting with Lovelace Car Hire. Your signed agreement for rental RN-00007 is attached.',
        'Keep this email: the agreement lists the condition of the vehicle when you collected it.',
    ]);
});
