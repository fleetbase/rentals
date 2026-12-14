import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import { setupIntl } from 'ember-intl/test-support';
import Service from '@ember/service';
import TodayController from '@fleetbase/rentals-engine/controllers/today';

class FetchStub extends Service {
    calls = [];
    answer = {};
    fail = null;
    get(path, query) {
        this.calls.push([path, query]);
        return this.fail ? Promise.reject(this.fail) : Promise.resolve(this.answer);
    }
}

class RouterStub extends Service {
    calls = [];
    transitionTo(...args) {
        this.calls.push(args);
    }
}

class AbilitiesStub extends Service {
    can(permission) {
        return permission !== 'rentals check-in rental';
    }
}

module('Unit | Controller | today', function (hooks) {
    setupTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        this.owner.register('controller:test-today', TodayController);
        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:host-router', RouterStub);
        this.owner.register('service:abilities', AbilitiesStub);
        this.controller = this.owner.lookup('controller:test-today');
        this.fetch = this.owner.lookup('service:fetch');
        this.router = this.owner.lookup('service:host-router');
    });

    test('the day is loaded from local midnight to midnight, and late pick-ups are marked', async function (assert) {
        const past = new Date(Date.now() - 60 * 60 * 1000).toISOString();
        const later = new Date(Date.now() + 60 * 60 * 1000).toISOString();
        this.fetch.answer = {
            pickups: [
                { id: 'a', pickup_at: past },
                { id: 'b', pickup_at: later },
            ],
            returns: [{ id: 'c', return_due_at: later }],
            overdue: [{ id: 'd', return_due_at: past }],
            out: 3,
            returned: 1,
        };

        await this.controller.load.perform();

        const [path, query] = this.fetch.calls[0];
        const start = new Date(query.start);
        assert.strictEqual(path, 'rentals/today');
        assert.strictEqual(start.getHours(), 0);
        const hours = (new Date(query.end) - start) / 3600000;
        assert.true(hours >= 23 && hours <= 25, 'one local day, daylight saving included');
        assert.deepEqual(
            this.controller.pickups.map((row) => [row.id, row.late]),
            [
                ['a', true],
                ['b', false],
            ]
        );
        assert.strictEqual(this.controller.returns[0].at, later);
        assert.strictEqual(this.controller.overdue[0].at, past);
        assert.true(this.controller.canCheckOut);
        assert.false(this.controller.canCheckIn);
        assert.true(this.controller.dayText.length > 0);
        assert.strictEqual(this.controller.error, null);
    });

    test('a failed load says so and keeps the screen', async function (assert) {
        this.fetch.fail = new Error('Server down');

        await this.controller.load.perform();

        assert.strictEqual(this.controller.error, 'Server down');
        assert.deepEqual(this.controller.pickups, []);
    });

    test('each row leads to the rental, its check-out or its check-in', function (assert) {
        this.controller.open({ id: 'r1' });
        this.controller.checkOut({ id: 'r2' });
        this.controller.checkIn({ id: 'r3' });
        this.controller.newRental();
        this.controller.showOnRent();
        this.controller.showReturned();

        assert.deepEqual(this.router.calls, [
            ['console.rentals.rentals.index.details', 'r1'],
            ['console.rentals.rentals.index.check-out', 'r2'],
            ['console.rentals.rentals.index.check-in', 'r3'],
            ['console.rentals.rentals.index.new'],
            ['console.rentals.rentals.index', { queryParams: { status: 'active' } }],
            ['console.rentals.rentals.index', { queryParams: { status: 'returned' } }],
        ]);
    });
});
