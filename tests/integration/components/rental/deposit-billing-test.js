import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, fillIn } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupIntl } from 'ember-intl/test-support';
import Service from '@ember/service';
import Deposit, { today } from '@fleetbase/rentals-engine/components/rental/deposit';
import Billing from '@fleetbase/rentals-engine/components/rental/billing';

class FetchStub extends Service {
    calls = [];
    capabilities = { ledger: true };
    get(path) {
        this.calls.push(['get', path]);
        if (path === 'capabilities') {
            return Promise.resolve(this.capabilities);
        }
        return Promise.resolve({ url: 'https://files.test/statement.pdf', filename: 'statement-RN-00001.pdf' });
    }
    post(...args) {
        this.calls.push(['post', ...args]);
        return Promise.resolve({});
    }
}

class AbilitiesStub extends Service {
    can() {
        return true;
    }
}

class NotificationsStub extends Service {
    messages = [];
    success(text) {
        this.messages.push(['success', text]);
    }
    warning(text) {
        this.messages.push(['warning', text]);
    }
    serverError(error) {
        this.messages.push(['error', error.message]);
    }
}

class ModalsStub extends Service {
    bodies = [];
    confirm(options) {
        this.bodies.push(options.body);
        return options.confirm({ startLoading() {}, stopLoading() {}, done() {} });
    }
}

class HostRouterStub extends Service {
    calls = [];
    transitionTo(...args) {
        this.calls.push(args);
    }
}

module('Integration | Component | rental/deposit and rental/billing', function (hooks) {
    setupRenderingTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        this.owner.register('component:rental/deposit', Deposit);
        this.owner.register('component:rental/billing', Billing);
        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:abilities', AbilitiesStub);
        this.owner.register('service:notifications', NotificationsStub);
        this.owner.register('service:modals-manager', ModalsStub);
        this.owner.register('service:host-router', HostRouterStub);
        this.fetch = this.owner.lookup('service:fetch');
    });

    test('a deposit due is recorded as received with how it was paid', async function (assert) {
        this.rental = { id: 'r1', status: 'reserved', currency: 'USD', deposit_amount: 20000, deposit_status: 'due' };
        await render(hbs`<Rental::Deposit @rental={{this.rental}} />`);

        assert.dom('[data-test-deposit-amount]').hasText('$200.00');
        assert.dom('[data-test-deposit-state]').hasText('Not received');
        assert.dom('[data-test-deposit-refund]').doesNotExist();

        await click('[data-test-deposit-receive]');
        assert.dom('[data-test-deposit-date]').hasValue(today());
        assert.dom('[data-test-deposit-date]').hasAttribute('max', today(), 'a future day cannot be picked');
        const lastWeek = new Date();
        lastWeek.setDate(lastWeek.getDate() - 7);
        await fillIn('[data-test-deposit-date]', today(lastWeek));
        await click('[data-test-deposit-save]');

        assert.deepEqual(this.owner.lookup('service:notifications').messages, [['success', 'Deposit recorded as received.']]);
        const [method, path, body] = this.fetch.calls[0];
        assert.strictEqual(method, 'post');
        assert.strictEqual(path, 'rentals/r1/deposit/receive');
        assert.strictEqual(body.method, 'cash');
        assert.strictEqual(new Date(body.received_at).getDate(), lastWeek.getDate(), 'the chosen day is kept');
        assert.dom('[data-test-deposit-form]').doesNotExist();
    });

    test('a held deposit shows when it is due back and is refunded after a confirmation', async function (assert) {
        this.rental = {
            id: 'r1',
            status: 'returned',
            currency: 'USD',
            customerName: 'Ada Lovelace',
            deposit_amount: 20000,
            deposit_status: 'held',
            deposit_method: 'card',
            deposit_received_at: '2027-03-01T12:00:00Z',
            deposit_held: 20000,
            deposit_refund_due_at: '2000-01-08T12:00:00Z',
        };
        await render(hbs`<Rental::Deposit @rental={{this.rental}} />`);

        assert.dom('[data-test-deposit-received]').includesText('Card');
        assert.dom('[data-test-deposit-refund-due]').includesText('Refund overdue since');
        assert.dom('[data-test-deposit-receive]').doesNotExist();

        await click('[data-test-deposit-refund]');
        assert.deepEqual(this.fetch.calls[0].slice(0, 2), ['post', 'rentals/r1/deposit/refund']);
        assert.true(this.owner.lookup('service:modals-manager').bodies[0].includes('$200.00 went back to Ada Lovelace'));
    });

    test('no deposit says so', async function (assert) {
        this.rental = { id: 'r1', status: 'reserved', currency: 'USD', deposit_amount: 0 };
        await render(hbs`<Rental::Deposit @rental={{this.rental}} />`);
        assert.dom('[data-test-deposit-none]').exists();
    });

    test('Ledger invoices show their status and balance, and open in Ledger', async function (assert) {
        this.rental = {
            id: 'r1',
            status: 'closed',
            currency: 'USD',
            invoices: [{ uuid: 'i1', number: 'INV-00007', status: 'partial', currency: 'USD', total: 19000, balance: 4000 }],
            unbilled_total: 0,
        };
        await render(hbs`<Rental::Billing @rental={{this.rental}} />`);

        assert.dom('[data-test-invoice="INV-00007"] [data-test-invoice-status]').hasText('Part paid');
        assert.dom('[data-test-invoice-balance]').hasText('$40.00 to pay');
        assert.dom('[data-test-billing-awaiting]').includesText('$40.00 still to be paid');
        assert.dom('[data-test-invoice-now]').doesNotExist();

        await click('[data-test-invoice-open]');
        assert.deepEqual(this.owner.lookup('service:host-router').calls[0], ['console.ledger.billing.invoices.index.details', 'i1']);

        this.set('rental', { ...this.rental, paid_at: '2027-03-09T10:00:00Z', invoices: [{ ...this.rental.invoices[0], status: 'paid', balance: 0 }] });
        assert.dom('[data-test-billing-paid]').includesText('Paid in full');
        assert.dom('[data-test-billing-awaiting]').doesNotExist();
    });

    test('charges so far are invoiced before the close', async function (assert) {
        this.rental = { id: 'r1', status: 'active', currency: 'USD', invoices: [], unbilled_total: 15000 };
        await render(hbs`<Rental::Billing @rental={{this.rental}} />`);

        assert.dom('[data-test-billing-empty]').includesText('raised in Ledger when the rental closes');
        await click('[data-test-invoice-now]');
        assert.deepEqual(this.fetch.calls.at(-1).slice(0, 2), ['post', 'rentals/r1/invoice']);
    });

    test('without Ledger a closed rental links its statement', async function (assert) {
        this.fetch.capabilities = { ledger: false };
        this.rental = { id: 'r1', status: 'closed', currency: 'USD', invoices: [], billing: 'statement', statement_file_uuid: 'f1', unbilled_total: 0 };
        const opened = [];
        const open = window.open;
        window.open = (url) => opened.push(url);
        try {
            await render(hbs`<Rental::Billing @rental={{this.rental}} />`);

            assert.dom('[data-test-billing-statement]').includesText('statement of charges');
            await click('[data-test-statement-open]');
            assert.deepEqual(opened, ['https://files.test/statement.pdf']);
        } finally {
            window.open = open;
        }
    });
});
