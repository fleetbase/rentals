import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import SettingsController, { SETTING_KEYS } from '@fleetbase/rentals-engine/controllers/settings';

module('Unit | Controller | settings', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('controller:rentals-settings', SettingsController);
        this.controller = this.owner.lookup('controller:rentals-settings');
    });

    test('load copies the known settings and the payload sends them all back', function (assert) {
        const checklist = ['Spare tyre'];
        this.controller.load({ number_prefix: 'R-', grace_minutes: 15, checklist_items: checklist, stray: true });

        assert.strictEqual(this.controller.number_prefix, 'R-');
        assert.strictEqual(this.controller.grace_minutes, 15);
        assert.notStrictEqual(this.controller.checklist_items, checklist, 'the checklist is copied');
        assert.deepEqual(Object.keys(this.controller.payload), SETTING_KEYS);
        assert.notOk('stray' in this.controller.payload);
    });

    test('an empty number field means zero', function (assert) {
        this.controller.setNumber('turnaround_buffer_minutes', { target: { value: '' } });
        assert.strictEqual(this.controller.turnaround_buffer_minutes, 0);

        this.controller.setNumber('turnaround_buffer_minutes', { target: { value: '45' } });
        assert.strictEqual(this.controller.turnaround_buffer_minutes, 45);

        this.controller.setValue('distance_unit', 'mi');
        assert.strictEqual(this.controller.distance_unit, 'mi');
    });

    test('an empty default currency shows the placeholder, a set one shows that currency', function (assert) {
        this.controller.default_currency = null;
        assert.strictEqual(this.controller.defaultCurrencyData, null);

        this.controller.default_currency = '';
        assert.strictEqual(this.controller.defaultCurrencyData, null, 'an empty code is not the whole currency list');

        this.controller.default_currency = 'ZZZ';
        assert.strictEqual(this.controller.defaultCurrencyData, null, 'an unknown code shows the placeholder');

        this.controller.default_currency = 'SGD';
        assert.strictEqual(this.controller.defaultCurrencyData.code, 'SGD');

        this.controller.setDefaultCurrency({ code: 'EUR' });
        assert.strictEqual(this.controller.default_currency, 'EUR');

        this.controller.setDefaultCurrency(null);
        assert.strictEqual(this.controller.default_currency, null, 'clearing goes back to the organisation currency');
    });

    test('quick-add charges load as rows and are sent back without the empty ones', function (assert) {
        this.controller.load({ charge_presets: [{ type: 'extra', description: 'Child seat', unit_price: 1500, tax_rate: null }] });
        const [row] = this.controller.charge_presets;
        assert.strictEqual(row.startingPrice, 1500);
        assert.strictEqual(row.tax_rate, '');

        this.controller.addPreset();
        this.controller.setPresetType(this.controller.charge_presets[1], 'cleaning');
        assert.deepEqual(this.controller.payload.charge_presets, [{ type: 'extra', description: 'Child seat', unit_price: 1500, tax_rate: null }], 'a row without a description is left out');

        const added = this.controller.charge_presets[1];
        this.controller.setPresetField(added, 'description', { target: { value: ' Valet ' } });
        this.controller.setPresetPrice(added, 3000);
        this.controller.setPresetField(added, 'tax_rate', { target: { value: '20' } });
        assert.deepEqual(this.controller.payload.charge_presets[1], { type: 'cleaning', description: 'Valet', unit_price: 3000, tax_rate: 20 });

        this.controller.removePreset(row);
        assert.strictEqual(this.controller.charge_presets.length, 1);
    });
});
