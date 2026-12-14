import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, fillIn, triggerEvent, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupIntl } from 'ember-intl/test-support';
import RentalRatePlanModel from '@fleetbase/rentals-engine/models/rental-rate-plan';
import RatePlanForm from '@fleetbase/rentals-engine/components/rental/rate-plan-form';

module('Integration | Component | rental/rate-plan-form', function (hooks) {
    setupRenderingTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        this.owner.register('model:rental-rate-plan', RentalRatePlanModel);
        this.owner.register('component:rental/rate-plan-form', RatePlanForm);
        this.plan = this.owner.lookup('service:store').createRecord('rental-rate-plan', { name: 'Economy', currency: 'USD', daily_rate: 4500 });
    });

    test('only the offered rates get an amount field', async function (assert) {
        await render(hbs`<Rental::RatePlanForm @resource={{this.plan}} />`);

        assert.dom('[data-test-rate="daily_rate"] .ui-money-input').exists();
        assert.dom('[data-test-rate="hourly_rate"] .ui-money-input').doesNotExist();
        assert.dom('[data-test-no-price]').doesNotExist();
    });

    test('an amount field keeps its element and its text while the record changes under it', async function (assert) {
        await render(hbs`<Rental::RatePlanForm @resource={{this.plan}} />`);
        const field = this.element.querySelector('[data-test-rate="daily_rate"] input');
        const shown = field.value;

        // What the field's own onChange does while someone types: the stored cents change.
        this.plan.daily_rate = 9900;
        await settled();

        const after = this.element.querySelector('[data-test-rate="daily_rate"] input');
        assert.strictEqual(after, field, 'the row is not rebuilt, so typing keeps focus');
        assert.strictEqual(after.value, shown, 'the stored cents are not written back into the formatted field');
    });

    test('switching a rate off clears it, and a plan with none shows a warning', async function (assert) {
        await render(hbs`<Rental::RatePlanForm @resource={{this.plan}} />`);

        await click('[data-test-rate="daily_rate"] [role="checkbox"]');
        assert.strictEqual(this.plan.daily_rate, null);
        assert.dom('[data-test-no-price]').exists();

        await click('[data-test-rate="weekly_rate"] [role="checkbox"]');
        assert.strictEqual(this.plan.weekly_rate, 0, 'switched on at zero until an amount is typed');
        assert.dom('[data-test-no-price]').doesNotExist();
    });

    test('number fields write numbers, and empty means not set', async function (assert) {
        await render(hbs`<Rental::RatePlanForm @resource={{this.plan}} />`);

        await fillIn('[data-test-field="included_distance_per_day"]', '200');
        await triggerEvent('[data-test-field="included_distance_per_day"]', 'change');
        assert.strictEqual(this.plan.included_distance_per_day, 200);

        await fillIn('[data-test-field="included_distance_per_day"]', '');
        await triggerEvent('[data-test-field="included_distance_per_day"]', 'change');
        assert.strictEqual(this.plan.included_distance_per_day, null);

        await fillIn('[data-test-field="name"]', 'Economy plus');
        assert.strictEqual(this.plan.name, 'Economy plus');
    });
});
