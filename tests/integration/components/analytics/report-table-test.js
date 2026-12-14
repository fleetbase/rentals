import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, findAll } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupIntl } from 'ember-intl/test-support';
import ReportTable, { formatCell } from '@fleetbase/rentals-engine/components/analytics/report-table';

module('Integration | Component | analytics/report-table', function (hooks) {
    setupRenderingTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        this.owner.register('component:analytics/report-table', ReportTable);
        this.opened = [];
        this.exported = [];
        this.onOpen = (uuid) => this.opened.push(uuid);
        this.onExport = (table) => this.exported.push(table.id);
    });

    test('cells follow their column type, the rental opens, and totals add up', async function (assert) {
        this.table = {
            id: 'charges',
            columns: [
                { key: 'number', type: 'text' },
                { key: 'type', type: 'charge-type' },
                { key: 'amount', type: 'money' },
                { key: 'waived', type: 'boolean' },
            ],
            rows: [
                { number: 'RN-00001', rental_uuid: 'r1', type: 'fuel', amount: 2200, currency: 'USD', waived: false },
                { number: 'RN-00002', rental_uuid: 'r2', type: 'toll', amount: 550, currency: 'USD', waived: true },
            ],
            totals: { currency: 'USD', amount: 2200 },
        };
        await render(hbs`<Analytics::ReportTable @table={{this.table}} @onOpenRental={{this.onOpen}} @onExport={{this.onExport}} />`);

        assert.dom('.rentals-report-table-title').hasText('Extra charges');
        assert.dom('[data-test-report-row]').exists({ count: 2 });
        const first = findAll('[data-test-report-row]')[0];
        assert.dom('[data-test-cell="type"]', first).hasText('Refuelling');
        assert.dom('[data-test-cell="amount"]', first).hasText('$22.00');
        assert.dom('[data-test-cell="waived"]', first).hasText('No');
        assert.dom('[data-test-total="number"]').hasText('Total');
        assert.dom('[data-test-total="amount"]').hasText('$22.00');
        assert.dom('[data-test-total="type"]').hasText('', 'a column that does not add up is blank');

        await click('[data-test-cell="number"] a');
        assert.deepEqual(this.opened, ['r1']);
        await click('[data-test-export="charges"]');
        assert.deepEqual(this.exported, ['charges']);
    });

    test('without the export permission there is no export button', async function (assert) {
        this.table = { id: 'overdue', columns: [{ key: 'number', type: 'text' }], rows: [{ number: 'RN-00001' }], totals: null };
        await render(hbs`<Analytics::ReportTable @table={{this.table}} @onOpenRental={{this.onOpen}} />`);
        assert.dom('[data-test-report-row]').exists({ count: 1 });
        assert.dom('[data-test-export]').doesNotExist();
    });

    test('an empty table says so and offers no export', async function (assert) {
        this.table = { id: 'overdue', columns: [{ key: 'number', type: 'text' }], rows: [], totals: null };
        await render(hbs`<Analytics::ReportTable @table={{this.table}} @onOpenRental={{this.onOpen}} @onExport={{this.onExport}} />`);

        assert.dom('[data-test-report-empty]').hasText('Nothing to show for this period.');
        assert.dom('[data-test-export]').doesNotExist();
    });

    test('a cell reads the same on screen and in the export', function (assert) {
        const intl = this.owner.lookup('service:intl');
        assert.strictEqual(formatCell(intl, 12.5, { type: 'percent' }), '12.5%');
        assert.strictEqual(formatCell(intl, 3.5, { type: 'days' }), '3.5 d');
        assert.strictEqual(formatCell(intl, 'active', { type: 'status' }), 'On rent');
        assert.strictEqual(formatCell(intl, 'major', { type: 'severity' }), 'Major');
        assert.strictEqual(formatCell(intl, null, { type: 'text' }), '—');
        assert.strictEqual(formatCell(intl, null, { type: 'text' }, {}, { plain: true }), '');
        assert.strictEqual(formatCell(intl, 1999, { type: 'money' }, { currency: 'USD' }, { plain: true }), '19.99 USD');
        assert.strictEqual(formatCell(intl, '2027-03-01T10:00:00Z', { type: 'datetime' }, {}, { plain: true }), '2027-03-01T10:00:00Z');
    });
});
