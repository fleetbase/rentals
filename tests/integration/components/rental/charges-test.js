import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, fillIn } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupIntl } from 'ember-intl/test-support';
import Service from '@ember/service';
import Charges from '@fleetbase/rentals-engine/components/rental/charges';
import RentalsNumber from '@fleetbase/rentals-engine/helpers/rentals-number';

class FetchStub extends Service {
    calls = [];
    post(...args) {
        this.calls.push(['post', ...args]);
        return Promise.resolve({});
    }
    put(...args) {
        this.calls.push(['put', ...args]);
        return Promise.resolve({});
    }
    delete(...args) {
        this.calls.push(['delete', ...args]);
        return Promise.resolve({});
    }
}

class AbilitiesStub extends Service {
    denied = [];
    can(ability) {
        return !this.denied.includes(ability);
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

class ModalsStub extends Service {
    confirmed = [];
    confirm(options) {
        const modal = { startLoading() {}, stopLoading() {}, done() {} };
        this.confirmed.push(options.title);
        return options.confirm(modal);
    }
}

const LINES = [
    { uuid: 'c1', type: 'base', source: 'system', description: '3 days', quantity: 3, unit_price: 5000, tax: 1500, amount: 15000, waived: false, invoiced: false, editable: false },
    { uuid: 'c2', type: 'cleaning', source: 'manual', description: 'Interior valet', quantity: 1, unit_price: 2500, tax: 0, amount: 2500, waived: false, invoiced: false, editable: true },
    { uuid: 'c3', type: 'toll', source: 'manual', description: 'Bridge toll', quantity: 1, unit_price: 400, tax: 0, amount: 400, waived: true, invoiced: false, editable: true },
];

module('Integration | Component | rental/charges', function (hooks) {
    setupRenderingTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        this.owner.register('component:rental/charges', Charges);
        this.owner.register('helper:rentals-number', RentalsNumber);
        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:abilities', AbilitiesStub);
        this.owner.register('service:notifications', NotificationsStub);
        this.owner.register('service:modals-manager', ModalsStub);
        this.fetch = this.owner.lookup('service:fetch');
        this.rental = { id: 'r1', status: 'returned', currency: 'USD', rates: { tax_rate: 10 }, charges: LINES, subtotal: 17500, tax: 1500, charges_total: 19000, unbilled_total: 19000 };
        this.presets = [{ type: 'extra', description: 'Child seat', unit_price: 1500, tax_rate: null }];
    });

    test('lines show with their amounts, a waived line is marked, and only manual lines can be changed', async function (assert) {
        await render(hbs`<Rental::Charges @rental={{this.rental}} @presets={{this.presets}} />`);

        assert.dom('[data-test-charge-uuid]').exists({ count: 3 });
        assert.dom('[data-test-charge-uuid="c1"]').includesText('Rental');
        assert.dom('[data-test-charge-uuid="c1"] [data-test-charge-edit]').doesNotExist('a system line is not edited by hand');
        assert.dom('[data-test-charge-uuid="c1"] [data-test-charge-waive]').exists('a system line can still be waived');
        assert.dom('[data-test-charge-uuid="c2"] [data-test-charge-edit]').exists();
        assert.dom('[data-test-charge-uuid="c3"] [data-test-charge-waived]').hasText('Waived');
        assert.dom('[data-test-charge-uuid="c3"] [data-test-charge-waive]').hasText('Charge again');
        assert.dom('[data-test-charges-total]').hasText('$190.00');
        assert.dom('[data-test-charge-preset="Child seat"]').includesText('$15.00');
    });

    test('a charge is added from the form, and a preset fills it in', async function (assert) {
        await render(hbs`<Rental::Charges @rental={{this.rental}} @presets={{this.presets}} />`);

        await click('[data-test-charge-add]');
        assert.dom('[data-test-charge-form]').exists();
        assert.dom('[data-test-charge-save]').isDisabled('a price is needed first');
        assert.dom('[data-test-charge-draft-amount]').hasText('Enter a price and a quantity above zero.');
        assert.dom('[data-test-charge-field="tax_rate"]').hasAttribute('placeholder', '10 (rental rate)');
        await click('[data-test-charge-cancel]');

        await click('[data-test-charge-preset="Child seat"]');
        assert.dom('[data-test-charge-field="description"]').hasValue('Child seat');
        await fillIn('[data-test-charge-field="quantity"]', '2');
        assert.dom('[data-test-charge-draft-amount]').hasText('Line total $30.00, before tax');
        await click('[data-test-charge-save]');

        const [method, path, body] = this.fetch.calls[0];
        assert.strictEqual(method, 'post');
        assert.strictEqual(path, 'rentals/r1/charges');
        assert.deepEqual(body, { type: 'extra', description: 'Child seat', quantity: 2, unit_price: 1500, tax_rate: null });
        assert.dom('[data-test-charge-form]').doesNotExist('the form closes once saved');
    });

    test('a line is changed, waived and removed', async function (assert) {
        await render(hbs`<Rental::Charges @rental={{this.rental}} />`);

        await click('[data-test-charge-uuid="c2"] [data-test-charge-edit]');
        assert.dom('[data-test-charge-field="description"]').hasValue('Interior valet');
        await fillIn('[data-test-charge-field="quantity"]', '2');
        await click('[data-test-charge-save]');
        assert.deepEqual(this.fetch.calls[0].slice(0, 2), ['put', 'rentals/r1/charges/c2']);

        await click('[data-test-charge-uuid="c3"] [data-test-charge-waive]');
        assert.deepEqual(this.fetch.calls[1].slice(0, 3), ['post', 'rentals/r1/charges/c3/waive', { waived: false }]);

        await click('[data-test-charge-uuid="c2"] [data-test-charge-remove]');
        assert.deepEqual(this.fetch.calls[2].slice(0, 2), ['delete', 'rentals/r1/charges/c2']);
        assert.deepEqual(this.owner.lookup('service:modals-manager').confirmed, ['Remove this charge?']);
    });

    test('a closed rental and missing permissions show the lines without controls', async function (assert) {
        this.owner.lookup('service:abilities').denied = ['rentals create rental-charge', 'rentals waive rental-charge'];
        await render(hbs`<Rental::Charges @rental={{this.rental}} />`);
        assert.dom('[data-test-charge-add]').doesNotExist();
        assert.dom('[data-test-charge-waive]').doesNotExist();
        assert.dom('[data-test-charge-uuid="c2"] [data-test-charge-edit]').exists();

        this.set('rental', { ...this.rental, status: 'closed' });
        assert.dom('[data-test-charge-edit]').doesNotExist();
        assert.dom('[data-test-charge-remove]').doesNotExist();
    });

    test('lines invoiced up front show what is still to invoice', async function (assert) {
        this.rental = { ...this.rental, charges: [{ ...LINES[0], invoiced: true }, LINES[1]], unbilled_total: 2500 };
        await render(hbs`<Rental::Charges @rental={{this.rental}} />`);

        assert.dom('[data-test-charge-uuid="c1"] [data-test-charge-invoiced]').exists();
        assert.dom('[data-test-charge-uuid="c1"] [data-test-charge-waive]').doesNotExist('an invoiced line is not waived');
        assert.dom('[data-test-charges-unbilled]').hasText('$25.00');
    });
});
