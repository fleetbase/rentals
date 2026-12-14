import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import RentalRatePlanModel, { RATE_UNITS } from '@fleetbase/rentals-engine/models/rental-rate-plan';
import RentalVehicleModel from '@fleetbase/rentals-engine/models/rental-vehicle';
import RentalBookingModel from '@fleetbase/rentals-engine/models/rental-booking';
import RentalModel, { RENTAL_STATUSES } from '@fleetbase/rentals-engine/models/rental';
import RentalRenterProfileModel, { ID_DOCUMENT_TYPES } from '@fleetbase/rentals-engine/models/rental-renter-profile';

module('Unit | Model | rental models', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('model:rental-rate-plan', RentalRatePlanModel);
        this.owner.register('model:rental-vehicle', RentalVehicleModel);
        this.owner.register('model:rental-booking', RentalBookingModel);
        this.owner.register('model:rental', RentalModel);
        this.owner.register('model:rental-renter-profile', RentalRenterProfileModel);
        this.store = this.owner.lookup('service:store');
    });

    test('a new rate plan starts active, in km, with no deposit or tax', function (assert) {
        const plan = this.store.createRecord('rental-rate-plan');

        assert.strictEqual(plan.status, 'active');
        assert.strictEqual(plan.distance_unit, 'km');
        assert.strictEqual(plan.deposit_amount, 0);
        assert.strictEqual(plan.tax_rate, 0);
        assert.true(plan.isActive);
        assert.false(plan.hasPrice);
    });

    test('a rate plan lists the units it has a price for, zero included', function (assert) {
        const plan = this.store.createRecord('rental-rate-plan', { daily_rate: 0, monthly_rate: 90000 });

        assert.deepEqual(RATE_UNITS, ['hourly_rate', 'daily_rate', 'weekly_rate', 'monthly_rate']);
        assert.deepEqual(plan.pricedUnits, ['daily_rate', 'monthly_rate']);
        assert.true(plan.hasPrice);

        plan.status = 'inactive';
        assert.false(plan.isActive);
    });

    test('a rental vehicle reads its name, plate and plan from the summaries', function (assert) {
        const vehicle = this.store.createRecord('rental-vehicle', { vehicle: { display_name: 'Hilux', plate_number: 'UBA 1' }, rate_plan: { name: 'Economy' } });
        const orphan = this.store.createRecord('rental-vehicle');

        assert.true(vehicle.active);
        assert.strictEqual(vehicle.name, 'Hilux');
        assert.strictEqual(vehicle.plateNumber, 'UBA 1');
        assert.strictEqual(vehicle.ratePlanName, 'Economy');
        assert.strictEqual(orphan.name, null);
        assert.strictEqual(orphan.plateNumber, null);
        assert.strictEqual(orphan.ratePlanName, null);
    });

    test('a new booking is a held block; a released or deleted one no longer holds', function (assert) {
        const booking = this.store.createRecord('rental-booking');

        assert.strictEqual(booking.kind, 'block');
        assert.strictEqual(booking.status, 'held');
        assert.true(booking.isBlock);
        assert.true(booking.isHolding);

        booking.kind = 'rental';
        booking.status = 'released';
        assert.false(booking.isBlock);
        assert.false(booking.isHolding);
    });

    test('a rental starts as a quote and knows which actions it allows', function (assert) {
        const rental = this.store.createRecord('rental', { public_id: 'rental_abc' });

        assert.deepEqual(RENTAL_STATUSES, ['quote', 'reserved', 'active', 'returned', 'closed', 'cancelled', 'no_show']);
        assert.true(rental.isQuote);
        assert.true(rental.isOpen);
        assert.false(rental.isCancelled);
        assert.strictEqual(rental.reference, 'rental_abc', 'a quote is known by its public id');

        rental.setProperties({ status: 'reserved', number: 'RNT-0001' });
        assert.true(rental.isReserved);
        assert.true(rental.isOpen);
        assert.strictEqual(rental.reference, 'RNT-0001');

        rental.status = 'no_show';
        assert.true(rental.isCancelled);
        assert.false(rental.isOpen);

        rental.status = 'active';
        assert.false(rental.isOpen);
        assert.false(rental.isCancelled);
    });

    test('a rental reads names from its summaries', function (assert) {
        const rental = this.store.createRecord('rental', {
            customer: { name: 'Acme Ltd' },
            renter: { name: 'Ada Lee' },
            vehicle: { display_name: 'Hilux', plate_number: 'ABC 1' },
        });

        assert.strictEqual(rental.customerName, 'Acme Ltd');
        assert.strictEqual(rental.renterName, 'Ada Lee');
        assert.strictEqual(rental.vehicleName, 'Hilux');
        assert.strictEqual(rental.plateNumber, 'ABC 1');

        const bare = this.store.createRecord('rental');
        assert.strictEqual(bare.customerName, null);
        assert.strictEqual(bare.renterName, null);
        assert.strictEqual(bare.vehicleName, null);
        assert.strictEqual(bare.plateNumber, null);
        assert.strictEqual(bare.reference, null);
    });

    test('a renter profile reads the person from its contact', function (assert) {
        const profile = this.store.createRecord('rental-renter-profile', { contact: { name: 'Ada Lee', email: 'ada@example.com', phone: '+6590000000' } });

        assert.deepEqual(ID_DOCUMENT_TYPES, ['passport', 'national_id', 'residence_permit', 'other']);
        assert.false(profile.verified);
        assert.strictEqual(profile.name, 'Ada Lee');
        assert.strictEqual(profile.email, 'ada@example.com');
        assert.strictEqual(profile.phone, '+6590000000');

        const bare = this.store.createRecord('rental-renter-profile');
        assert.strictEqual(bare.name, null);
        assert.strictEqual(bare.email, null);
        assert.strictEqual(bare.phone, null);
    });

    test('a rental knows when it is out, back, and has handovers to show', function (assert) {
        const rental = this.store.createRecord('rental', { status: 'reserved', agreement_file_uuid: 'f1' });

        assert.strictEqual(rental.agreement_file_uuid, 'f1');
        assert.false(rental.isActive);
        assert.false(rental.hasHandovers);

        rental.status = 'active';
        assert.true(rental.isActive);
        assert.true(rental.hasHandovers);
        assert.false(rental.isOpen);

        rental.status = 'returned';
        assert.true(rental.isReturned);
        assert.true(rental.hasHandovers);

        rental.status = 'closed';
        assert.true(rental.hasHandovers);
        assert.false(rental.isReturned);
    });
});
