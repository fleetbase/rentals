import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import { setupIntl } from 'ember-intl/test-support';
import Service from '@ember/service';
import CheckOutController from '@fleetbase/rentals-engine/controllers/rentals/index/check-out';
import CheckInController from '@fleetbase/rentals-engine/controllers/rentals/index/check-in';

class FetchStub extends Service {
    calls = [];
    fail = null;
    post(...args) {
        this.calls.push(['post', ...args]);
        return this.fail ? Promise.reject(this.fail) : Promise.resolve({});
    }
    delete(path) {
        this.calls.push(['delete', path]);
        return Promise.resolve({});
    }
}

class NotificationsStub extends Service {
    messages = [];
    success(text) {
        this.messages.push(['success', text]);
    }
    serverError(error) {
        this.messages.push(['error', error.message]);
    }
}

class RouterStub extends Service {
    calls = [];
    get currentRouteName() {
        return 'console.rentals.rentals.index.check-out';
    }
    transitionTo(...args) {
        this.calls.push(args);
        return Promise.resolve();
    }
    refresh() {
        return Promise.resolve();
    }
}

class ActionsStub extends Service {
    calls = [];
    transition = {
        view: (rental) => this.calls.push(['view', rental.id]),
        edit: (rental) => this.calls.push(['edit', rental.id]),
    };
}

const RENTAL = { id: 'r1', reference: 'RN-00001', currency: 'EUR', renter: { name: 'Ada' }, renterName: 'Ada', customerName: 'Acme', licence_warning: false };

module('Unit | Controller | check-out and check-in', function (hooks) {
    setupTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        this.owner.register('controller:test-check-out', CheckOutController);
        this.owner.register('controller:test-check-in', CheckInController);
        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:notifications', NotificationsStub);
        this.owner.register('service:host-router', RouterStub);
        this.owner.register('service:rental-actions', ActionsStub);
        this.owner.register('service:current-user', class extends Service {});
        this.fetch = this.owner.lookup('service:fetch');
        this.notifications = this.owner.lookup('service:notifications');
        this.actions = this.owner.lookup('service:rental-actions');
    });

    test('a check-out starts from the settings and the renter, and is sent as one request', async function (assert) {
        const controller = this.owner.lookup('controller:test-check-out');
        controller.model = { rental: RENTAL };
        controller.start({ rental: RENTAL, settings: { checklist_items: ['Jack'] }, record: { vehicle: { odometer: '900.4' } } });

        assert.strictEqual(controller.title, 'Check out — RN-00001');
        assert.strictEqual(controller.currency, 'EUR');
        assert.strictEqual(controller.lastOdometer, 900);
        assert.deepEqual(controller.draft.checklist, { Jack: true });
        assert.strictEqual(controller.draft.signer_name, 'Ada');
        assert.strictEqual(controller.draft.minOdometer, null);
        assert.deepEqual(
            controller.actionButtons.map((button) => [button.text, button.permission, button.disabled]),
            [['Complete check-out', 'rentals check-out rental', true]]
        );

        await controller.submit.perform();
        assert.deepEqual(this.fetch.calls, [], 'nothing is sent while things are missing');

        Object.assign(controller.draft, { odometer: 1000, fuel_eighths: 8, licence_checked: true, customer_signature: 'a', staff_signature: 'b' });
        await controller.submit.perform();

        const [method, path, body, options] = this.fetch.calls[0];
        assert.deepEqual([method, path, options.namespace, options.normalizeModelType], ['post', 'rentals/r1/check-out', 'rentals/int/v1', 'rental']);
        assert.strictEqual(body.odometer, 1000);
        assert.deepEqual(this.notifications.messages, [['success', 'RN-00001 checked out. The vehicle is on rent.']]);
        assert.deepEqual(this.actions.calls, [['view', 'r1']]);
        assert.strictEqual(controller.draft, null);
    });

    test('a refused check-out keeps the form and shows why', async function (assert) {
        const controller = this.owner.lookup('controller:test-check-out');
        controller.model = { rental: RENTAL };
        controller.start({ rental: RENTAL, settings: {}, record: {} });
        Object.assign(controller.draft, { odometer: 1000, fuel_eighths: 8, licence_checked: true, customer_signature: 'a', staff_signature: 'b' });
        this.fetch.fail = new Error('Check the renter.');

        await controller.submit.perform();

        assert.deepEqual(this.notifications.messages, [['error', 'Check the renter.']]);
        assert.notStrictEqual(controller.draft, null);
        assert.deepEqual(this.actions.calls, []);
    });

    test('leaving deletes the photos taken; a check-in compares with the check-out', function (assert) {
        const controller = this.owner.lookup('controller:test-check-in');
        controller.model = { rental: RENTAL };
        controller.start({ rental: RENTAL, settings: {}, record: { handovers: [{ kind: 'check_out', odometer: 12000 }] } });

        assert.strictEqual(controller.title, 'Check in — RN-00001');
        assert.strictEqual(controller.actionButtons[0].text, 'Complete check-in');
        assert.strictEqual(controller.draft.minOdometer, 12000);
        assert.strictEqual(controller.checkOut.odometer, 12000);

        controller.draft.photos = [{ uuid: 'p1' }];
        controller.draft.addDamage().photos = [{ uuid: 'p2' }];
        controller.cancel();

        assert.deepEqual(this.fetch.calls, [
            ['delete', 'rentals/r1/photos/p1'],
            ['delete', 'rentals/r1/photos/p2'],
        ]);
        assert.strictEqual(controller.draft, null);
        assert.deepEqual(this.actions.calls, [['view', 'r1']]);

        controller.start({ rental: RENTAL, settings: {}, record: {} });
        controller.editRental();
        assert.deepEqual(this.actions.calls.at(-1), ['edit', 'r1']);
    });
});
