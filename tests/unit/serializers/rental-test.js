import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import RentalsApplicationSerializer from '@fleetbase/rentals-engine/serializers/rentals-application';
import RentalSerializer from '@fleetbase/rentals-engine/serializers/rental';
import RentalRenterProfileSerializer from '@fleetbase/rentals-engine/serializers/rental-renter-profile';
import RentalModel from '@fleetbase/rentals-engine/models/rental';
import RentalRenterProfileModel from '@fleetbase/rentals-engine/models/rental-renter-profile';
import RentalVehicleSerializer from '@fleetbase/rentals-engine/serializers/rental-vehicle';
import RentalRatePlanModel from '@fleetbase/rentals-engine/models/rental-rate-plan';
import RentalVehicleModel from '@fleetbase/rentals-engine/models/rental-vehicle';

module('Unit | Serializer | rental', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('model:rental-rate-plan', RentalRatePlanModel);
        this.owner.register('model:rental-vehicle', RentalVehicleModel);
        this.owner.register('model:rental', RentalModel);
        this.owner.register('model:rental-renter-profile', RentalRenterProfileModel);
        this.owner.register('serializer:rental-rate-plan', RentalsApplicationSerializer);
        this.owner.register('serializer:rental', RentalSerializer);
        this.owner.register('serializer:rental-renter-profile', RentalRenterProfileSerializer);
        this.owner.register('serializer:rental-vehicle', RentalVehicleSerializer);
        this.store = this.owner.lookup('service:store');
    });

    test('payloads are keyed by the snake_case model name', function (assert) {
        const serializer = this.store.serializerFor('rental-rate-plan');

        assert.strictEqual(serializer.payloadKeyFromModelName('rental-rate-plan'), 'rental_rate_plan');
        assert.strictEqual(serializer.modelNameFromPayloadKey('rental_rate_plans'), 'rental-rate-plan');
    });

    test('a rental vehicle does not send its read-only summaries', function (assert) {
        const vehicle = this.store.createRecord('rental-vehicle', {
            vehicle_uuid: 'vehicle-1',
            class: 'SUV',
            vehicle: { display_name: 'Hilux' },
            rate_plan: { name: 'Economy' },
        });
        const json = vehicle.serialize();

        assert.strictEqual(json.vehicle_uuid, 'vehicle-1');
        assert.strictEqual(json.class, 'SUV');
        assert.notOk('vehicle' in json, 'no vehicle summary');
        assert.notOk('rate_plan' in json, 'no rate plan summary');
    });

    test('a rental sends what people choose, never the prices or summaries the server works out', function (assert) {
        const rental = this.store.createRecord('rental', {
            customer_uuid: 'contact-1',
            customer_type: 'contact',
            vehicle_uuid: 'vehicle-1',
            pickup_at: new Date('2027-03-01T10:00:00Z'),
            return_due_at: new Date('2027-03-04T10:00:00Z'),
            notes: 'Child seat',
            number: 'RNT-0001',
            customer: { name: 'Ada Lee' },
            charges: [{ amount: 100 }],
            estimated_total: 100,
        });
        const json = rental.serialize();

        assert.strictEqual(json.customer_uuid, 'contact-1');
        assert.strictEqual(json.vehicle_uuid, 'vehicle-1');
        assert.strictEqual(json.notes, 'Child seat');
        for (const key of ['number', 'status', 'customer', 'charges', 'estimated_total', 'created_at']) {
            assert.notOk(key in json, `no ${key}`);
        }
    });

    test('a rental sends its deposit only once someone changed it', function (assert) {
        this.store.push({ data: { id: 'r1', type: 'rental', attributes: { deposit_amount: 50000, notes: null } } });
        const rental = this.store.peekRecord('rental', 'r1');

        assert.notOk('deposit_amount' in rental.serialize(), 'the plan deposit is not sent back');

        rental.deposit_amount = 20000;
        assert.strictEqual(rental.serialize().deposit_amount, 20000);
    });

    test('a renter profile never keeps the identity number it gets back, and sends a new one only when typed', function (assert) {
        const serializer = this.store.serializerFor('rental-renter-profile');
        const normalized = serializer.normalize(this.store.modelFor('rental-renter-profile'), { uuid: 'p1', id_number: 'S1234567A', id_number_masked: '•••567A' });
        assert.strictEqual(normalized.data.attributes.id_number, null);

        const profile = this.store.createRecord('rental-renter-profile', { contact_uuid: 'c1', licence_number: 'L1', id_number: '', contact: { name: 'Ada' }, documents_count: 2 });
        let json = profile.serialize();
        assert.notOk('id_number' in json);
        assert.notOk('contact' in json);
        assert.notOk('documents_count' in json);
        assert.strictEqual(json.licence_number, 'L1');

        profile.id_number = 'X99';
        json = profile.serialize();
        assert.strictEqual(json.id_number, 'X99');
    });
});
