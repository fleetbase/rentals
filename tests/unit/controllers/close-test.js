import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import { setupIntl } from 'ember-intl/test-support';
import Service from '@ember/service';
import CloseController from '@fleetbase/rentals-engine/controllers/rentals/index/close';

class FetchStub extends Service {
    calls = [];
    fail = null;
    post(...args) {
        this.calls.push(args);
        return this.fail ? Promise.reject(this.fail) : Promise.resolve({ invoices: [{ number: 'INV-00009' }] });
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
    get currentRouteName() {
        return 'console.rentals.rentals.index.close';
    }
    transitionTo() {
        return Promise.resolve();
    }
    refresh() {
        return Promise.resolve();
    }
}

class ActionsStub extends Service {
    calls = [];
    transition = { view: (rental) => this.calls.push(['view', rental.id]) };
}

module('Unit | Controller | close', function (hooks) {
    setupTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        this.owner.register('controller:test-close', CloseController);
        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:notifications', NotificationsStub);
        this.owner.register('service:host-router', RouterStub);
        this.owner.register('service:rental-actions', ActionsStub);
        this.controller = this.owner.lookup('controller:test-close');
        this.fetch = this.owner.lookup('service:fetch');
    });

    test('a held deposit starts on paying the invoice and is sent with the close', async function (assert) {
        const rental = { id: 'r1', reference: 'RN-00001', currency: 'USD', unbilled_total: 15500, deposit_held: 20000 };
        this.controller.model = { rental };
        this.controller.start({ rental, settings: {}, ledger: true });

        assert.strictEqual(this.controller.deposit, 'apply');
        assert.true(this.controller.isReady);
        assert.strictEqual(this.controller.figures.balance, 0);
        assert.strictEqual(this.controller.submitText, 'Close and invoice');
        assert.true(this.controller.decisions.find((choice) => choice.value === 'apply').body.includes('$155.00 pays the invoice. $45.00 is left to refund.'));

        this.controller.setDeposit('refund');
        assert.strictEqual(this.controller.figures.refund, 20000);

        await this.controller.submit.perform();
        assert.deepEqual(this.fetch.calls[0].slice(0, 2), ['rentals/r1/close', { deposit: 'refund' }]);
        assert.deepEqual(this.owner.lookup('service:notifications').messages, [['success', 'RN-00001 closed. Invoice INV-00009 raised.']]);
        assert.deepEqual(this.owner.lookup('service:rental-actions').calls, [['view', 'r1']]);
    });

    test('no deposit needs no decision; without Ledger the close issues a statement', async function (assert) {
        const rental = { id: 'r1', reference: 'RN-00001', currency: 'USD', unbilled_total: 0, deposit_held: 0 };
        this.controller.model = { rental };
        this.controller.start({ rental, settings: {}, ledger: false });

        assert.strictEqual(this.controller.deposit, null);
        assert.true(this.controller.isReady);
        assert.strictEqual(this.controller.submitText, 'Close rental', 'nothing to bill');

        this.controller.model = { rental: { ...rental, unbilled_total: 500 } };
        assert.strictEqual(this.controller.submitText, 'Close and issue statement');

        await this.controller.submit.perform();
        assert.deepEqual(this.fetch.calls[0].slice(0, 2), ['rentals/r1/close', {}]);
    });

    test('a refused close keeps the panel open and shows the reason', async function (assert) {
        const rental = { id: 'r1', reference: 'RN-00001', currency: 'USD', unbilled_total: 500, deposit_held: 0 };
        this.controller.model = { rental };
        this.controller.start({ rental, settings: {}, ledger: true });
        this.fetch.fail = new Error('The invoice could not be raised.');

        await this.controller.submit.perform();
        assert.deepEqual(this.owner.lookup('service:notifications').messages, [['error', 'The invoice could not be raised.']]);
        assert.deepEqual(this.owner.lookup('service:rental-actions').calls, []);
    });
});
