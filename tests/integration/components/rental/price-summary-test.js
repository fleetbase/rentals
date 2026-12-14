import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { setupIntl } from 'ember-intl/test-support';
import { render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';

module('Integration | Component | rental/price-summary', function (hooks) {
    setupRenderingTest(hooks);
    setupIntl(hooks, 'en-us');

    test('lines, totals and the deposit are listed', async function (assert) {
        this.lines = [
            { description: 'Daily rate', quantity: 3, unit_price: 5000, amount: 15000 },
            { description: 'Delivery', amount: 2000 },
        ];
        await render(hbs`<Rental::PriceSummary @lines={{this.lines}} @subtotal={{17000}} @tax={{1530}} @total={{18530}} @deposit={{50000}} @currency="USD" />`);

        assert.dom('[data-test-price-line]').exists({ count: 2 });
        assert.dom('[data-test-price-line]').includesText('Daily rate');
        assert.dom('[data-test-price-line]').includesText('3 ×');
        assert.dom('[data-test-price-total]').includesText('185.30');
        assert.dom('[data-test-price-deposit]').includesText('500');
    });

    test('without lines it says why, and a failure is shown as a warning', async function (assert) {
        this.none = [];
        await render(hbs`<Rental::PriceSummary @lines={{this.none}} @emptyText="Choose a vehicle to see the price." />`);
        assert.dom('[data-test-price-empty]').hasText('Choose a vehicle to see the price.');
        assert.dom('[data-test-price-deposit]').doesNotExist();

        await render(hbs`<Rental::PriceSummary @lines={{this.none}} />`);
        assert.dom('[data-test-price-empty]').hasText('No price yet.');

        await render(hbs`<Rental::PriceSummary @error="The price could not be worked out." />`);
        assert.dom('[data-test-price-error]').hasText('The price could not be worked out.');
        assert.dom('[data-test-price-error]').hasAttribute('role', 'alert');
    });
});
