import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupIntl } from 'ember-intl/test-support';
import Service from '@ember/service';
import HandoverHistory, { findPhoto } from '@fleetbase/rentals-engine/components/rental/handover-history';
import PhotoStrip from '@fleetbase/rentals-engine/components/rental/photo-strip';
import RentalsNumber from '@fleetbase/rentals-engine/helpers/rentals-number';
import RentalsFuel from '@fleetbase/rentals-engine/helpers/rentals-fuel';

const PNG = 'data:image/png;base64,iVBORw0KGgo=';

const RECORD = {
    agreement: { uuid: 'a1', name: 'Rental agreement RN-00001.pdf', size: 20480, url: 'https://files.test/a1' },
    handovers: [
        {
            uuid: 'h1',
            kind: 'check_out',
            performed_at: '2027-03-01T09:00:00Z',
            performed_by: 'Grace Hopper',
            odometer: 12000,
            fuel_eighths: 8,
            checklist: { 'Spare tyre': true, Jack: false },
            notes: 'Child seat fitted.',
            signer_name: 'Ada Lovelace',
            signatures: { customer: PNG, staff: PNG },
            photos: [{ uuid: 'p1', name: 'front.jpg', url: PNG }],
            damages: [{ uuid: 'd1', area: 'Rear bumper', description: 'Scuff', severity: 'minor', chargeable: false, photos: [{ uuid: 'p2', name: 'bumper.jpg', url: PNG }] }],
        },
        {
            uuid: 'h2',
            kind: 'check_in',
            performed_at: '2027-03-04T09:00:00Z',
            performed_by: null,
            odometer: 12700,
            fuel_eighths: 6,
            checklist: {},
            signatures: { customer: null, staff: null },
            photos: [],
            damages: [{ uuid: 'd2', area: 'Windscreen', severity: 'major', chargeable: true, estimated_cost: 12000, photos: [] }],
        },
    ],
};

class FetchStub extends Service {
    gets = 0;
    get() {
        this.gets++;
        return Promise.resolve(RECORD);
    }
}

module('Integration | Component | rental/handover-history', function (hooks) {
    setupRenderingTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        this.owner.register('component:rental/handover-history', HandoverHistory);
        this.owner.register('component:rental/photo-strip', PhotoStrip);
        this.owner.register('helper:rentals-number', RentalsNumber);
        this.owner.register('helper:rentals-fuel', RentalsFuel);
        this.owner.register('service:fetch', FetchStub);
        this.rental = { id: 'r1', currency: 'USD', distance_unit: 'km' };
    });

    test('the agreement and both handovers are shown, with their checklist, damage and signatures', async function (assert) {
        await render(hbs`<Rental::HandoverHistory @rental={{this.rental}} />`);

        assert.dom('[data-test-agreement]').includesText('Rental agreement RN-00001.pdf · 20 KB');
        assert.dom('[data-test-handover-record]').exists({ count: 2 });
        assert.dom('[data-test-handover-record="check_out"]').includesText('Check-out');
        assert.dom('[data-test-handover-record="check_out"]').includesText('by Grace Hopper');
        assert.dom('[data-test-handover-record="check_out"]').includesText(`${(12000).toLocaleString()} km`);
        assert.dom('[data-test-handover-record="check_out"] .is-present').includesText('Spare tyre');
        assert.dom('[data-test-handover-record="check_out"] .is-missing').includesText('Jack');
        assert.dom('[data-test-handover-record="check_out"]').includesText('Damage at pick-up');
        assert.dom('[data-test-handover-record="check_out"]').includesText('Signed by Ada Lovelace');
        assert.dom('[data-test-handover-record="check_out"] [data-test-photo]').exists({ count: 2 });
        assert.dom('[data-test-handover-record="check_in"]').includesText('Damage found on return');
        assert.dom('[data-test-handover-record="check_in"]').includesText('charged $120.00');
        assert.dom('[data-test-handover-record="check_in"]').includesText('6/8');
        assert.dom('[data-test-handover-record="check_in"] .rentals-signatures').doesNotExist();
    });

    test('opening a file uses a fresh link once the loaded ones are old', async function (assert) {
        const opened = [];
        const originalOpen = window.open;
        window.open = () => ({
            close() {},
            location: {
                set href(url) {
                    opened.push(url);
                },
            },
        });

        try {
            await render(hbs`<Rental::HandoverHistory @rental={{this.rental}} />`);
            const fetch = this.owner.lookup('service:fetch');

            await click('[data-test-agreement-open]');
            assert.deepEqual(opened, ['https://files.test/a1']);
            assert.strictEqual(fetch.gets, 1, 'fresh links are reused');

            await click('[data-test-handover-record="check_out"] [data-test-photo="p1"] [data-test-photo-open]');
            assert.strictEqual(opened[1], PNG);
        } finally {
            window.open = originalOpen;
        }
    });

    test('a photo is found on a handover or on one of its damages', function (assert) {
        assert.strictEqual(findPhoto(RECORD, 'p2').name, 'bumper.jpg');
        assert.strictEqual(findPhoto(RECORD, 'p1').name, 'front.jpg');
        assert.strictEqual(findPhoto(RECORD, 'nope'), null);
        assert.strictEqual(findPhoto(null, 'p1'), null);
    });
});
