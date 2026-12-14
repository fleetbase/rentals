import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import RentalAdapter, { PATHS } from '@fleetbase/rentals-engine/adapters/rental';

module('Unit | Adapter | rental', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('adapter:rental-test', RentalAdapter);
        this.adapter = this.owner.lookup('adapter:rental-test');
    });

    test('it talks to the rentals console API', function (assert) {
        assert.strictEqual(this.adapter.namespace, 'rentals/int/v1');
    });

    test('rate plans and renter profiles have short paths, everything else its pluralised name', function (assert) {
        assert.strictEqual(this.adapter.pathForType('rental-rate-plan'), 'rate-plans');
        assert.strictEqual(this.adapter.pathForType('rental-renter-profile'), 'renter-profiles');
        assert.strictEqual(this.adapter.pathForType('rental-vehicle'), 'rental-vehicles');
        assert.deepEqual(Object.keys(PATHS), ['rental-rate-plan', 'rental-renter-profile']);
    });
});
