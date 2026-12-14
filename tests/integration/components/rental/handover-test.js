import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, fillIn, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupIntl } from 'ember-intl/test-support';
import Service from '@ember/service';
import HandoverDraft from '@fleetbase/rentals-engine/utils/handover-draft';
import Handover, { fuelLabel } from '@fleetbase/rentals-engine/components/rental/handover';
import PhotoStrip from '@fleetbase/rentals-engine/components/rental/photo-strip';
import PriceSummary from '@fleetbase/rentals-engine/components/rental/price-summary';
import RentalsNumber from '@fleetbase/rentals-engine/helpers/rentals-number';
import RentalsFuel from '@fleetbase/rentals-engine/helpers/rentals-fuel';

class FetchStub extends Service {
    calls = [];
    answer = { lines: [], subtotal: 0, tax: 0, currency: 'USD' };

    post(path, body) {
        this.calls.push(['post', path, body]);
        return Promise.resolve(this.answer);
    }

    delete(path) {
        this.calls.push(['delete', path]);
        return Promise.resolve({ deleted: true });
    }
}

const rental = (overrides = {}) => ({
    id: 'r1',
    reference: 'RN-00001',
    distance_unit: 'km',
    renter: { name: 'Ada Lovelace', licence_number: 'S1234567', licence_expires_at: '2030-01-01' },
    licence_warning: false,
    ...overrides,
});

module('Integration | Component | rental/handover', function (hooks) {
    setupRenderingTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        this.owner.register('component:rental/handover', Handover);
        this.owner.register('component:rental/photo-strip', PhotoStrip);
        this.owner.register('component:rental/price-summary', PriceSummary);
        this.owner.register('helper:rentals-number', RentalsNumber);
        this.owner.register('helper:rentals-fuel', RentalsFuel);
        this.owner.register('service:fetch', FetchStub);
        this.fetch = this.owner.lookup('service:fetch');
        this.submitted = 0;
        this.submit = () => this.submitted++;
        this.noop = () => {};
    });

    test('a check-out lists what is missing and is sent once it is all there', async function (assert) {
        this.draft = new HandoverDraft('check-out', { checklistItems: ['Spare tyre'], signerName: 'Ada Lovelace' });
        this.rental = rental();
        this.settings = { agreement_terms: 'No smoking.' };
        this.known = [{ uuid: 'd1', area: 'Rear bumper', description: 'Scuff', severity: 'minor' }];

        await render(
            hbs`<Rental::Handover @draft={{this.draft}} @rental={{this.rental}} @settings={{this.settings}} @knownDamage={{this.known}} @lastOdometer={{11800}} @currency="USD" @onSubmit={{this.submit}} @onCancel={{this.noop}} />`
        );

        assert.dom('[data-test-handover-renter]').hasText('Ada Lovelace');
        assert.dom('[data-test-handover-known-damage]').includesText('Rear bumper');
        assert.dom('[data-test-handover-terms]').includesText('No smoking.');
        assert.dom('[data-test-handover-odometer]').hasAttribute('placeholder', (11800).toLocaleString());
        assert.dom('[data-test-missing-item]').exists({ count: 5 });
        assert.dom('[data-test-handover-submit]').isDisabled();
        assert.dom('[data-test-handover-charges]').doesNotExist('no charges at check-out');

        await fillIn('[data-test-handover-odometer]', '12,000 km');
        assert.strictEqual(this.draft.odometer, 12000, 'only the digits are kept');
        await click('[data-test-fuel="6"]');
        assert.strictEqual(this.draft.fuel_eighths, 6);
        assert.dom('[data-test-fuel="6"]').hasAttribute('aria-checked', 'true');
        await click('[data-test-handover-licence-checked] input');
        await click('[data-test-handover-checklist] input');
        assert.false(this.draft.checklist['Spare tyre']);

        this.draft.customer_signature = 'data:image/png;base64,AAA';
        this.draft.staff_signature = 'data:image/png;base64,BBB';
        await settled();

        assert.dom('[data-test-handover-missing]').doesNotExist();
        await click('[data-test-handover-submit]');
        assert.strictEqual(this.submitted, 1);
        assert.deepEqual(this.fetch.calls, [], 'a check-out asks for no preview');
    });

    test('without a renter the check-out says so and offers to choose one', async function (assert) {
        this.draft = new HandoverDraft('check-out', { hasRenter: false });
        this.rental = rental({ renter: null });
        this.edited = false;
        this.edit = () => (this.edited = true);

        await render(hbs`<Rental::Handover @draft={{this.draft}} @rental={{this.rental}} @onEditRental={{this.edit}} @onSubmit={{this.submit}} @onCancel={{this.noop}} />`);

        assert.dom('[data-test-handover-no-renter]').exists();
        assert.dom('[data-test-handover-missing]').includesText('Choose the renter');
        await click('[data-test-handover-edit-rental]');
        assert.true(this.edited);
    });

    test('a check-in shows the check-out readings and the charges the return adds', async function (assert) {
        this.fetch.answer = {
            lines: [{ type: 'excess_distance', description: '50 km over the allowance', quantity: 50, unit_price: 40, amount: 2000 }],
            subtotal: 2000,
            tax: 200,
            currency: 'USD',
        };
        this.draft = new HandoverDraft('check-in', { minOdometer: 12000 });
        this.rental = rental();
        this.checkOut = { odometer: 12000, fuel_eighths: 8 };

        await render(hbs`<Rental::Handover @draft={{this.draft}} @rental={{this.rental}} @checkOut={{this.checkOut}} @currency="USD" @onSubmit={{this.submit}} @onCancel={{this.noop}} />`);

        assert.dom('[data-test-handover-out-readings]').hasText(`At check-out: ${(12000).toLocaleString()} km, fuel Full.`);
        assert.dom('[data-test-handover-charges]').includesText('Enter the odometer reading and fuel level');
        assert.dom('[data-test-handover-renter]').doesNotExist();

        await fillIn('[data-test-handover-odometer]', '11000');
        assert.dom('[data-test-handover-odometer]').hasAttribute('aria-invalid', 'true');
        assert.dom('[data-test-handover-missing]').includesText('cannot read less than at check-out');

        await fillIn('[data-test-handover-odometer]', '12050');
        await click('[data-test-fuel="8"]');

        assert.deepEqual(this.fetch.calls.at(-1), ['post', 'rentals/r1/check-in/preview', { odometer: 12050, fuel_eighths: 8, damages: [] }]);
        assert.dom('[data-test-handover-charges]').includesText('50 km over the allowance');
        assert.dom('[data-test-price-total]').hasText('$22.00');
        assert.dom('[data-test-handover-submit]').isNotDisabled();
    });

    test('damage rows are added, filled and removed, with their photos deleted', async function (assert) {
        this.draft = new HandoverDraft('check-in');
        this.rental = rental();

        await render(hbs`<Rental::Handover @draft={{this.draft}} @rental={{this.rental}} @currency="USD" @onSubmit={{this.submit}} @onCancel={{this.noop}} />`);

        await click('[data-test-damage-add]');
        assert.dom('[data-test-damage-row]').exists({ count: 1 });
        assert.dom('[data-test-damage-cost]').exists('a cost at check-in');
        assert.dom('[data-test-damage-chargeable]').isDisabled('nothing to charge without a cost');

        await fillIn('[data-test-damage-description]', 'Chip');
        assert.dom('[data-test-handover-missing]').includesText('Say where each damage is');
        await fillIn('[data-test-damage-area]', 'Windscreen');
        assert.strictEqual(this.draft.damages[0].area, 'Windscreen');

        this.draft.damages[0].photos = [{ uuid: 'p1', name: 'chip.jpg', url: 'data:image/png;base64,AAA' }];
        this.draft.photos = [{ uuid: 'p2', name: 'front.jpg', url: 'data:image/png;base64,AAA' }];
        await settled();
        assert.dom('[data-test-photo]').exists({ count: 2 });

        await click('[data-test-photo="p2"] [data-test-photo-remove]');
        assert.deepEqual(this.draft.photos, []);
        await click('[data-test-damage-remove]');
        assert.deepEqual(this.draft.damages, []);
        assert.deepEqual(
            this.fetch.calls.filter(([method]) => method === 'delete').map(([, path]) => path),
            ['rentals/r1/photos/p2', 'rentals/r1/photos/p1']
        );
    });

    test('fuel reads as people say it', function (assert) {
        const intl = this.owner.lookup('service:intl');

        assert.strictEqual(fuelLabel(intl, 0), 'Empty');
        assert.strictEqual(fuelLabel(intl, 0, true), 'E');
        assert.strictEqual(fuelLabel(intl, 8), 'Full');
        assert.strictEqual(fuelLabel(intl, 8, true), 'F');
        assert.strictEqual(fuelLabel(intl, 3), '3/8');
        assert.strictEqual(fuelLabel(intl, null), '—');
    });
});
