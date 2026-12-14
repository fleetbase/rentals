import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import RateCell from '@fleetbase/rentals-engine/components/rental/rate-cell';

module('Integration | Component | rental/rate-cell', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('component:rental/rate-cell', RateCell);
        this.column = {};
    });

    test('a rate that is not offered shows a dash, zero shows an amount', async function (assert) {
        this.row = { currency: 'USD' };
        this.value = null;
        await render(hbs`<Rental::RateCell @value={{this.value}} @row={{this.row}} @column={{this.column}} />`);
        assert.dom(this.element).hasText('—');

        this.set('value', 0);
        assert.dom(this.element).doesNotIncludeText('—');
        assert.dom(this.element).includesText('0');

        this.set('value', 4500);
        assert.dom(this.element).includesText('45');
    });
});
